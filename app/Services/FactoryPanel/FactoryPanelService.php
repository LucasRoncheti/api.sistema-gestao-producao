<?php

namespace App\Services\FactoryPanel;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class FactoryPanelService
{
    public function items(): Collection
    {
        return $this->baseItemsQuery()
            ->orderByRaw(Schema::hasColumn('orders', 'production_priority') ? 'orders.production_priority is null asc' : '0 asc')
            ->orderByRaw(Schema::hasColumn('orders', 'production_priority') ? 'orders.production_priority asc' : '0 asc')
            ->orderBy('production_item_queues.position')
            ->orderBy('production_item_queues.created_at')
            ->orderBy('products.created_at')
            ->orderBy('products.id')
            ->get()
            ->map(fn ($item) => $this->formatFlatItem($item))
            ->values();
    }

    public function orders(): Collection
    {
        return $this->baseItemsQuery()
            ->orderByRaw(Schema::hasColumn('orders', 'production_priority') ? 'orders.production_priority is null asc' : '0 asc')
            ->orderByRaw(Schema::hasColumn('orders', 'production_priority') ? 'orders.production_priority asc' : '0 asc')
            ->orderBy('production_item_queues.position')
            ->orderBy('production_item_queues.created_at')
            ->orderBy('products.created_at')
            ->get()
            ->groupBy('order_id')
            ->map(fn (Collection $items) => $this->formatOrder($items))
            ->sortBy([
                fn (array $a, array $b) => ($a['priority_sort'] <=> $b['priority_sort']),
                fn (array $a, array $b) => strcmp($a['entrada_em'] ?? '', $b['entrada_em'] ?? ''),
                fn (array $a, array $b) => ($a['order_sequence'] <=> $b['order_sequence']),
            ])
            ->values();
    }

    private function baseItemsQuery()
    {
        $selectColumns = [
            'orders.id as id',
            'orders.order_id',
            'orders.order_sequence',
            'orders.client_name',
            'orders.order_status',
            'orders.order_date',
            'orders.created_at as order_created_at',
            'products.id as product_id',
            'products.product_description',
            'products.product_quantity',
            'products.product_status',
            'products.admin_paused',
            'products.created_at as product_created_at',
            'production_item_queues.id as production_item_queue_id',
            'production_item_queues.status as queue_status',
            'production_item_queues.created_at as queue_created_at',
            'production_item_queues.current_stage_id',
            'stages.stage_name',
            'stage_queues.queue_name',
            'current_stage_queue.stage_order as current_stage_order',
            DB::raw('CASE WHEN open_pauses.id IS NULL THEN 0 ELSE 1 END as has_open_pause'),
            DB::raw('CASE WHEN open_stage_logs.id IS NULL THEN 0 ELSE 1 END as has_open_stage_log'),
        ];

        if (Schema::hasColumn('orders', 'production_priority')) {
            $selectColumns[] = 'orders.production_priority';
        }

        return DB::table('orders')
            ->join('products', 'products.order_id', '=', 'orders.order_id')
            ->join('production_item_queues', 'production_item_queues.product_id', '=', 'products.id')
            ->leftJoin('stages', 'stages.id', '=', 'production_item_queues.current_stage_id')
            ->leftJoin('stage_queues', 'stage_queues.id', '=', 'production_item_queues.stage_queue_id')
            ->leftJoin('stage_queue_stages as current_stage_queue', function ($join) {
                $join->on('current_stage_queue.stage_queue_id', '=', 'production_item_queues.stage_queue_id')
                    ->on('current_stage_queue.stage_id', '=', 'production_item_queues.current_stage_id')
                    ->where('current_stage_queue.active', true);
            })
            ->leftJoin('stages_logs as open_stage_logs', function ($join) {
                $join->on('open_stage_logs.product_id', '=', 'products.id')
                    ->on('open_stage_logs.production_item_queue_id', '=', 'production_item_queues.id')
                    ->whereNull('open_stage_logs.stopped_at');
            })
            ->leftJoin('stage_log_pauses as open_pauses', function ($join) {
                $join->on('open_pauses.stage_log_id', '=', 'open_stage_logs.id')
                    ->whereNull('open_pauses.resumed_at');
            })
            ->where('orders.order_status', 'in_progress')
            ->whereNotIn('products.product_status', ['cancelled'])
            ->select($selectColumns);
    }

