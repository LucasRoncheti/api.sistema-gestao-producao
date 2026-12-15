<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use App\Models\Orders;
use App\Models\Products;
use App\Models\QueueParallelStage;
use App\Models\Stage_log;
use App\Models\StageLogPause;
use App\Models\StageQueueStage;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

use App\Services\Orders\OrdersService;


class OrdersController extends Controller
{
    public function syncLatestExternalOrders(Request $request)
    {
        $ordersService = new OrdersService();
        $orders = $ordersService->fetchExternalOrders();

        if (!is_array($orders) || !isset($orders['data']) || !is_array($orders['data'])) {
            return response()->json([
                'status' => 'error',
                'message' => 'External API returned invalid payload'
            ], 500);
        }

        $orderLimitId = $ordersService->getLatestOrderIdInDatabase();
        // $orderLimitId = 2890;

        $newOrders = array_values(array_filter($orders['data'], function ($order) use ($orderLimitId) {
            return isset($order['id_pedido']) && (int)$order['id_pedido'] > (int)$orderLimitId;
        }));

        $payload = [];
        $errors = [];
        $productsSynced = [];

        foreach ($newOrders as $i => $order) {

            $dataOrders = [
              
                'order_id'     => isset($order['id_ped']) ? (string)$order['id_ped'] : null,
                'order_sequence' => isset($order['id_pedido']) ? (int)$order['id_pedido'] : null,
                'client_id'    => $order['id_cliente'] ?? null,
                'client_name'  => $order['nome_cliente'] ?? null,
                'order_notes'  =>  null,
                'order_date'   => $order['data_cad_pedido'] ?? null,
                'order_status' => 'pending',
            ];

            $validateOrders = Validator::make($dataOrders, [
                'order_id'     => 'required|integer',
                'order_sequence' => 'required|integer',
                'client_id'    => 'required|integer',
                'client_name'  => 'required|string|max:255',
                'order_notes'  => 'nullable|string',
                'order_date'   => 'required|date_format:Y-m-d H:i:s',
                'order_status' => 'required|in:pending,in_progress,done',
            ]);

            if ($validateOrders->fails()) {
                $errors[] = [
                    'index' => $i,
                    'order_id' => $dataOrders['order_id'],
                    'errors' => $validateOrders->errors()
                ];
                continue;
            }

            $payload[] = [
                'order_id'    => $dataOrders['order_id'],
                'order_sequence' => (int)$dataOrders['order_sequence'],
                'client_id'   => (int)$dataOrders['client_id'],
                'client_name' => $dataOrders['client_name'],
                'order_notes' => $dataOrders['order_notes'],
                'order_date'  => $dataOrders['order_date'],
                'order_status'=> $dataOrders['order_status'],
                'updated_at'  => now(),
                'created_at'  => now(),
            ];
        }

        // salva orders primeiro
        if (!empty($payload)) {
            Orders::upsert(
                $payload,
                ['order_id'],
                ['order_sequence','client_id', 'client_name', 'order_date', 'updated_at']
            );
        }

        // agora sincroniza produtos para cada order nova salva
        foreach ($payload as $savedOrder) {
            $productsSynced[] = $this->syncProductsFromExternal($savedOrder['order_id']);
        }

        return response()->json([
            'status' => 'success',
            'total_from_api' => count($orders['data']),
            'new_orders' => count($newOrders),
            'saved_or_updated' => count($payload),
            'validation_errors_count' => count($errors),
            'validation_errors' => $errors,
            'products_synced' => $productsSynced,
        ], 200);
    }


