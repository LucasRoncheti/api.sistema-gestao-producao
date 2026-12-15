<?php

namespace App\Services\Dashboard;

use App\Models\Logs;
use App\Models\OperatorGeneralPause;
use App\Models\Orders;
use App\Models\Products;
use App\Models\ProductStageReturn;
use App\Models\QueueParallelStage;
use App\Models\Stage;
use App\Models\Stage_log;
use App\Models\StageLogPause;
use App\Services\Orders\ProductionDeliveryDeadline;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ProductionDashboardService
{
    public function build(array $filters = []): array
    {
        $days = max(1, min((int) ($filters['days'] ?? 7), 30));
        $recentLimit = max(1, min((int) ($filters['recent_limit'] ?? 20), 100));
        $pipelineProductLimit = max(1, min((int) ($filters['pipeline_product_limit'] ?? 5), 20));

        $today = Carbon::today();
        $periodStart = Carbon::today()->subDays($days - 1)->startOfDay();

        $pipeline = $this->buildPipeline($pipelineProductLimit);

        return [
            'summary' => $this->buildSummary($today),
            'pipeline' => $pipeline,
            'tabs' => $this->buildTabs($today),
            'alerts' => $this->buildAlerts(),
            'charts' => $this->buildCharts($today, $periodStart, $days, $pipeline),
            'recent_activity' => $this->buildRecentActivity($recentLimit),
            'operator_ranking' => $this->buildOperatorRanking($today),
            'ready_orders' => $this->buildReadyOrders(),
            'meta' => [
                'generated_at' => now()->toISOString(),
                'days' => $days,
                'recent_limit' => $recentLimit,
                'pipeline_product_limit' => $pipelineProductLimit,
            ],
        ];
    }

    private function buildTabs(Carbon $today): array
    {
        return [
            'pedidos_em_producao' => $this->productRows(
                Products::query()
                    ->whereHas('order', fn ($query) => $query->where('order_status', 'in_progress'))
            ),
            'produtos_em_producao' => $this->productRows(
                Products::query()->where('product_status', 'in_progress')
            ),
            'produtos_finalizados_hoje' => $this->productRows(
                Products::query()
                    ->where('product_status', 'done')
                    ->whereDate('updated_at', $today->toDateString())
            ),
            'etapas_ativas_hoje' => $this->productRows(
                Products::query()
                    ->whereHas('stageLogs', function ($query) use ($today) {
                        $query->whereDate('started_at', $today->toDateString())
                            ->orWhereDate('stopped_at', $today->toDateString())
                            ->orWhereDate('created_at', $today->toDateString());
                    })
            ),
            'pedidos_finalizados_hoje' => $this->productRows(
                Products::query()
                    ->whereHas('order', function ($query) use ($today) {
                        $query->where('order_status', 'done')
                            ->where(function ($dateQuery) use ($today) {
                                $dateQuery->whereDate('orders.updated_at', $today->toDateString())
                                    ->orWhereExists(function ($subQuery) use ($today) {
                                        $subQuery->selectRaw('1')
                                            ->from('products as finished_products')
                                            ->whereColumn('finished_products.order_id', 'orders.order_id')
                                            ->where('finished_products.product_status', 'done')
                                            ->whereDate('finished_products.updated_at', $today->toDateString());
                                    });
                            });
                    })
            ),
            'status_pendente' => $this->productRows(
                Products::query()->where('product_status', 'pending')
            ),
            'status_em_andamento' => $this->productRows(
                Products::query()->where('product_status', 'in_progress')
            ),
            'status_pronto' => $this->productRows(
                Products::query()->where('product_status', 'done')
            ),
        ];
    }

    private function productRows($query, int $limit = 100): array
    {
        return $query
            ->with([
                'order:id,order_id,order_sequence,client_name,order_status,expected_delivery_date',
                'currentStage:id,stage_name',
                'stageQueue:id,queue_name',
                'stageLogs' => fn ($stageLogQuery) => $stageLogQuery
                    ->with('user:id,name')
                    ->orderByDesc('started_at')
                    ->orderByDesc('id'),
            ])
            ->orderByDesc('updated_at')
            ->limit($limit)
            ->get()
            ->map(fn (Products $product) => $this->formatTabProductRow($product))
            ->values()
            ->all();
    }

    private function formatTabProductRow(Products $product): array
    {
        $stageLog = $product->stageLogs
            ->first(fn (Stage_log $log) => is_null($log->stopped_at))
            ?? $product->stageLogs->first();

        return [
            'product_id' => (int) $product->id,
            'product_name' => (string) $product->product_description,
            'delivery_deadline' => app(ProductionDeliveryDeadline::class)->forOrder($product->order?->expected_delivery_date, $product->order?->order_status === 'in_progress' && $product->product_status !== 'done'),
            'order_id' => (string) $product->order_id,
            'order_sequence' => (int) ($product->order?->order_sequence ?? 0),
            'client_name' => (string) ($product->order?->client_name ?? ''),
            'stage_name' => $this->resolveProductStageName($product),
            'queue_name' => $product->stageQueue?->queue_name,
            'status' => (string) $product->product_status,
            'operator_name' => $stageLog?->user?->name,
            'stage_started_at' => $this->toIso($stageLog?->started_at),
            'updated_at' => $this->toIso($product->updated_at),
        ];
    }

    private function resolveProductStageName(Products $product): string
    {
        return match ((string) $product->product_status) {
            'pending' => $product->currentStage?->stage_name
                ? 'Aguardando início - '.$product->currentStage->stage_name
                : 'Aguardando início',
            'done' => 'Finalizado',
            default => (string) ($product->currentStage?->stage_name ?? 'Sem etapa definida'),
        };
    }

    private function buildReadyOrders(): array
    {
        $selectColumns = [
            'orders.id',
            'orders.order_id',
            'orders.order_sequence',
            'orders.client_name',
            'orders.order_notes',
            'orders.order_date',
            'orders.order_status',
        ];

        if (Schema::hasColumn('orders', 'vhsys_order_notes')) {
            $selectColumns[] = 'orders.vhsys_order_notes';
        }

        if (Schema::hasColumn('orders', 'invoice_issued')) {
            $selectColumns[] = 'orders.invoice_issued';
        }

        if (Schema::hasColumn('orders', 'invoice_issued_at')) {
            $selectColumns[] = 'orders.invoice_issued_at';
        }

        $productColumns = ['id', 'order_id', 'product_description', 'product_status'];
        if (Schema::hasColumn('products', 'product_quantity')) {
            $productColumns[] = 'product_quantity';
        }

        $hasInvoiceIssued = Schema::hasColumn('orders', 'invoice_issued');
        $hasInvoiceIssuedAt = Schema::hasColumn('orders', 'invoice_issued_at');
        $issuedVisibilityStart = now()->subDays(7);

        return Orders::query()
            ->select($selectColumns)
            ->where('orders.order_status', 'done')
            ->whereHas('products')
            ->whereDoesntHave('products', function ($query) {
                $query->where('product_status', '!=', 'done');
            })
            ->when($hasInvoiceIssued, function ($query) use ($hasInvoiceIssuedAt, $issuedVisibilityStart) {
                $query->where(function ($invoiceQuery) use ($hasInvoiceIssuedAt, $issuedVisibilityStart) {
                    $invoiceQuery->where('orders.invoice_issued', false);

                    if ($hasInvoiceIssuedAt) {
                        $invoiceQuery->orWhere(function ($issuedQuery) use ($issuedVisibilityStart) {
                            $issuedQuery->where('orders.invoice_issued', true)
                                ->where('orders.invoice_issued_at', '>=', $issuedVisibilityStart);
                        });
                    }
                });
            })
            ->withCount('products')
            ->withMax('products', 'updated_at')
            ->with(['products' => function ($query) use ($productColumns) {
                $query->select($productColumns)->orderBy('id');
            }])
            ->orderByRaw($hasInvoiceIssued ? 'invoice_issued asc' : '0 asc')
            ->orderByDesc('products_max_updated_at')
            ->limit(50)
            ->get()
            ->map(fn (Orders $order) => [
                'id' => (int) $order->id,
                'order_id' => (string) $order->order_id,
                'order_sequence' => (int) $order->order_sequence,
                'client_name' => (string) $order->client_name,
                'order_date' => $this->toIso($order->order_date),
                'finished_at' => $this->toIso($order->products_max_updated_at),
                'products_count' => (int) ($order->products_count ?? $order->products->count()),
                'order_notes' => $order->order_notes,
                'vhsys_order_notes' => $order->vhsys_order_notes ?? null,
                'invoice_issued' => (bool) ($order->invoice_issued ?? false),
                'invoice_issued_at' => $this->toIso($order->invoice_issued_at ?? null),
                'products' => $order->products
                    ->map(fn (Products $product) => [
                        'id' => (int) $product->id,
                        'description' => (string) $product->product_description,
                        'quantity' => $product->product_quantity ?? null,
                    ])
                    ->values()
                    ->all(),
            ])
            ->values()
            ->all();
    }

    private function buildSummary(Carbon $today): array
    {
        $totalOrdersInProduction = Orders::query()->where('order_status', 'in_progress')->count();
        $totalProductsInProduction = Products::query()->where('product_status', 'in_progress')->count();

        $totalProductsFinishedToday = Products::query()
            ->where('product_status', 'done')
            ->whereDate('updated_at', $today->toDateString())
            ->count();

        $totalOrdersFinishedToday = Orders::query()
            ->where('order_status', 'done')
            ->where(function ($query) use ($today) {
                $query->whereDate('orders.updated_at', $today->toDateString())
                    ->orWhereExists(function ($subQuery) use ($today) {
                        $subQuery->selectRaw('1')
                            ->from('products')
                            ->whereColumn('products.order_id', 'orders.order_id')
                            ->where('products.product_status', 'done')
                            ->whereDate('products.updated_at', $today->toDateString());
                    });
            })
            ->count();

        $totalStagesWithActivityToday = Stage_log::query()
            ->where(function ($query) use ($today) {
                $query->whereDate('started_at', $today->toDateString())
                    ->orWhereDate('stopped_at', $today->toDateString())
                    ->orWhereDate('created_at', $today->toDateString());
            })
            ->distinct('stage_id')
            ->count('stage_id');

        $statusDistribution = Products::query()
            ->selectRaw('product_status, COUNT(*) as total')
            ->groupBy('product_status')
            ->pluck('total', 'product_status');

        return [
            'total_orders_in_production' => (int) $totalOrdersInProduction,
            'total_products_in_production' => (int) $totalProductsInProduction,
            'total_products_finished_today' => (int) $totalProductsFinishedToday,
            'total_orders_finished_today' => (int) $totalOrdersFinishedToday,
            'total_stages_with_activity_today' => (int) $totalStagesWithActivityToday,
            'products_by_status' => [
                'pending' => (int) ($statusDistribution['pending'] ?? 0),
                'in_progress' => (int) ($statusDistribution['in_progress'] ?? 0),
                'done' => (int) ($statusDistribution['done'] ?? 0),
            ],
        ];
    }

    private function buildPipeline(int $pipelineProductLimit): array
    {
        $stages = Stage::query()
            ->where('active', true)
            ->orderBy('id')
            ->get(['id', 'stage_name', 'stage_key']);

        if ($stages->isEmpty()) {
            return [];
        }

        $rawItems = Products::query()
            ->join('orders', 'orders.order_id', '=', 'products.order_id')
            ->leftJoin('stage_queue_stages as current_stage_queue', function ($join) {
                $join->on('current_stage_queue.stage_queue_id', '=', 'products.stage_queue_id')
                    ->on('current_stage_queue.stage_id', '=', 'products.current_stage_id')
                    ->where('current_stage_queue.active', true);
            })
            ->leftJoin('stages as current_stage', 'current_stage.id', '=', 'products.current_stage_id')
            ->where('products.product_status', '!=', 'done')
            ->where('orders.order_status', 'in_progress')
            ->whereNotNull('products.current_stage_id')
            ->select([
                'products.id',
                'products.order_id',
                'orders.order_sequence',
                'orders.expected_delivery_date',
                'products.current_stage_id',
                'products.stage_queue_id',
                'products.product_description',
                'current_stage_queue.stage_order as current_stage_order',
                'products.updated_at',
            ])
            ->orderByDesc('products.updated_at')
            ->get();

        if ($rawItems->isEmpty()) {
            return $stages->map(fn (Stage $stage) => [
                'stage_id' => (int) $stage->id,
                'stage_name' => (string) $stage->stage_name,
                'products_count' => 0,
                'products' => [],
            ])->values()->all();
        }

        $queueIds = $rawItems->pluck('stage_queue_id')->filter()->map(fn ($id) => (int) $id)->unique()->values()->all();

        $parallelRowsByQueue = QueueParallelStage::query()
            ->whereIn('stage_queue_id', $queueIds)
            ->where('active', true)
            ->get()
            ->groupBy('stage_queue_id');

        $stageIds = $stages->pluck('id')->map(fn ($id) => (int) $id)->all();
        $stageLogs = Stage_log::query()
            ->whereIn('product_id', $rawItems->pluck('id')->all())
            ->whereIn('stage_id', $stageIds)
            ->orderByDesc('id')
            ->with(['pauses' => fn ($q) => $q->orderBy('id')])
            ->get(['id', 'product_id', 'stage_id', 'started_at', 'stopped_at', 'created_at', 'updated_at']);

        $openLogsByStageProduct = $stageLogs
            ->filter(fn ($log) => is_null($log->stopped_at))
            ->groupBy(fn ($log) => (int) $log->stage_id)
            ->map(fn ($logsByStage) => $logsByStage
                ->groupBy(fn ($log) => (int) $log->product_id)
                ->map(fn ($logsByProduct) => $logsByProduct->first()));

        $completedByStageProduct = $stageLogs
            ->filter(fn ($log) => ! is_null($log->stopped_at))
            ->groupBy(fn ($log) => (int) $log->stage_id)
            ->map(fn ($logsByStage) => $logsByStage
                ->groupBy(fn ($log) => (int) $log->product_id)
                ->map(fn ($logsByProduct) => $logsByProduct->first()));

        return $stages->map(function (Stage $stage) use ($rawItems, $parallelRowsByQueue, $openLogsByStageProduct, $completedByStageProduct, $pipelineProductLimit) {
            $stageId = (int) $stage->id;
            $openForStage = $openLogsByStageProduct->get($stageId, collect());
            $completedForStage = $completedByStageProduct->get($stageId, collect());

            $items = $rawItems->filter(function ($item) use ($stageId, $parallelRowsByQueue, $openForStage, $completedForStage) {
                $productId = (int) $item->id;

                if ($completedForStage->has($productId)) {
                    return false;
                }
                if ($openForStage->has($productId)) {
                    return true;
                }
                if ((int) $item->current_stage_id === $stageId) {
                    return true;
                }
                if ((int) $item->current_stage_id === 0 || empty($item->current_stage_order)) {
                    return false;
                }

                $queueParallelRows = $parallelRowsByQueue->get((int) $item->stage_queue_id, collect());
                if ($queueParallelRows->isEmpty()) {
                    return false;
                }

                $selectedStageParallelRule = $queueParallelRows->firstWhere('stage_id', $stageId);
                if (! $selectedStageParallelRule) {
                    return false;
                }

                $currentOrder = (int) $item->current_stage_order;
                $parallelEndOrder = (int) $selectedStageParallelRule->parallel_end_order;

                return $currentOrder <= $parallelEndOrder;
            });

            $productsList = $items->take($pipelineProductLimit)
                ->map(function ($item) use ($openForStage, $completedForStage) {
                    $productId = (int) $item->id;
                    $stageStatus = 'pending';
                    $openStageLog = $openForStage->get($productId);
                    $timing = null;
                    $pauses = [];
                    $currentPauseStartedAt = null;

                    if ($completedForStage->has($productId)) {
                        $stageStatus = 'done';
                    } elseif ($openStageLog) {
                        $timing = $this->buildStageLogTimingPayload($openStageLog);
                        $pauses = $this->buildPausesPayload($openStageLog);
                        $currentPauseStartedAt = $timing['current_pause_started_at'] ?? null;
                        $stageStatus = ! empty($timing['is_paused']) ? 'paused' : 'in_progress';
                    }

                    return [
                        'id' => (int) $item->id,
                        'name' => (string) $item->product_description,
                        'status' => $stageStatus,
                        'delivery_deadline' => app(ProductionDeliveryDeadline::class)->forOrder($item->expected_delivery_date, true),
                        'timing' => $timing,
                        'is_paused' => (bool) ($timing['is_paused'] ?? false),
                        'current_pause_reason' => $timing['current_pause_reason'] ?? null,
                        'current_pause_started_at' => $currentPauseStartedAt,
                        'pauses' => $pauses,
                        'order' => [
                            'id' => (string) $item->order_id,
                            'sequence' => (int) $item->order_sequence,
                        ],
                        'recent_operator' => null,
                    ];
                })
                ->values();

            return [
                'stage_id' => $stageId,
                'stage_name' => (string) $stage->stage_name,
                'products_count' => (int) $items->count(),
                'products' => $productsList,
            ];
        })->values()->all();
    }

    private function buildAlerts(): array
    {
        $productsWithoutCurrentStageBase = Products::query()->whereNull('current_stage_id');
        $productsWithoutCurrentStageCount = (clone $productsWithoutCurrentStageBase)->count();
        $productsWithoutCurrentStage = (clone $productsWithoutCurrentStageBase)->limit(10)->get(['id', 'order_id', 'product_description']);

        $productsWithoutExpectedLinksBase = Products::query()
            ->leftJoin('orders', 'orders.order_id', '=', 'products.order_id')
            ->leftJoin('stage_queues', 'stage_queues.id', '=', 'products.stage_queue_id')
            ->where(function ($query) {
                $query->whereNull('products.order_id')
                    ->orWhereNull('products.stage_queue_id')
                    ->orWhereNull('orders.id')
                    ->orWhereNull('stage_queues.id');
            });

        $productsWithoutExpectedLinksCount = (clone $productsWithoutExpectedLinksBase)->count();
        $productsWithoutExpectedLinks = (clone $productsWithoutExpectedLinksBase)
            ->limit(10)
            ->get(['products.id', 'products.order_id', 'products.product_description', 'products.stage_queue_id']);

        $ordersWithoutProductsBase = Orders::query()
            ->leftJoin('products', 'products.order_id', '=', 'orders.order_id')
            ->whereNull('products.id');

        $ordersWithoutProductsCount = (clone $ordersWithoutProductsBase)->count();
        $ordersWithoutProducts = (clone $ordersWithoutProductsBase)
            ->limit(10)
            ->get(['orders.id', 'orders.order_id', 'orders.order_sequence', 'orders.client_name']);

        $stagesWithoutProductsBase = Stage::query()
            ->where('stages.active', true)
            ->leftJoin('products', function ($join) {
                $join->on('products.current_stage_id', '=', 'stages.id')
                    ->where('products.product_status', '!=', 'done');
            })
            ->whereNull('products.id');

        $stagesWithoutProductsCount = (clone $stagesWithoutProductsBase)->count();
        $stagesWithoutProducts = (clone $stagesWithoutProductsBase)
            ->limit(10)
            ->get(['stages.id', 'stages.stage_name']);

        $inconsistentProductsBase = Products::query()
            ->leftJoin('orders', 'orders.order_id', '=', 'products.order_id')
            ->leftJoin('stages_logs as open_logs', function ($join) {
                $join->on('open_logs.product_id', '=', 'products.id')
                    ->whereNull('open_logs.stopped_at');
            })
            ->where(function ($query) {
                $query->where(function ($q) {
                    $q->where('products.product_status', 'done')->whereNotNull('open_logs.id');
                })->orWhere(function ($q) {
                    $q->where('products.product_status', 'in_progress')->whereNull('open_logs.id');
                })->orWhere(function ($q) {
                    $q->where('orders.order_status', 'done')->where('products.product_status', '!=', 'done');
                });
            })
            ->distinct('products.id');

        $inconsistentProductsCount = (clone $inconsistentProductsBase)->count('products.id');
        $inconsistentProducts = (clone $inconsistentProductsBase)
            ->limit(10)
            ->get(['products.id', 'products.order_id', 'products.product_description', 'products.product_status']);

        return [
            $this->formatAlert('products_without_current_stage', 'Produtos sem etapa atual definida.', $productsWithoutCurrentStageCount, $productsWithoutCurrentStage, fn ($item) => [
                'product_id' => (int) $item->id,
                'order_id' => (string) $item->order_id,
                'product_name' => (string) $item->product_description,
            ]),
            $this->formatAlert('products_without_expected_links', 'Produtos sem vinculo esperado (pedido/fila).', $productsWithoutExpectedLinksCount, $productsWithoutExpectedLinks, fn ($item) => [
                'product_id' => (int) $item->id,
                'order_id' => $item->order_id ? (string) $item->order_id : null,
                'stage_queue_id' => $item->stage_queue_id ? (int) $item->stage_queue_id : null,
                'product_name' => (string) $item->product_description,
            ]),
            $this->formatAlert('orders_without_products', 'Pedidos sem produtos vinculados.', $ordersWithoutProductsCount, $ordersWithoutProducts, fn ($item) => [
                'order_record_id' => (int) $item->id,
                'order_id' => (string) $item->order_id,
                'order_sequence' => (int) $item->order_sequence,
                'client_name' => (string) $item->client_name,
            ]),
            $this->formatAlert('stages_without_products', 'Etapas ativas sem produtos no momento.', $stagesWithoutProductsCount, $stagesWithoutProducts, fn ($item) => [
                'stage_id' => (int) $item->id,
                'stage_name' => (string) $item->stage_name,
            ]),
            $this->formatAlert('products_with_inconsistent_data', 'Produtos com dados inconsistentes entre status e movimentacao.', $inconsistentProductsCount, $inconsistentProducts, fn ($item) => [
                'product_id' => (int) $item->id,
                'order_id' => (string) $item->order_id,
                'product_name' => (string) $item->product_description,
                'status' => (string) $item->product_status,
            ]),
        ];
    }

    private function buildCharts(Carbon $today, Carbon $periodStart, int $days, array $pipeline): array
    {
        $finishedByDayRaw = Products::query()
            ->selectRaw('DATE(updated_at) as day, COUNT(*) as total')
            ->where('product_status', 'done')
            ->whereDate('updated_at', '>=', $periodStart->toDateString())
            ->groupBy(DB::raw('DATE(updated_at)'))
            ->pluck('total', 'day');

        $finishedByDay = [];
        for ($i = 0; $i < $days; $i++) {
            $day = $periodStart->copy()->addDays($i)->toDateString();
            $finishedByDay[] = [
                'day' => $day,
                'total' => (int) ($finishedByDayRaw[$day] ?? 0),
            ];
        }

        $productsByStage = collect($pipeline)
            ->map(fn ($stageItem) => [
                'stage_id' => (int) ($stageItem['stage_id'] ?? 0),
                'stage_name' => (string) ($stageItem['stage_name'] ?? ''),
                'total' => (int) ($stageItem['products_count'] ?? 0),
            ])
            ->values()
            ->all();

        $movementsByOperatorToday = Logs::query()
            ->leftJoin('users', 'users.id', '=', 'logs.user_id')
            ->whereDate('logs.created_at', $today->toDateString())
            ->whereNotNull('logs.user_id')
            ->groupBy('logs.user_id', 'users.name')
            ->orderByDesc(DB::raw('COUNT(logs.id)'))
            ->get([
                'logs.user_id',
                DB::raw('COALESCE(users.name, MAX(logs.user)) as operator_name'),
                DB::raw('COUNT(logs.id) as total'),
            ])
            ->map(fn ($item) => [
                'operator_id' => (int) $item->user_id,
                'operator_name' => (string) $item->operator_name,
                'total' => (int) $item->total,
            ])
            ->values()
            ->all();

        $movementsRecentPeriodRaw = Stage_log::query()
            ->selectRaw('DATE(created_at) as day, COUNT(*) as total')
            ->whereDate('created_at', '>=', $periodStart->toDateString())
            ->groupBy(DB::raw('DATE(created_at)'))
            ->pluck('total', 'day');

        $movementsRecentPeriod = [];
        for ($i = 0; $i < $days; $i++) {
            $day = $periodStart->copy()->addDays($i)->toDateString();
            $movementsRecentPeriod[] = [
                'day' => $day,
                'total' => (int) ($movementsRecentPeriodRaw[$day] ?? 0),
            ];
        }

        return [
            'products_finished_by_day' => $finishedByDay,
            'products_by_stage' => $productsByStage,
            'movements_by_operator_today' => $movementsByOperatorToday,
            'movements_recent_period' => $movementsRecentPeriod,
            'average_production_time_by_product' => $this->buildAverageProductionTimeByProduct($periodStart),
        ];
    }

    private function buildAverageProductionTimeByProduct(Carbon $periodStart): array
    {
        $periodProducts = Products::query()
            ->where('product_status', 'done')
            ->whereHas('stageLogs', function ($query) use ($periodStart) {
                $query
                    ->whereNotNull('started_at')
                    ->whereNotNull('stopped_at')
                    ->whereDate('stopped_at', '>=', $periodStart->toDateString());
            })
            ->get(['id', 'product_description', 'product_status', 'external_product_id']);

        $periodCountsByProductKey = $periodProducts
            ->map(fn (Products $product) => $this->averageProductionTimeProductKey($product))
            ->countBy();

        if ($periodCountsByProductKey->isEmpty()) {
            return [];
        }

        $products = Products::query()
            ->where('product_status', 'done')
            ->whereHas('stageLogs', function ($query) {
                $query
                    ->whereNotNull('started_at')
                    ->whereNotNull('stopped_at');
            })
            ->with(['stageLogs' => function ($query) {
                $query
                    ->whereNotNull('started_at')
                    ->whereNotNull('stopped_at')
                    ->orderBy('started_at')
                    ->with(['pauses' => fn ($pauseQuery) => $pauseQuery->orderBy('id')]);
            }])
            ->get(['id', 'product_description', 'product_status', 'external_product_id']);

        return $products
            ->filter(fn (Products $product) => $periodCountsByProductKey->has($this->averageProductionTimeProductKey($product)))
            ->map(function (Products $product) {
                $timing = $this->calculateValidatedProductProductionTiming($product->stageLogs);

                if ($timing['production_seconds'] <= 0) {
                    return null;
                }

                return [
                    'product_key' => $this->averageProductionTimeProductKey($product),
                    'external_product_id' => $product->external_product_id ? (int) $product->external_product_id : null,
                    'product_name' => (string) $product->product_description,
                    'production_seconds' => $timing['production_seconds'],
                    'lead_time_seconds' => $timing['lead_time_seconds'],
                    'invalid_logs_count' => $timing['invalid_logs_count'],
                ];
            })
            ->filter()
            ->groupBy('product_key')
            ->map(function (Collection $items, string $productKey) use ($periodCountsByProductKey) {
                $stats = $this->buildProductionTimeStats($items);
                $firstItem = $items->first();
                $finishedCount = $items->count();
                $periodFinishedCount = (int) ($periodCountsByProductKey[$productKey] ?? 0);
                $minimumReliableSampleSize = 3;
                $isLowSample = $finishedCount < $minimumReliableSampleSize;
                $invalidLogsCount = (int) $items->sum('invalid_logs_count');

                return [
                    'product_name' => (string) ($firstItem['product_name'] ?? 'Produto sem descrição'),
                    'external_product_id' => $firstItem['external_product_id'] ?? null,
                    'average_seconds' => $stats['average_seconds'],
                    'average_minutes' => round($stats['average_seconds'] / 60, 2),
                    'average_lead_time_seconds' => $stats['average_lead_time_seconds'],
                    'average_lead_time_minutes' => round($stats['average_lead_time_seconds'] / 60, 2),
                    'raw_average_seconds' => $stats['raw_average_seconds'],
                    'raw_average_minutes' => round($stats['raw_average_seconds'] / 60, 2),
                    'raw_average_lead_time_seconds' => $stats['raw_average_lead_time_seconds'],
                    'raw_average_lead_time_minutes' => round($stats['raw_average_lead_time_seconds'] / 60, 2),
                    'outliers_removed_count' => $stats['outliers_removed_count'],
                    'outlier_filter_applied' => $stats['outliers_removed_count'] > 0,
                    'outlier_filter_method' => $stats['outlier_filter_method'],
                    'finished_count' => $finishedCount,
                    'period_finished_count' => $periodFinishedCount,
                    'total_finished_count' => $this->countFinishedProductsForAverageGroup(
                        $firstItem['external_product_id'] ?? null,
                        (string) ($firstItem['product_name'] ?? '')
                    ),
                    'minimum_reliable_sample_size' => $minimumReliableSampleSize,
                    'sample_size_status' => $isLowSample ? 'low' : 'ok',
                    'sample_size_label' => $isLowSample ? 'Amostra baixa' : 'Amostra adequada',
                    'invalid_logs_count' => $invalidLogsCount,
                    'validation_status' => $invalidLogsCount > 0 ? 'warning' : 'ok',
                    'validation_label' => $invalidLogsCount > 0 ? 'Registros inconsistentes ignorados' : 'Registros consistentes',
                ];
            })
            ->sortBy('average_seconds')
            ->take(20)
            ->values()
            ->all();
    }

    private function averageProductionTimeProductKey(Products $product): string
    {
        return $product->external_product_id
            ? 'external_product_id:'.(string) $product->external_product_id
            : 'description:'.(string) $product->product_description;
    }

    private function countFinishedProductsForAverageGroup($externalProductId, string $productName): int
    {
        return Products::query()
            ->where('product_status', 'done')
            ->when(
                ! empty($externalProductId),
                fn ($query) => $query->where('external_product_id', $externalProductId),
                fn ($query) => $query->where('product_description', $productName)
            )
            ->count();
    }

    private function calculateValidatedProductProductionTiming(Collection $logs): array
    {
        $maxStageLogDurationSeconds = 60 * 60 * 24 * 30;
        $validLogs = collect();
        $invalidLogsCount = 0;

        foreach ($logs as $stageLog) {
            $startedAt = $this->resolveStageLogStartedAt($stageLog);

            if (! $startedAt || ! $stageLog->stopped_at || $stageLog->stopped_at->lessThanOrEqualTo($startedAt)) {
                $invalidLogsCount++;

                continue;
            }

            $grossSeconds = (int) $startedAt->diffInSeconds($stageLog->stopped_at);
            if ($grossSeconds <= 0 || $grossSeconds > $maxStageLogDurationSeconds) {
                $invalidLogsCount++;

                continue;
            }

            $pausedSeconds = $this->calculatePausedSecondsForStageLog($stageLog, $stageLog->stopped_at);
            $productionSeconds = max(0, $grossSeconds - $pausedSeconds);
            if ($productionSeconds <= 0) {
                $invalidLogsCount++;

                continue;
            }

            $validLogs->push([
                'started_at' => $startedAt,
                'stopped_at' => $stageLog->stopped_at,
                'production_seconds' => $productionSeconds,
            ]);
        }

        $startedAt = $validLogs->pluck('started_at')->filter()->min();
        $finishedAt = $validLogs->pluck('stopped_at')->filter()->max();
        $productionSeconds = (int) $validLogs->sum('production_seconds');
        $leadTimeSeconds = $startedAt && $finishedAt && $finishedAt->greaterThan($startedAt)
            ? (int) $startedAt->diffInSeconds($finishedAt)
            : $productionSeconds;

        return [
            'production_seconds' => $productionSeconds,
            'lead_time_seconds' => $leadTimeSeconds,
            'invalid_logs_count' => $invalidLogsCount,
        ];
    }

    private function resolveStageLogStartedAt(Stage_log $stageLog): ?CarbonInterface
    {
        if (! $stageLog->started_at || ! $stageLog->stopped_at || $stageLog->stopped_at->greaterThan($stageLog->started_at)) {
            return $stageLog->started_at;
        }

        if ($stageLog->created_at && $stageLog->stopped_at->greaterThan($stageLog->created_at)) {
            return $stageLog->created_at;
        }

        return $stageLog->started_at;
    }

    private function buildProductionTimeStats(Collection $items): array
    {
        $minimumOutlierSampleSize = 5;
        $rawAverageSeconds = (int) round($items->avg('production_seconds') ?? 0);
        $rawAverageLeadTimeSeconds = (int) round($items->avg('lead_time_seconds') ?? 0);
        $filteredItems = $items;
        $outlierFilterMethod = 'none';

        if ($items->count() >= $minimumOutlierSampleSize) {
            $productionSeconds = $items
                ->pluck('production_seconds')
                ->map(fn ($seconds) => (int) $seconds)
                ->sort()
                ->values()
                ->all();
            [$lowerBound, $upperBound] = $this->calculateIqrBounds($productionSeconds);

            $filteredItems = $items
                ->filter(function ($item) use ($lowerBound, $upperBound) {
                    $seconds = (int) ($item['production_seconds'] ?? 0);

                    return $seconds >= $lowerBound && $seconds <= $upperBound;
                })
                ->values();

            if ($filteredItems->isEmpty()) {
                $filteredItems = $items;
            }

            $outlierFilterMethod = 'iqr';
        }

        return [
            'average_seconds' => (int) round($filteredItems->avg('production_seconds') ?? 0),
            'average_lead_time_seconds' => (int) round($filteredItems->avg('lead_time_seconds') ?? 0),
            'raw_average_seconds' => $rawAverageSeconds,
            'raw_average_lead_time_seconds' => $rawAverageLeadTimeSeconds,
            'outliers_removed_count' => $items->count() - $filteredItems->count(),
            'outlier_filter_method' => $outlierFilterMethod,
        ];
    }

    private function calculateIqrBounds(array $sortedValues): array
    {
        $q1 = $this->percentile($sortedValues, 25);
        $q3 = $this->percentile($sortedValues, 75);
        $iqr = $q3 - $q1;

        return [$q1 - (1.5 * $iqr), $q3 + (1.5 * $iqr)];
    }

    private function percentile(array $sortedValues, float $percentile): float
    {
        $count = count($sortedValues);
        if ($count === 0) {
            return 0;
        }

        $position = ($count - 1) * ($percentile / 100);
        $lowerIndex = (int) floor($position);
        $upperIndex = (int) ceil($position);

        if ($lowerIndex === $upperIndex) {
            return (float) $sortedValues[$lowerIndex];
        }

        $weight = $position - $lowerIndex;

        return ((float) $sortedValues[$lowerIndex] * (1 - $weight)) + ((float) $sortedValues[$upperIndex] * $weight);
    }

    private function buildRecentActivity(int $recentLimit): array
    {
        $startedEvents = Stage_log::query()
            ->join('products', 'products.id', '=', 'stages_logs.product_id')
            ->join('orders', 'orders.order_id', '=', 'products.order_id')
            ->join('stages', 'stages.id', '=', 'stages_logs.stage_id')
            ->leftJoin('users', 'users.id', '=', 'stages_logs.user_id')
            ->whereNotNull('stages_logs.started_at')
            ->orderByDesc('stages_logs.started_at')
            ->limit($recentLimit)
            ->get([
                'products.id as product_id',
                'products.product_description',
                'products.order_id',
                'orders.order_sequence',
                'stages.id as stage_id',
                'stages.stage_name',
                'stages_logs.user_id as operator_id',
                'users.name as operator_name',
                'stages_logs.started_at as event_at',
            ])
            ->map(fn ($item) => [
                'event_type' => 'product_started',
                'reference' => [
                    'product_id' => (int) $item->product_id,
                    'product_name' => (string) $item->product_description,
                    'order_id' => (string) $item->order_id,
                    'order_sequence' => (int) $item->order_sequence,
                ],
                'stage' => [
                    'id' => (int) $item->stage_id,
                    'name' => (string) $item->stage_name,
                ],
                'operator' => $item->operator_id ? [
                    'id' => (int) $item->operator_id,
                    'name' => (string) ($item->operator_name ?? 'Operador'),
                ] : null,
                'timestamp' => $this->toIso($item->event_at),
                '_sortable_at' => (string) $item->event_at,
            ]);

        $stopOrFinishEvents = Stage_log::query()
            ->join('products', 'products.id', '=', 'stages_logs.product_id')
            ->join('orders', 'orders.order_id', '=', 'products.order_id')
            ->join('stages', 'stages.id', '=', 'stages_logs.stage_id')
            ->leftJoin('users', 'users.id', '=', 'stages_logs.user_id')
            ->whereNotNull('stages_logs.stopped_at')
            ->orderByDesc('stages_logs.stopped_at')
            ->limit($recentLimit)
            ->get([
                'products.id as product_id',
                'products.product_description',
                'products.order_id',
                'orders.order_sequence',
                'products.product_status',
                'stages.id as stage_id',
                'stages.stage_name',
                'stages_logs.user_id as operator_id',
                'users.name as operator_name',
                'stages_logs.stopped_at as event_at',
            ])
            ->map(function ($item) {
                $eventType = $item->product_status === 'done' ? 'product_finished' : 'product_moved';

                return [
                    'event_type' => $eventType,
                    'reference' => [
                        'product_id' => (int) $item->product_id,
                        'product_name' => (string) $item->product_description,
                        'order_id' => (string) $item->order_id,
                        'order_sequence' => (int) $item->order_sequence,
                    ],
                    'stage' => [
                        'id' => (int) $item->stage_id,
                        'name' => (string) $item->stage_name,
                    ],
                    'operator' => $item->operator_id ? [
                        'id' => (int) $item->operator_id,
                        'name' => (string) ($item->operator_name ?? 'Operador'),
                    ] : null,
                    'timestamp' => $this->toIso($item->event_at),
                    '_sortable_at' => (string) $item->event_at,
                ];
            });

        $pausedEvents = StageLogPause::query()
            ->join('stages_logs', 'stages_logs.id', '=', 'stage_log_pauses.stage_log_id')
            ->join('products', 'products.id', '=', 'stages_logs.product_id')
            ->join('orders', 'orders.order_id', '=', 'products.order_id')
            ->join('stages', 'stages.id', '=', 'stages_logs.stage_id')
            ->leftJoin('users', 'users.id', '=', 'stage_log_pauses.user_id')
            ->whereNotNull('stage_log_pauses.paused_at')
            ->where(function ($query) {
                $query->whereNull('stage_log_pauses.operator_general_pause_id')
                    ->where(function ($scopeQuery) {
                        $scopeQuery->whereNull('stage_log_pauses.pause_scope')
                            ->orWhere('stage_log_pauses.pause_scope', 'product');
                    });
            })
            ->orderByDesc('stage_log_pauses.paused_at')
            ->limit($recentLimit)
            ->get([
                'products.id as product_id',
                'products.product_description',
                'products.order_id',
                'orders.order_sequence',
                'stages.id as stage_id',
                'stages.stage_name',
                'stage_log_pauses.user_id as operator_id',
                'users.name as operator_name',
                'stage_log_pauses.reason',
                'stage_log_pauses.paused_at as event_at',
            ])
            ->map(fn ($item) => [
                'event_type' => 'product_paused',
                'reference' => [
                    'product_id' => (int) $item->product_id,
                    'product_name' => (string) $item->product_description,
                    'order_id' => (string) $item->order_id,
                    'order_sequence' => (int) $item->order_sequence,
                    'reason' => (string) $item->reason,
                ],
                'stage' => [
                    'id' => (int) $item->stage_id,
                    'name' => (string) $item->stage_name,
                ],
                'operator' => $item->operator_id ? [
                    'id' => (int) $item->operator_id,
                    'name' => (string) ($item->operator_name ?? 'Operador'),
                ] : null,
                'timestamp' => $this->toIso($item->event_at),
                '_sortable_at' => (string) $item->event_at,
            ]);

        $resumedEvents = StageLogPause::query()
            ->join('stages_logs', 'stages_logs.id', '=', 'stage_log_pauses.stage_log_id')
            ->join('products', 'products.id', '=', 'stages_logs.product_id')
            ->join('orders', 'orders.order_id', '=', 'products.order_id')
            ->join('stages', 'stages.id', '=', 'stages_logs.stage_id')
            ->leftJoin('users', 'users.id', '=', 'stage_log_pauses.user_id')
            ->whereNotNull('stage_log_pauses.resumed_at')
            ->where(function ($query) {
                $query->whereNull('stage_log_pauses.operator_general_pause_id')
                    ->where(function ($scopeQuery) {
                        $scopeQuery->whereNull('stage_log_pauses.pause_scope')
                            ->orWhere('stage_log_pauses.pause_scope', 'product');
                    });
            })
            ->orderByDesc('stage_log_pauses.resumed_at')
            ->limit($recentLimit)
            ->get([
                'products.id as product_id',
                'products.product_description',
                'products.order_id',
                'orders.order_sequence',
                'stages.id as stage_id',
                'stages.stage_name',
                'stage_log_pauses.user_id as operator_id',
                'users.name as operator_name',
                'stage_log_pauses.reason',
                'stage_log_pauses.resumed_at as event_at',
            ])
            ->map(fn ($item) => [
                'event_type' => 'product_resumed',
                'reference' => [
                    'product_id' => (int) $item->product_id,
                    'product_name' => (string) $item->product_description,
                    'order_id' => (string) $item->order_id,
                    'order_sequence' => (int) $item->order_sequence,
                    'reason' => (string) $item->reason,
                ],
                'stage' => [
                    'id' => (int) $item->stage_id,
                    'name' => (string) $item->stage_name,
                ],
                'operator' => $item->operator_id ? [
                    'id' => (int) $item->operator_id,
                    'name' => (string) ($item->operator_name ?? 'Operador'),
                ] : null,
                'timestamp' => $this->toIso($item->event_at),
                '_sortable_at' => (string) $item->event_at,
            ]);

        $returnedEvents = ProductStageReturn::query()
            ->join('products', 'products.id', '=', 'product_stage_returns.product_id')
            ->join('orders', 'orders.order_id', '=', 'products.order_id')
            ->join('stages as from_stage', 'from_stage.id', '=', 'product_stage_returns.from_stage_id')
            ->join('stages as to_stage', 'to_stage.id', '=', 'product_stage_returns.to_stage_id')
            ->leftJoin('users', 'users.id', '=', 'product_stage_returns.user_id')
            ->orderByDesc('product_stage_returns.returned_at')
            ->limit($recentLimit)
            ->get([
                'products.id as product_id',
                'products.product_description',
                'products.order_id',
                'orders.order_sequence',
                'from_stage.stage_name as from_stage_name',
                'to_stage.id as to_stage_id',
                'to_stage.stage_name as to_stage_name',
                'product_stage_returns.user_id as operator_id',
                'users.name as operator_name',
                'product_stage_returns.reason',
                'product_stage_returns.returned_at as event_at',
            ])
            ->map(fn ($item) => [
                'event_type' => 'product_returned',
                'reference' => [
                    'product_id' => (int) $item->product_id,
                    'product_name' => (string) $item->product_description,
                    'order_id' => (string) $item->order_id,
                    'order_sequence' => (int) $item->order_sequence,
                    'reason' => (string) $item->reason,
                    'from_stage_name' => (string) $item->from_stage_name,
                    'to_stage_name' => (string) $item->to_stage_name,
                ],
                'stage' => [
                    'id' => (int) $item->to_stage_id,
                    'name' => (string) $item->to_stage_name,
                ],
                'operator' => $item->operator_id ? [
                    'id' => (int) $item->operator_id,
                    'name' => (string) ($item->operator_name ?? 'Operador'),
                ] : null,
                'timestamp' => $this->toIso($item->event_at),
                '_sortable_at' => (string) $item->event_at,
            ]);

        $generalPauseEvents = OperatorGeneralPause::query()
            ->leftJoin('users', 'users.id', '=', 'operator_general_pauses.user_id')
            ->select([
                'operator_general_pauses.id',
                'operator_general_pauses.user_id',
                'users.name as operator_name',
                'operator_general_pauses.pause_type',
                'operator_general_pauses.reason',
                'operator_general_pauses.started_at',
                'operator_general_pauses.ended_at',
            ])
            ->withCount('pauses')
            ->orderByDesc('operator_general_pauses.started_at')
            ->limit($recentLimit)
            ->get()
            ->flatMap(function ($item) {
                $baseReference = [
                    'pause_id' => (int) $item->id,
                    'pause_type' => (string) $item->pause_type,
                    'reason' => (string) $item->reason,
                    'products_count' => (int) ($item->pauses_count ?? 0),
                    'duration_seconds' => $item->started_at
                        ? (int) $item->started_at->diffInSeconds($item->ended_at ?? now())
                        : 0,
                ];

                $events = [[
                    'event_type' => 'operator_general_pause_started',
                    'reference' => $baseReference,
                    'stage' => null,
                    'operator' => [
                        'id' => (int) $item->user_id,
                        'name' => (string) ($item->operator_name ?? 'Operador'),
                    ],
                    'timestamp' => $this->toIso($item->started_at),
                    '_sortable_at' => (string) $item->started_at,
                ]];

                if ($item->ended_at) {
                    $events[] = [
                        'event_type' => 'operator_general_pause_finished',
                        'reference' => $baseReference,
                        'stage' => null,
                        'operator' => [
                            'id' => (int) $item->user_id,
                            'name' => (string) ($item->operator_name ?? 'Operador'),
                        ],
                        'timestamp' => $this->toIso($item->ended_at),
                        '_sortable_at' => (string) $item->ended_at,
                    ];
                }

                return $events;
            });

        return collect($startedEvents->all())
            ->merge($stopOrFinishEvents)
            ->merge($pausedEvents)
            ->merge($resumedEvents)
            ->merge($returnedEvents)
            ->merge($generalPauseEvents)
            ->sortByDesc('_sortable_at')
            ->take($recentLimit)
            ->values()
            ->map(function ($item) {
                unset($item['_sortable_at']);

                return $item;
            })
            ->all();
    }

    private function buildOperatorRanking(Carbon $today): array
    {
        return Logs::query()
            ->leftJoin('users', 'users.id', '=', 'logs.user_id')
            ->whereDate('logs.created_at', $today->toDateString())
            ->whereNotNull('logs.user_id')
            ->groupBy('logs.user_id', 'users.name')
            ->orderByDesc(DB::raw('COUNT(logs.id)'))
            ->get([
                'logs.user_id',
                DB::raw('COALESCE(users.name, MAX(logs.user)) as operator_name'),
                DB::raw('COUNT(logs.id) as movements_today'),
                DB::raw("SUM(CASE WHEN LOWER(COALESCE(logs.message, '')) LIKE '%finaliz%' THEN 1 ELSE 0 END) as finalizations_today"),
            ])
            ->map(fn ($item) => [
                'operator' => [
                    'id' => (int) $item->user_id,
                    'name' => (string) $item->operator_name,
                ],
                'movements_today' => (int) $item->movements_today,
                'finalizations_today' => (int) $item->finalizations_today,
            ])
            ->values()
            ->all();
    }

    private function buildStageLogTimingPayload(Stage_log $stageLog): array
    {
        $endedAt = $stageLog->stopped_at ?? now();
        $elapsedSeconds = max(0, $stageLog->started_at?->diffInSeconds($endedAt) ?? 0);
        $pausedSeconds = $this->calculatePausedSecondsForStageLog($stageLog, $endedAt);
        $productiveSeconds = max(0, $elapsedSeconds - $pausedSeconds);

        $currentOpenPause = $stageLog->relationLoaded('pauses')
            ? $stageLog->pauses->first(fn ($p) => is_null($p->resumed_at) && $this->isItemSpecificPause($p))
            : StageLogPause::query()
                ->where('stage_log_id', $stageLog->id)
                ->whereNull('resumed_at')
                ->where(function ($query) {
                    $query->whereNull('operator_general_pause_id')
                        ->where(function ($scopeQuery) {
                            $scopeQuery->whereNull('pause_scope')
                                ->orWhere('pause_scope', 'product');
                        });
                })
                ->latest('id')
                ->first();

        return [
            'stage_log_id' => (int) $stageLog->id,
            'started_at' => $stageLog->started_at?->toISOString(),
            'ended_at' => $stageLog->stopped_at?->toISOString(),
            'elapsed_seconds' => $elapsedSeconds,
            'paused_seconds' => $pausedSeconds,
            'productive_seconds' => $productiveSeconds,
            'is_paused' => ! is_null($currentOpenPause),
            'current_pause_reason' => $currentOpenPause?->reason,
            'current_pause_started_at' => $currentOpenPause?->paused_at?->toISOString(),
        ];
    }

    private function calculatePausedSecondsForStageLog(Stage_log $stageLog, CarbonInterface $until): int
    {
        $pauses = $stageLog->relationLoaded('pauses')
            ? $stageLog->pauses
            : StageLogPause::query()->where('stage_log_id', $stageLog->id)->get();

        return (int) $pauses->filter(fn ($pause) => $this->isItemSpecificPause($pause))->sum(function ($pause) use ($until) {
            if (! $pause->paused_at) {
                return 0;
            }
            $pauseEnd = $pause->resumed_at ?? $until;
            if ($pauseEnd->lessThanOrEqualTo($pause->paused_at)) {
                return 0;
            }

            return $pause->paused_at->diffInSeconds($pauseEnd);
        });
    }

    private function buildPausesPayload(Stage_log $stageLog): array
    {
        $pauses = $stageLog->relationLoaded('pauses')
            ? $stageLog->pauses
            : StageLogPause::query()->where('stage_log_id', $stageLog->id)->orderBy('id')->get();

        return $pauses->filter(fn ($pause) => $this->isItemSpecificPause($pause))->map(fn ($pause) => [
            'id' => (int) $pause->id,
            'reason' => $pause->reason,
            'paused_at' => $pause->paused_at?->toISOString(),
            'resumed_at' => $pause->resumed_at?->toISOString(),
            'created_at' => $pause->created_at?->toISOString(),
            'updated_at' => $pause->updated_at?->toISOString(),
        ])->values()->all();
    }

    private function isItemSpecificPause(StageLogPause $pause): bool
    {
        $scope = strtolower(trim((string) ($pause->pause_scope ?? '')));

        if (! empty($pause->operator_general_pause_id)) {
            return false;
        }

        if ($scope === 'general') {
            return false;
        }

        if ($scope === 'product') {
            return true;
        }

        return $scope === '';
    }

    private function formatAlert(string $type, string $message, int $count, Collection $rows, \Closure $mapper): array
    {
        return [
            'type' => $type,
            'message' => $message,
            'count' => (int) $count,
            'items' => $rows->map($mapper)->values()->all(),
        ];
    }

    private function toIso(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if ($value instanceof CarbonInterface) {
            return $value->toISOString();
        }

        try {
            return Carbon::parse((string) $value)->toISOString();
        } catch (\Throwable) {
            return null;
        }
    }
}