    private function formatOrder(Collection $items): array
    {
        $first = $items->first();
        $priority = isset($first->production_priority) ? (int) $first->production_priority : null;
        $stageNames = $items
            ->sortBy(fn ($item) => is_numeric($item->current_stage_order) ? (int) $item->current_stage_order : PHP_INT_MAX)
            ->pluck('stage_name')
            ->filter()
            ->map(fn ($stage) => trim((string) $stage))
            ->filter()
            ->unique()
            ->values();
        $inProgressCount = $items->where('product_status', 'in_progress')->count();
        $formattedItems = $items
            ->sortBy([
                fn ($a, $b) => ((int) ($a->current_stage_order ?? PHP_INT_MAX)) <=> ((int) ($b->current_stage_order ?? PHP_INT_MAX)),
                fn ($a, $b) => ((int) $a->product_id) <=> ((int) $b->product_id),
            ])
            ->map(fn ($item) => $this->formatItem($item, $priority))
            ->values();

        return [
            'id' => (int) $first->id,
            'order_id' => (string) $first->order_id,
            'order_sequence' => is_numeric($first->order_sequence) ? (int) $first->order_sequence : 0,
            'numero' => $this->formatOrderNumber($first->order_sequence ?? $first->order_id),
            'cliente' => (string) $first->client_name,
            'etapa_atual' => $stageNames->first() ?: 'Sem etapa',
            'etapa_atual_display' => $this->stageDisplay($stageNames),
            'prioridade' => $priority,
            'prioridade_display' => $priority ? "Prioridade {$priority}" : 'Normal',
            'status' => 'em_andamento',
            'status_display' => $this->statusDisplay($items->count(), $inProgressCount),
            'entrada_em' => $this->toIsoString($items->min('queue_created_at') ?? $first->order_date ?? $first->order_created_at),
            'total_itens' => $items->pluck('product_id')->unique()->count(),
            'itens_em_producao' => $inProgressCount,
            'items' => $formattedItems->all(),
            'priority_sort' => $priority ?? 999,
        ];
    }

    private function formatItem(object $item, ?int $orderPriority): array
    {
        $status = $this->itemStatus($item);
        $stage = trim((string) ($item->stage_name ?? '')) ?: 'Sem etapa';
        $queue = trim((string) ($item->queue_name ?? ''));

        return [
            'id' => (int) $item->product_id,
            'production_item_queue_id' => (int) $item->production_item_queue_id,
            'nome' => (string) $item->product_description,
            'quantidade' => is_numeric($item->product_quantity ?? null) ? (float) $item->product_quantity : null,
            'setor_atual' => $stage,
            'etapa_atual' => $stage,
            'fila_atual' => $queue !== '' ? $queue : null,
            'status' => $status,
            'status_display' => $this->itemStatusDisplay($status),
            'prioridade' => $orderPriority,
            'prioridade_display' => $orderPriority ? "Prioridade {$orderPriority}" : null,
        ];
    }

    private function formatFlatItem(object $item): array
    {
        $priority = isset($item->production_priority) ? (int) $item->production_priority : null;
        $stage = trim((string) ($item->stage_name ?? '')) ?: 'Sem etapa';
        $queue = trim((string) ($item->queue_name ?? ''));
        $status = $this->itemStatus($item);

        return [
            'id' => (int) $item->product_id,
            'production_item_queue_id' => (int) $item->production_item_queue_id,
            'pedido_id' => (int) $item->id,
            'pedido_numero' => $this->formatOrderNumber($item->order_sequence ?? $item->order_id),
            'cliente' => (string) $item->client_name,
            'nome' => (string) $item->product_description,
            'quantidade' => is_numeric($item->product_quantity ?? null) ? (float) $item->product_quantity : null,
            'etapa_atual' => $stage,
            'etapa_atual_display' => $stage,
            'setor_atual' => $stage,
            'setor_atual_display' => $stage,
            'fila_atual' => $queue !== '' ? $queue : null,
            'prioridade' => $priority,
            'prioridade_display' => $priority ? "Prioridade {$priority}" : 'Normal',
            'status' => $status,
            'status_display' => $this->itemStatusDisplay($status),
            'entrada_em' => $this->toIsoString($item->queue_created_at ?? $item->order_date ?? $item->order_created_at),
        ];
    }

    private function itemStatus(object $item): string
    {
        if ((bool) ($item->admin_paused ?? false)) {
            return 'bloqueado';
        }

        if ((int) ($item->has_open_pause ?? 0) === 1) {
            return 'pausado';
        }

        if ((string) $item->product_status === 'cancelled') {
            return 'cancelado';
        }

        if ((string) $item->product_status === 'done' || (string) $item->queue_status === 'done') {
            return 'pronto';
        }

        if ((string) $item->product_status === 'in_progress' || (string) $item->queue_status === 'in_progress' || (int) ($item->has_open_stage_log ?? 0) === 1) {
            return 'produzindo';
        }

        return 'aguardando';
    }

    private function itemStatusDisplay(string $status): string
    {
        return match ($status) {
            'produzindo' => 'Produzindo',
            'pausado' => 'Pausado',
            'pronto' => 'Pronto',
            'cancelado' => 'Cancelado',
            'bloqueado' => 'Bloqueado',
            default => 'Aguardando',
        };
    }

    private function formatOrderNumber(mixed $value): string
    {
        $number = trim((string) $value);

        if ($number === '') {
            return '-';
        }

        return str_starts_with($number, '#') ? $number : '#'.$number;
    }

    private function stageDisplay(Collection $stageNames): string
    {
        if ($stageNames->isEmpty()) {
            return 'Sem etapa';
        }

        return (string) $stageNames->first();
    }

    private function statusDisplay(int $totalItems, int $inProgressCount): string
    {
        if ($inProgressCount > 0) {
            return $inProgressCount === $totalItems ? 'Em produção' : 'Produção parcial';
        }

        return 'Aguardando etapa';
    }

    private function toIsoString(mixed $value): ?string
    {
        if (! $value) {
            return null;
        }

        return \Carbon\Carbon::parse($value)->toISOString();
    }
}
