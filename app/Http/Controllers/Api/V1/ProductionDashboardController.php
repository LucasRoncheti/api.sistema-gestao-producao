<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\OperatorGeneralPause;
use App\Models\ProductionProductVariation;
use App\Models\Products;
use App\Models\QueueParallelStage;
use App\Models\Stage_log;
use App\Models\StageLogPause;
use App\Services\Orders\OrderCancellationService;
use App\Services\Orders\ProductionDeliveryDeadline;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

class ProductionDashboardController extends Controller
{
    public function authenticateBadge(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $user) {
            return response()->json([
                'message' => 'Usuário não autenticado.',
            ], 401);
        }

        $payload = $request->validate([
            'barcode' => ['required', 'string', 'size:8', 'alpha_num'],
        ]);

        if (! $user->status) {
            return response()->json([
                'authenticated' => false,
                'message' => 'Usuário desativado.',
            ], 403);
        }

        if (strcasecmp((string) $user->barcode, $payload['barcode']) !== 0) {
            return response()->json([
                'authenticated' => false,
                'message' => 'Crachá inválido.',
            ], 401);
        }

        $stages = $user->stages()
            ->select('stages.id', 'stages.stage_key', 'stages.stage_name')
            ->orderBy('stages.id')
            ->get();

        if ($stages->isEmpty()) {
            return response()->json([
                'authenticated' => false,
                'message' => 'Operador não possui etapa vinculada.',
            ], 403);
        }

        $firstStage = $stages->first();

