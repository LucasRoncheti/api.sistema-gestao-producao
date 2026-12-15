<?php

namespace App\Services\Dashboard;

use App\Models\Orders;
use Carbon\Carbon;

class ProductionAnalysisService
{
    public function build(array $filters): array
    {
        $query = Orders::query()->when($filters['status'] ?? null, fn ($q, $status) => $q->where('order_status', $status));
        if (empty($filters['order_ids'])) {
            $query->when($filters['q'] ?? null, function ($query, $search) {
                $search = ltrim(trim($search), '#');
                $query->where(fn ($q) => $q->where('order_sequence', 'like', $search.'%')->orWhere('order_id', $search)->orWhere('client_name', 'like', '%'.addcslashes($search, '%_\\').'%'));
            });
            if (! empty($filters['from']) || ! empty($filters['to'])) {
                $query->whereHas('products.stageLogs', function ($q) use ($filters) {
                    if (! empty($filters['from'])) {
                        $q->where(fn ($end) => $end->whereNull('stopped_at')->orWhere('stopped_at', '>=', Carbon::parse($filters['from'])->startOfDay()));
                    }
                    if (! empty($filters['to'])) {
                        $q->where('started_at', '<=', Carbon::parse($filters['to'])->endOfDay());
                    }
                });
            }

            return ['candidates' => $query->orderByDesc('id')->limit(30)->get(['id', 'order_sequence', 'order_id', 'client_name', 'order_status'])];
        }

        // The period locates orders. Selected orders always include their full history.
        $asOf = now();
        $orders = $query->whereIn('id', $filters['order_ids'])
            ->with(['products' => function ($q) {
                $q->with(['stageLogs' => fn ($q) => $q->orderBy('started_at')->orderBy('id')
                    ->with(['stage', 'user', 'pauses.user', 'checklistSubmission.user'])]);
            }])->orderBy('order_sequence')->get();

        $productOptions = $orders->flatMap(fn ($order) => $order->products->pluck('product_description'))->unique()->sort()->values()->all();
        $rows = [];
        foreach ($orders as $order) {
            $executions = [];
            $products = [];
            foreach ($order->products as $product) {
                if (! empty($filters['product']) && $product->product_description !== $filters['product']) {
                    continue;
                }
                $products[] = ['name' => $product->product_description, 'quantity' => (float) $product->product_quantity, 'status' => $product->product_status];
                foreach ($product->stageLogs as $log) {
                    $start = $log->started_at;
                    $end = $log->stopped_at ?? $asOf;
                    $valid = $start && $end->greaterThanOrEqualTo($start) && $end->lessThanOrEqualTo($asOf);
                    $intervals = [];
                    $pauses = [];
                    foreach ($log->pauses as $pause) {
                        $pauseStart = $valid && $pause->paused_at ? max($start->timestamp, $pause->paused_at->timestamp) : null;
                        $pauseEnd = $valid ? min($end->timestamp, ($pause->resumed_at ?? $end)->timestamp) : null;
                        $seconds = $pauseStart !== null ? max(0, $pauseEnd - $pauseStart) : 0;
                        if ($seconds > 0) {
                            $intervals[] = [$pauseStart, $pauseEnd];
                        }
                        $pauses[] = [
                            'id' => $pause->id, 'general_id' => $pause->operator_general_pause_id, 'type' => $pause->pause_type,
                            'reason' => $pause->reason, 'scope' => $pause->operator_general_pause_id || $pause->pause_scope === 'general' ? 'Geral' : 'Item',
                            'operator' => $pause->user?->name, 'started_at' => $pause->paused_at?->toISOString(),
                            'ended_at' => $pause->resumed_at?->toISOString(), 'seconds' => $seconds,
                        ];
                    }
                    sort($intervals);
                    $paused = 0;
                    $merged = [];
                    $lastEnd = 0;
                    foreach ($intervals as [$a, $b]) {
                        $paused += max(0, $b - max($a, $lastEnd));
                        $lastEnd = max($lastEnd, $b);
                        $last = count($merged) - 1;
                        if ($last >= 0 && $a <= $merged[$last][1]) {
                            $merged[$last][1] = max($merged[$last][1], $b);
                        } else {
                            $merged[] = [$a, $b];
                        }
                    }
                    $elapsed = $valid ? $end->timestamp - $start->timestamp : 0;
                    $signature = $log->checklistSubmission;
                    $executions[] = [
                        'id' => $log->id, 'product' => $product->product_description, 'stage' => $log->stage?->stage_name ?? 'Etapa indisponível',
                        'stage_id' => $log->stage_id, 'operator_id' => $log->user_id, 'product_id' => $product->id,
                        'operator' => $log->user?->name ?? 'Não registrado', 'started_at' => $start?->toISOString(),
                        'ended_at' => $log->stopped_at?->toISOString(), 'elapsed_seconds' => $elapsed,
                        'productive_seconds' => max(0, $elapsed - $paused), 'paused_seconds' => $paused, 'valid' => (bool) $valid,
                        'pause_intervals' => $merged,
                        'pauses' => $pauses, 'signature' => $signature ? [
                            'id' => $signature->id, 'collaborator_id' => $signature->collaborator_id,
                            'name' => $signature->collaborator_name, 'account' => $signature->user?->name,
                            'at' => $signature->completed_at?->toISOString(), 'observations' => $signature->observations,
                        ] : null,
                    ];
                }
            }
            $valid = collect($executions)->where('valid', true);
            $first = $valid->pluck('started_at')->filter()->min();
            $last = $valid->map(fn ($row) => $row['ended_at'] ?? $asOf->toISOString())->max();
            $rows[] = [
                'id' => $order->id, 'number' => $order->order_sequence, 'reference' => $order->order_id,
                'client' => $order->client_name, 'status' => $order->order_status, 'products' => $products,
                'executions' => $executions, 'started_at' => $first,
                'last_execution_at' => $valid->pluck('ended_at')->filter()->max(),
                'distribution' => app(ProductionAnalysisTiming::class)->distribution($executions, $asOf->timestamp),
                'lead_seconds' => $first && $last ? max(0, Carbon::parse($first)->diffInSeconds(Carbon::parse($last), false)) : null,
                'productive_seconds' => $valid->sum('productive_seconds'), 'paused_seconds' => $valid->sum('paused_seconds'),
                'has_timing' => $valid->isNotEmpty(),
            ];
        }

        return ['orders' => $rows, 'generated_at' => $asOf->toISOString(), 'product_filter' => $filters['product'] ?? null, 'product_options' => $productOptions, 'status_filter' => $filters['status'] ?? null];
    }
}