    /**
     * Sync de produtos recebendo o id_pedido externo (order_id string)
     */
    private function syncProductsFromExternal(string $externalOrderId): array
    {
        $ordersService = new OrdersService();
        $response = $ordersService->fetchExternalOrdersItens($externalOrderId);

        if (!is_array($response) || !isset($response['data']) || !is_array($response['data'])) {
            return [
                'external_order_id' => $externalOrderId,
                'status' => 'error',
                'message' => 'Invalid payload for products'
            ];
        }

        $initialQueueStage = StageQueueStage::query()
            ->where('active', true)
            ->orderBy('stage_queue_id')
            ->orderBy('stage_order')
            ->first();

        if (!$initialQueueStage) {
            return [
                'external_order_id' => $externalOrderId,
                'status' => 'error',
                'message' => 'No active stage/queue configuration found'
            ];
        }

        $payload = [];
        $errors = [];
        $existingProductsByExternalItemId = collect($response['data'])
            ->pluck('id_ped_produto')
            ->filter()
            ->unique()
            ->pipe(function ($externalItemIds) {
                if ($externalItemIds->isEmpty()) {
                    return collect();
                }

                return Products::query()
                    ->whereIn('external_item_id', $externalItemIds->all())
                    ->get(['external_item_id', 'current_stage_id', 'stage_queue_id', 'product_status'])
                    ->keyBy('external_item_id');
            });

        foreach ($response['data'] as $i => $item) {
            $data = [
                'external_item_id' => $item['id_ped_produto'] ?? null,
                'external_product_id' => $item['id_produto'] ?? null,
                'order_id' => $externalOrderId, 
                'product_description' => $item['desc_produto'] ?? null,
                'current_stage_id' => $item['current_stage_id'] ?? null,
                'stage_queue_id' =>$item['stage_queue_id'] ?? null,
            ];

            $v = Validator::make($data, [
                'external_item_id' => 'required|integer',
                'external_product_id' => 'nullable|integer',
                'order_id' => 'required|string|max:255',
                'product_description' => 'required|string|max:255',
                'current_stage_id' => 'nullable|integer',
                'stage_queue_id'=>'nullable|integer'
            ]);

            if ($v->fails()) {
                $errors[] = ['index' => $i, 'errors' => $v->errors()];
                continue;
            }

            $existingProduct = $existingProductsByExternalItemId->get((int) $data['external_item_id']);
            $incomingCurrentStageId = (int) ($data['current_stage_id'] ?? 0);
            $incomingStageQueueId = (int) ($data['stage_queue_id'] ?? 0);
            $existingProductStatus = (string) ($existingProduct->product_status ?? 'pending');
            $isProductInProductionFlow = $existingProduct && $existingProductStatus !== 'pending';
            $defaultCurrentStageId = (int) $initialQueueStage->stage_id;
            $defaultStageQueueId = (int) $initialQueueStage->stage_queue_id;

            // Após iniciar produção local, não deixamos o sync externo sobrescrever o avanço de etapas.
            $currentStageId = $isProductInProductionFlow
                ? (int) ($existingProduct->current_stage_id ?: $defaultCurrentStageId)
                : ($incomingCurrentStageId !== 0
                    ? $incomingCurrentStageId
                    : (int) ($existingProduct->current_stage_id ?? $defaultCurrentStageId));

            $stageQueueId = $isProductInProductionFlow
                ? (int) ($existingProduct->stage_queue_id ?: $defaultStageQueueId)
                : ($incomingStageQueueId !== 0
                    ? $incomingStageQueueId
                    : (int) ($existingProduct->stage_queue_id ?? $defaultStageQueueId));

            $payload[] = [
                'external_item_id' => (int)$data['external_item_id'],
                'external_product_id' => $data['external_product_id'] ? (int)$data['external_product_id'] : null,
                'order_id' => (string)$data['order_id'],
                'product_description' => $data['product_description'],
                'product_status' => $existingProductStatus,
                'current_stage_id' => $currentStageId,
                'stage_queue_id' => $stageQueueId,
                'product_barcode' => (int)$data['external_item_id'],
                'updated_at' => now(),
                'created_at' => now(),
            ];
        }

        if (!empty($payload)) {
            Products::upsert(
                $payload,
                ['external_item_id'],
                [
                    'external_product_id',
                    'order_id',
                    'product_description',
                    'current_stage_id',
                    'stage_queue_id',
                    'updated_at'
                ]
            );
        }

        return [
            'external_order_id' => $externalOrderId,
            'total_from_api' => count($response['data']),
            'saved_or_updated' => count($payload),
            'validation_errors_count' => count($errors),
        ];
    }