        return response()->json([
            'authenticated' => true,
            'message' => 'Autenticado',
            'operator' => [
                'userId' => (int) $user->id,
                'userName' => (string) $user->name,
                'userLogin' => (string) $user->login,
                'stageId' => (int) $firstStage->id,
                'stageKey' => (string) $firstStage->stage_key,
                'stageName' => (string) $firstStage->stage_name,
            ],
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $user) {
            return response()->json([
                'message' => 'Usuário não autenticado.',
            ], 401);
        }

        $stages = $user->stages()
            ->select('stages.id', 'stages.stage_key', 'stages.stage_name')
            ->orderBy('stages.id')
            ->get();

        if ($stages->isEmpty()) {
            return response()->json([
                'message' => 'Operador não possui etapa vinculada.',
            ], 403);
        }

        $requestedStageId = $request->integer('stage_id');
        $requestedStageKey = $request->get('stage_key');

        $selectedStage = null;

        if (! empty($requestedStageId)) {
            $selectedStage = $stages->firstWhere('id', $requestedStageId);
        } elseif (! empty($requestedStageKey)) {
            $selectedStage = $stages->firstWhere('stage_key', $requestedStageKey);
        }

        if (! $selectedStage) {
            $selectedStage = $stages->first();
        }

        $this->ensureParallelQueueRowsForDashboard();

        $selectColumns = [
            'products.id',
            'production_item_queues.id as production_item_queue_id',
            'products.order_id',
            'products.product_notes',
            'production_item_queues.current_stage_id',
            'production_item_queues.stage_queue_id',
            'production_item_queues.status as queue_status',
            'production_item_queues.position as queue_position',
            'orders.order_sequence',
            'orders.order_status',
            'orders.expected_delivery_date',
            'orders.cancelled_at',
            'orders.cancelled_by',
            'orders.cancellation_reason',
            'orders.order_notes',
            'orders.client_name',
            'orders.client_city',
            'orders.carrier_name',
            'orders.invoice_number',
            'products.product_description',
            'products.is_refurbishment',
            'products.is_removed',
            'products.product_barcode',
            'stages.stage_key',
            'stages.stage_name',
            'stage_queues.queue_name',
            'products.product_status',
            'products.created_at',
            'products.updated_at',
            'current_stage_queue.stage_order as current_stage_order',
        ];

        if (Schema::hasColumn('orders', 'production_priority')) {
            $selectColumns[] = 'orders.production_priority';
        }

        if (Schema::hasColumn('orders', 'vhsys_order_notes')) {
            $selectColumns[] = 'orders.vhsys_order_notes';
        }

        if (Schema::hasColumn('products', 'product_quantity')) {
            $selectColumns[] = 'products.product_quantity';
        }

        if (Schema::hasColumn('products', 'product_image_url')) {
            $selectColumns[] = 'products.product_image_url';
        }

        if (Schema::hasColumn('products', 'admin_paused')) {
            $selectColumns[] = 'products.admin_paused';
            $selectColumns[] = 'products.admin_pause_reason';
            $selectColumns[] = 'products.admin_paused_at';
        }

        $rawItems = Products::query()
            ->join('orders', 'orders.order_id', '=', 'products.order_id')
            ->join('production_item_queues', 'production_item_queues.product_id', '=', 'products.id')
            ->join('stage_queue_stages as selected_stage_queue', function ($join) use ($selectedStage) {
                $join->on('selected_stage_queue.stage_queue_id', '=', 'production_item_queues.stage_queue_id')
                    ->where('selected_stage_queue.active', true)
                    ->where('selected_stage_queue.stage_id', '=', $selectedStage->id);
            })
            ->leftJoin('stage_queue_stages as current_stage_queue', function ($join) {
                $join->on('current_stage_queue.stage_queue_id', '=', 'production_item_queues.stage_queue_id')
                    ->on('current_stage_queue.stage_id', '=', 'production_item_queues.current_stage_id')
                    ->where('current_stage_queue.active', true);
            })
            ->leftJoin('stages', 'stages.id', '=', 'production_item_queues.current_stage_id')
            ->leftJoin('stage_queues', 'stage_queues.id', '=', 'production_item_queues.stage_queue_id')
            ->where(function ($query) {
                $query
                    ->where(function ($activeQuery) {
                        $activeQuery
                            ->where('products.product_status', '!=', 'done')
                            ->whereNotIn('production_item_queues.status', ['done', 'skipped'])
                            ->where('orders.order_status', 'in_progress');
                    })
                    ->orWhere(function ($cancelledQuery) {
                        $cancelledQuery
                            ->where('orders.order_status', OrderCancellationService::CANCELLED_STATUS)
                            ->where('orders.cancelled_at', '>=', now()->subDays(OrderCancellationService::OPERATOR_VISIBILITY_DAYS));
                    });
            })
            ->orderByRaw(Schema::hasColumn('orders', 'production_priority') ? 'orders.production_priority is null asc' : '0 asc')
            ->orderByRaw(Schema::hasColumn('orders', 'production_priority') ? 'orders.production_priority asc' : '0 asc')
            ->orderBy('production_item_queues.position')
            ->orderBy('production_item_queues.created_at')
            ->orderBy('products.created_at')
            ->select($selectColumns)
            ->get();

        $queueIds = $rawItems
            ->pluck('stage_queue_id')
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        $parallelRowsByQueue = QueueParallelStage::query()
            ->whereIn('stage_queue_id', $queueIds)
            ->where('active', true)
            ->get()
            ->groupBy('stage_queue_id');

        $stageLogsForSelectedStage = Stage_log::query()
            ->whereIn('product_id', $rawItems->pluck('id')->all())
            ->where('stage_id', $selectedStage->id)
            ->orderByDesc('id')
            ->with(['pauses' => fn ($query) => $query->orderBy('id')])
            ->get([
                'id',
                'product_id',
                'production_item_queue_id',
                'stage_id',
                'started_at',
                'stopped_at',
                'created_at',
                'updated_at',
            ]);

        $openStageLogsByProduct = $stageLogsForSelectedStage
            ->filter(fn ($log) => is_null($log->stopped_at))
            ->groupBy(fn ($log) => (int) $log->product_id.':'.(int) $log->production_item_queue_id)
            ->map(fn ($logs) => $logs->first());

        $completedStageLogsByProduct = $stageLogsForSelectedStage
            ->filter(fn ($log) => ! is_null($log->stopped_at))
            ->groupBy(fn ($log) => (int) $log->product_id.':'.(int) $log->production_item_queue_id)
            ->map(fn ($logs) => $logs->first());

        $completedProductIdsForSelectedStage = $completedStageLogsByProduct
            ->keys()
            ->flip();
        $variationsByProductId = ProductionProductVariation::query()
            ->whereIn('production_product_id', $rawItems->pluck('id')->all())
            ->with('productVariation')
            ->get()
            ->groupBy('production_product_id');

        $items = $rawItems
            ->filter(function ($item) use ($selectedStage, $parallelRowsByQueue, $openStageLogsByProduct, $completedProductIdsForSelectedStage) {
                $productId = (int) $item->id;
                $queueKey = $productId.':'.(int) $item->production_item_queue_id;

                if ((string) $item->order_status === OrderCancellationService::CANCELLED_STATUS) {
                    return true;
                }

                if (isset($completedProductIdsForSelectedStage[$queueKey])) {
                    return false;
                }

                // Em andamento nesta etapa selecionada deve aparecer sempre.
                if ($openStageLogsByProduct->has($queueKey)) {
                    return true;
                }

                // Caso a etapa atual do produto seja a etapa selecionada.
                if ((int) $item->current_stage_id === (int) $selectedStage->id) {
                    return true;
                }

                if ((int) $item->current_stage_id === 0 || empty($item->current_stage_order)) {
                    return false;
                }

                $queueParallelRows = $parallelRowsByQueue->get((int) $item->stage_queue_id, collect());
                if ($queueParallelRows->isEmpty()) {
                    return false;
                }

                $selectedStageParallelRule = $queueParallelRows
                    ->firstWhere('stage_id', (int) $selectedStage->id);

                if (! $selectedStageParallelRule) {
                    return false;
                }

                $currentOrder = (int) $item->current_stage_order;
                $parallelEndOrder = (int) $selectedStageParallelRule->parallel_end_order;

                // Em paralelo: exibe "em espera" (antes de iniciar) e também durante a janela paralela.
                return $currentOrder <= $parallelEndOrder;
            })
            ->map(function ($item) use ($selectedStage, $openStageLogsByProduct, $completedStageLogsByProduct, $variationsByProductId) {
                $queueKey = (int) $item->id.':'.(int) $item->production_item_queue_id;
                $openStageLog = $openStageLogsByProduct->get($queueKey);
                $completedStageLog = $completedStageLogsByProduct->get($queueKey);

                $isCancelled = (string) $item->order_status === OrderCancellationService::CANCELLED_STATUS
                    || (bool) $item->is_removed;
                $stageStatus = $isCancelled ? OrderCancellationService::CANCELLED_STATUS : 'pending';
                $startedAt = null;
                $finishedAt = null;
                $timing = null;
                $currentPauseStartedAt = null;
                $pauses = [];
                $currentStageLogPayload = null;

                if ($isCancelled) {
                    $startedAt = null;
                    $finishedAt = null;
                } elseif ($completedStageLog) {
                    $stageStatus = 'done';
                    $startedAt = $this->toIsoString($completedStageLog->started_at)
                        ?? $this->toIsoString($completedStageLog->created_at);
                    $finishedAt = $this->toIsoString($completedStageLog->stopped_at)
                        ?? $this->toIsoString($completedStageLog->updated_at);
                } elseif ($openStageLog) {
                    $startedAt = $this->toIsoString($openStageLog->started_at)
                        ?? $this->toIsoString($openStageLog->created_at);

                    $timing = $this->buildStageLogTimingPayload($openStageLog);
                    $currentPauseStartedAt = $timing['current_pause_started_at'] ?? null;
                    $pauses = $this->buildPausesPayload($openStageLog);
                    $currentStageLogPayload = [
                        'id' => (int) $openStageLog->id,
                        'stage_id' => (int) $openStageLog->stage_id,
                        'started_at' => $this->toIsoString($openStageLog->started_at),
                        'stopped_at' => $this->toIsoString($openStageLog->stopped_at),
                        'timing' => $timing,
                    ];

                    $stageStatus = ! empty($timing['is_paused']) ? 'paused' : 'in_progress';
                }

                $isCurrentSelectedStage = (int) $item->current_stage_id === (int) $selectedStage->id;
                $displayStageKey = $isCurrentSelectedStage ? (string) $item->stage_key : (string) $selectedStage->stage_key;
                $displayStageName = $isCurrentSelectedStage ? (string) $item->stage_name : (string) $selectedStage->stage_name;
                $productVariations = $variationsByProductId->get((int) $item->id, collect())->map(fn ($allocation) => [
                    'id' => (int) $allocation->product_variation_id,
                    'name' => (string) $allocation->productVariation->name,
                    'quantity' => (float) $allocation->quantity,
                    'thumbnail_url' => $allocation->productVariation->thumbnail_path ? Storage::disk('public')->url($allocation->productVariation->thumbnail_path) : null,
                ])->values();
                $productImageUrl = $productVariations->pluck('thumbnail_url')->filter()->first() ?: ($item->product_image_url ?? null);

                return [
                    'id' => (int) $item->id,
                    'production_item_queue_id' => (int) $item->production_item_queue_id,
                    'productionItemQueueId' => (int) $item->production_item_queue_id,
                    'orderId' => (string) $item->order_id,
                    'order_id' => (string) $item->order_id,
                    'orderSequence' => (int) $item->order_sequence,
                    'order_sequence' => (int) $item->order_sequence,
                    'orderStatus' => (string) $item->order_status,
                    'order_status' => (string) $item->order_status,
                    'delivery_deadline' => app(ProductionDeliveryDeadline::class)->forOrder($item->expected_delivery_date, ! $isCancelled),
                    'isCancelled' => $isCancelled,
                    'is_cancelled' => $isCancelled,
                    'cancelledAt' => $this->toIsoString($item->cancelled_at),
                    'cancelled_at' => $this->toIsoString($item->cancelled_at),
                    'cancellationReason' => $item->cancellation_reason ?? null,
                    'cancellation_reason' => $item->cancellation_reason ?? null,
                    'orderPriority' => isset($item->production_priority) ? (int) $item->production_priority : null,
                    'order_priority' => isset($item->production_priority) ? (int) $item->production_priority : null,
                    'clientName' => (string) $item->client_name,
                    'clientCity' => $item->client_city ?? null,
                    'client_city' => $item->client_city ?? null,
                    'carrierName' => $item->carrier_name ?? null,
                    'carrier_name' => $item->carrier_name ?? null,
                    'invoiceNumber' => $item->invoice_number ?? null,
                    'invoice_number' => $item->invoice_number ?? null,
                    'isRemoved' => (bool) $item->is_removed,
                    'is_removed' => (bool) $item->is_removed,
                    'is_refurbishment' => (bool) $item->is_refurbishment,
                    'productDescription' => (string) $item->product_description,
                    'product_description' => (string) $item->product_description,
                    'productQuantity' => $item->product_quantity ?? null,
                    'product_quantity' => $item->product_quantity ?? null,
                    'productImageUrl' => $productImageUrl,
                    'product_image_url' => $productImageUrl,
                    'productVariations' => $productVariations,
                    'product_variations' => $productVariations,
                    'adminPaused' => (bool) ($item->admin_paused ?? false),
                    'admin_paused' => (bool) ($item->admin_paused ?? false),
                    'adminPauseReason' => $item->admin_pause_reason ?? null,
                    'admin_pause_reason' => $item->admin_pause_reason ?? null,
                    'adminPausedAt' => $this->toIsoString($item->admin_paused_at ?? null),
                    'admin_paused_at' => $this->toIsoString($item->admin_paused_at ?? null),
                    'vhsysOrderNotes' => $item->vhsys_order_notes ?? null,
                    'vhsys_order_notes' => $item->vhsys_order_notes ?? null,
                    'order_notes' => $item->order_notes,
                    'orderNotes' => $item->order_notes,
                    'product_notes' => $item->product_notes,
                    'productNotes' => $item->product_notes,
                    'product_barcode' => $item->product_barcode,
                    'productBarcode' => (string) $item->product_barcode,
                    'stage_id' => (int) $selectedStage->id,
                    'stageId' => (int) $selectedStage->id,
                    'stageKey' => $displayStageKey,
                    'stageName' => $displayStageName,
                    'queueName' => $item->queue_name,
                    'status' => $stageStatus,
                    'timing' => $timing,
                    'current_pause_started_at' => $currentPauseStartedAt,
                    'pauses' => $pauses,
                    'current_stage_log' => $currentStageLogPayload,
                    'createdAt' => $this->toIsoString($item->created_at),
                    'updatedAt' => $this->toIsoString($item->updated_at),
                    'startedAt' => $startedAt,
                    'finishedAt' => $finishedAt,
                ];
            })
            ->values();

        return response()->json([
            'operator' => [
                'userId' => (int) $user->id,
                'userName' => (string) $user->name,
                'userLogin' => (string) $user->login,
                'stageId' => (int) $selectedStage->id,
                'stageKey' => (string) $selectedStage->stage_key,
                'stageName' => (string) $selectedStage->stage_name,
            ],
            'open_general_pause' => $this->buildOpenGeneralPausePayload((int) $user->id),
            'items' => $items,
        ]);
    }

