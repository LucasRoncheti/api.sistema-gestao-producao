<?php

namespace App\Services\Dashboard;

use App\Models\Logs;
use App\Models\Orders;
use App\Models\Products;
use App\Models\QueueParallelStage;
use App\Models\Stage;
use App\Models\StageLogPause;
use App\Models\Stage_log;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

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
            'alerts' => $this->buildAlerts(),
            'charts' => $this->buildCharts($today, $periodStart, $days, $pipeline),
            'recent_activity' => $this->buildRecentActivity($recentLimit),
            'operator_ranking' => $this->buildOperatorRanking($today),
            'meta' => [
                'generated_at' => now()->toISOString(),
                'days' => $days,
                'recent_limit' => $recentLimit,
                'pipeline_product_limit' => $pipelineProductLimit,
            ],
        ];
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
                        $stageStatus = !empty($timing['is_paused']) ? 'paused' : 'in_progress';
                    }

                    return [
                        'id' => (int) $item->id,
                        'name' => (string) $item->product_description,
                        'status' => $stageStatus,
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
        ];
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

        return collect($startedEvents->all())
            ->merge($stopOrFinishEvents)
            ->merge($pausedEvents)
            ->merge($resumedEvents)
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
            ? $stageLog->pauses->first(fn ($p) => is_null($p->resumed_at))
            : StageLogPause::query()
                ->where('stage_log_id', $stageLog->id)
                ->whereNull('resumed_at')
                ->latest('id')
                ->first();

        return [
            'stage_log_id' => (int) $stageLog->id,
            'started_at' => $stageLog->started_at?->toISOString(),
            'ended_at' => $stageLog->stopped_at?->toISOString(),
            'elapsed_seconds' => $elapsedSeconds,
            'paused_seconds' => $pausedSeconds,
            'productive_seconds' => $productiveSeconds,
            'is_paused' => !is_null($currentOpenPause),
            'current_pause_reason' => $currentOpenPause?->reason,
            'current_pause_started_at' => $currentOpenPause?->paused_at?->toISOString(),
        ];
    }

    private function calculatePausedSecondsForStageLog(Stage_log $stageLog, CarbonInterface $until): int
    {
        $pauses = $stageLog->relationLoaded('pauses')
            ? $stageLog->pauses
            : StageLogPause::query()->where('stage_log_id', $stageLog->id)->get(['paused_at', 'resumed_at']);

        return (int) $pauses->sum(function ($pause) use ($until) {
            if (!$pause->paused_at) return 0;
            $pauseEnd = $pause->resumed_at ?? $until;
            if ($pauseEnd->lessThanOrEqualTo($pause->paused_at)) return 0;
            return $pause->paused_at->diffInSeconds($pauseEnd);
        });
    }

    private function buildPausesPayload(Stage_log $stageLog): array
    {
        $pauses = $stageLog->relationLoaded('pauses')
            ? $stageLog->pauses
            : StageLogPause::query()->where('stage_log_id', $stageLog->id)->orderBy('id')->get();

        return $pauses->map(fn ($pause) => [
            'id' => (int) $pause->id,
            'reason' => $pause->reason,
            'paused_at' => $pause->paused_at?->toISOString(),
            'resumed_at' => $pause->resumed_at?->toISOString(),
            'created_at' => $pause->created_at?->toISOString(),
            'updated_at' => $pause->updated_at?->toISOString(),
        ])->values()->all();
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