    public function index(Request $request){
        $orders = Orders::all();
        $products = [];
        foreach($orders as $order){
            $order->products=Products::where('order_id',$order->order_id)
            ->leftJoin('stages','products.current_stage_id','=','stages.id')
            ->leftJoin('stage_queues','products.stage_queue_id','=','stage_queues.id')
            ->select('products.*','stages.stage_name as current_stage_name','stage_queues.queue_name as stage_queue_name')
            ->get();

            $productIds = $order->products->pluck('id')->all();
            $stageLogsByProductId = empty($productIds)
                ? collect()
                : Stage_log::query()
                    ->whereIn('product_id', $productIds)
                    ->orderBy('id')
                    ->with(['pauses' => fn ($query) => $query->orderBy('id')])
                    ->get(['id', 'product_id', 'stage_id', 'started_at', 'stopped_at'])
                    ->groupBy('product_id');

            $order->products = $order->products->map(function ($product) use ($stageLogsByProductId) {
                $logs = $stageLogsByProductId->get((int) $product->id, collect())
                    ->map(function ($log) {
                        $timing = $this->buildStageLogTimingPayload($log);
                        $pauses = $this->buildPausesPayload($log);
                        $isPaused = (bool) ($timing['is_paused'] ?? false);

                        return [
                            'id' => (int) $log->id,
                            'stage_id' => (int) $log->stage_id,
                            'started_at' => $this->toIsoString($log->started_at),
                            'stopped_at' => $this->toIsoString($log->stopped_at),
                            'status' => $log->stopped_at ? 'done' : ($isPaused ? 'paused' : 'in_progress'),
                            'timing' => $timing,
                            'current_pause_reason' => $timing['current_pause_reason'] ?? null,
                            'current_pause_started_at' => $timing['current_pause_started_at'] ?? null,
                            'pauses' => $pauses,
                        ];
                    })
                    ->values();

                $product->stage_logs = $logs;
                $product->completed_stage_ids = $logs
                    ->filter(fn ($entry) => ! empty($entry['stopped_at']))
                    ->pluck('stage_id')
                    ->unique()
                    ->values();

                return $product;
            });
            $products[]=$order;
        }

        return response()->json([
            'status' => 'success',
            'data'=> $products,
        ], 200);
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

    private function calculatePausedSecondsForStageLog($pauses, CarbonInterface $until): int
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



    function updateOrderNotes(Request $request,$orderId){
    $hasSnakeCase = $request->exists('order_notes');
    $hasCamelCase = $request->exists('orderNotes');

    if (! $hasSnakeCase && ! $hasCamelCase) {
        return response()->json([
            'message' => 'Envie o campo order_notes ou orderNotes.',
        ], 422);
    }

    $normalizedPayload = [
        'order_notes' => $hasSnakeCase
            ? $request->input('order_notes')
            : $request->input('orderNotes'),
    ];

    validator($normalizedPayload, [
        'order_notes' => 'nullable|string',
    ])->validate();

    $order = Orders::where('id', $orderId)
        ->orWhere('order_id', (string) $orderId)
        ->first();

    if (!$order) {
        return response()->json(['message' => 'Pedido não encontrado'], 404);
    }

    $order->update($normalizedPayload);
    return response()->json([
        'status'=>'success',
        'message'=>'Pedido atualizado com sucesso',
        'data'=>$order
    ]);
    }


    function startProduction(Request $request,$orderId){
        $order = Orders::where('order_id', $orderId)->first();

        if (!$order) {
            return response()->json(['message' => 'Pedido não encontrado'], 404);
        }

        if($order->order_status !== 'pending') {
            return response()->json(['message' => 'Produção só pode ser iniciada para pedidos com status "pending"'], 400);
        }

        DB::transaction(function () use ($order) {
            $pendingProducts = Products::query()
                ->where('order_id', $order->order_id)
                ->where('product_status', 'pending')
                ->get();

            $queueIds = $pendingProducts
                ->pluck('stage_queue_id')
                ->filter()
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values();

            $parallelStageIdsByQueue = QueueParallelStage::query()
                ->whereIn('stage_queue_id', $queueIds->all())
                ->where('active', true)
                ->get(['stage_queue_id', 'stage_id'])
                ->groupBy('stage_queue_id')
                ->map(function ($rows) {
                    return $rows->pluck('stage_id')
                        ->map(fn ($id) => (int) $id)
                        ->unique()
                        ->values();
                });

            $firstStageByQueue = StageQueueStage::query()
                ->where('active', true)
                ->whereIn('stage_queue_id', $queueIds->all())
                ->orderBy('stage_order')
                ->get()
                ->groupBy('stage_queue_id')
                ->map(function ($items, $queueId) use ($parallelStageIdsByQueue) {
                    $parallelIds = $parallelStageIdsByQueue->get((int) $queueId, collect());
                    $firstMainStage = $items->first(function ($row) use ($parallelIds) {
                        return ! $parallelIds->contains((int) $row->stage_id);
                    });

                    return $firstMainStage ?? $items->first();
                });

            foreach ($pendingProducts as $product) {
                $firstQueueStage = $firstStageByQueue->get((int) $product->stage_queue_id);
                if (! $firstQueueStage) {
                    continue;
                }

                if ((int) $product->current_stage_id !== (int) $firstQueueStage->stage_id) {
                    $product->update([
                        'current_stage_id' => (int) $firstQueueStage->stage_id,
                    ]);
                }
            }

            $order->update(['order_status' => 'in_progress']);
        });

        return response()->json([
            'status'=>'success',
            'message'=>'Produção iniciada para o pedido '.$order->order_id,
            'data'=>$order
        ]);
    }


    

    
}