    private function buildOpenGeneralPausePayload(int $userId): ?array
    {
        $pause = OperatorGeneralPause::query()
            ->where('user_id', $userId)
            ->whereNull('ended_at')
            ->latest('id')
            ->first();

        if (! $pause) {
            return null;
        }

        return [
            'id' => (int) $pause->id,
            'user_id' => (int) $pause->user_id,
            'pause_type' => (string) $pause->pause_type,
            'reason' => (string) $pause->reason,
            'started_at' => $this->toIsoString($pause->started_at),
            'ended_at' => $this->toIsoString($pause->ended_at),
            'duration_seconds' => $pause->started_at ? (int) $pause->started_at->diffInSeconds(now()) : 0,
        ];
    }

    private function ensureParallelQueueRowsForDashboard(): void
    {
        if (! Schema::hasTable('production_item_queues')) {
            return;
        }

        Products::query()
            ->join('orders', 'orders.order_id', '=', 'products.order_id')
            ->leftJoin('production_item_queues', 'production_item_queues.product_id', '=', 'products.id')
            ->where('orders.order_status', 'in_progress')
            ->where('orders.order_status', '!=', OrderCancellationService::CANCELLED_STATUS)
            ->where('products.product_status', '!=', 'done')
            ->whereNotNull('products.stage_queue_id')
            ->whereNull('production_item_queues.id')
            ->select([
                'products.id',
                'products.stage_queue_id',
                'products.current_stage_id',
                'products.product_status',
                'products.created_at',
                'products.updated_at',
            ])
            ->get()
            ->each(function ($product) {
                DB::table('production_item_queues')->insert([
                    'product_id' => $product->id,
                    'stage_queue_id' => $product->stage_queue_id,
                    'current_stage_id' => $product->current_stage_id,
                    'position' => 1,
                    'status' => in_array($product->product_status, ['pending', 'in_progress', 'done'], true)
                        ? $product->product_status
                        : 'pending',
                    'created_at' => $product->created_at ?? now(),
                    'updated_at' => $product->updated_at ?? now(),
                ]);

                $queueId = DB::table('production_item_queues')
                    ->where('product_id', $product->id)
                    ->orderBy('position')
                    ->value('id');

                if ($queueId && Schema::hasColumn('stages_logs', 'production_item_queue_id')) {
                    DB::table('stages_logs')
                        ->where('product_id', $product->id)
                        ->whereNull('production_item_queue_id')
                        ->update(['production_item_queue_id' => $queueId]);
                }
            });
    }

    private function toIsoString(mixed $value): ?string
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

    private function buildStageLogTimingPayload(Stage_log $stageLog): array
    {
        $endedAt = $stageLog->stopped_at ?? now();
        $elapsedSeconds = max(0, $stageLog->started_at?->diffInSeconds($endedAt) ?? 0);
        $pauses = $stageLog->relationLoaded('pauses')
            ? $stageLog->pauses
            : $stageLog->pauses()->orderBy('id')->get();

        $currentOpenPause = $pauses
            ->whereNull('resumed_at')
            ->sortByDesc('id')
            ->first();

        $pausedSeconds = $this->calculatePausedSecondsForStageLog($pauses, $endedAt);
        $productiveSeconds = max(0, $elapsedSeconds - $pausedSeconds);

        return [
            'stage_log_id' => (int) $stageLog->id,
            'started_at' => $this->toIsoString($stageLog->started_at),
            'ended_at' => $this->toIsoString($stageLog->stopped_at),
            'elapsed_seconds' => $elapsedSeconds,
            'paused_seconds' => $pausedSeconds,
            'productive_seconds' => $productiveSeconds,
            'is_paused' => ! is_null($currentOpenPause),
            'current_pause_reason' => $currentOpenPause?->reason,
            'current_pause_started_at' => $this->toIsoString($currentOpenPause?->paused_at),
        ];
    }

    private function calculatePausedSecondsForStageLog(Collection $pauses, CarbonInterface $until): int
    {
        return (int) $pauses->sum(function (StageLogPause $pause) use ($until) {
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
            : $stageLog->pauses()->orderBy('id')->get();

        return $pauses
            ->map(fn (StageLogPause $pause) => [
                'id' => (int) $pause->id,
                'reason' => $pause->reason,
                'paused_at' => $this->toIsoString($pause->paused_at),
                'resumed_at' => $this->toIsoString($pause->resumed_at),
                'ended_at' => $this->toIsoString($pause->resumed_at),
                'is_open' => is_null($pause->resumed_at),
            ])
            ->values()
            ->all();
    }
}
