<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Orders;
use App\Models\ProductionItemQueue;
use App\Models\ProductionProductVariation;
use App\Models\Products;
use App\Models\ProdutoVhsys;
use App\Models\QueueParallelStage;
use App\Models\Stage_log;
use App\Models\StageLogPause;
use App\Models\StageQueueStage;
use App\Models\VhsysOrderSyncCandidate;
use App\Models\VhsysOrderSyncState;
use App\Services\Orders\OrderCancellationService;
use App\Services\Orders\OrdersService;
use App\Services\Stock\ProductionStockService;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class OrdersController extends Controller
{
    public function syncLatestExternalOrders(Request $request)
    {
        $ordersService = new OrdersService;
        $syncState = VhsysOrderSyncState::current();
        $isFullScan = $syncState->full_scan_completed_at === null;
        $orders = $ordersService->fetchExternalOrders($isFullScan);

        if (! is_array($orders) || ! isset($orders['data']) || ! is_array($orders['data'])) {
            $externalMessage = is_array($orders)
                ? trim((string) ($orders['message'] ?? $orders['data'] ?? ''))
                : '';
            $externalCode = is_array($orders)
                ? trim((string) ($orders['code'] ?? ''))
                : '';
            $externalStatus = is_array($orders)
                ? trim((string) ($orders['status'] ?? ''))
                : '';

            if ($externalStatus === 'error' || $externalMessage !== '') {
                return response()->json([
                    'status' => 'error',
                    'message' => 'A API externa retornou erro ao buscar pedidos: '
                        .($externalMessage !== '' ? $externalMessage : 'resposta sem detalhes')
                        .($externalCode !== '' ? " (codigo {$externalCode})" : ''),
                ], 502);
            }

            return response()->json([
                'status' => 'error',
                'message' => 'A API externa retornou uma resposta em formato inesperado ao buscar pedidos.',
            ], 502);
        }

        $listedOrders = $orders['data'];
        $eligibleOrders = array_values(array_filter($listedOrders, function ($order) {
            return $this->isInProgressExternalStatus($order['status_pedido'] ?? null);
        }));
        $queuedOrders = array_values(array_filter($listedOrders, function ($order) {
            return ! $this->isInProgressExternalStatus($order['status_pedido'] ?? null);
        }));
        $ignoredByStatus = count($queuedOrders);

        $this->queueExternalOrders($queuedOrders);

        $checkedCandidates = 0;
        $promotedCandidates = 0;

        if (! $isFullScan) {
            $candidates = VhsysOrderSyncCandidate::query()
                ->orderByRaw('last_checked_at IS NOT NULL')
                ->orderBy('last_checked_at')
                ->orderBy('id')
                ->limit(10)
                ->get();

            foreach ($candidates as $candidate) {
                $checkedCandidates++;
                $details = $ordersService->fetchExternalOrder($candidate->external_order_id);
                $detailsData = is_array($details['data'] ?? null) ? $details['data'] : null;

                if ($detailsData === null) {
                    $candidate->update(['last_checked_at' => now()]);
                    continue;
                }

                $currentOrder = array_replace($candidate->snapshot, $detailsData, [
                    'id_ped' => $candidate->external_order_id,
                    'id_pedido' => $candidate->order_sequence,
                ]);

                if ($this->isInProgressExternalStatus($currentOrder['status_pedido'] ?? null)) {
                    $eligibleOrders[] = $currentOrder;
                    $promotedCandidates++;
                    continue;
                }

                $candidate->update([
                    'external_status' => $currentOrder['status_pedido'] ?? null,
                    'snapshot' => $currentOrder,
                    'last_checked_at' => now(),
                ]);
            }
        }

        $eligibleByExternalId = [];
        foreach ($eligibleOrders as $eligibleOrder) {
            $externalOrderId = trim((string) ($eligibleOrder['id_ped'] ?? ''));
            if ($externalOrderId !== '') {
                $eligibleByExternalId[$externalOrderId] = $eligibleOrder;
            }
        }
        $eligibleOrders = array_values($eligibleByExternalId);
        $eligibleExternalIds = array_values(array_unique(array_filter(array_map(
            fn ($order) => isset($order['id_ped']) ? trim((string) $order['id_ped']) : null,
            $eligibleOrders
        ))));
        $existingExternalIds = Orders::query()
            ->whereIn('order_id', $eligibleExternalIds)
            ->pluck('order_id')
            ->mapWithKeys(fn ($orderId) => [(string) $orderId => true])
            ->all();

        if ($existingExternalIds !== []) {
            VhsysOrderSyncCandidate::query()
                ->whereIn('external_order_id', array_keys($existingExternalIds))
                ->delete();
        }

        $newOrders = array_values(array_filter($eligibleOrders, function ($order) use ($existingExternalIds) {
            $externalOrderId = isset($order['id_ped']) ? trim((string) $order['id_ped']) : '';

            return $externalOrderId !== '' && ! isset($existingExternalIds[$externalOrderId]);
        }));

        $payload = [];
        $errors = [];
        $productsSynced = [];
        $hasVhsysOrderNotes = Schema::hasColumn('orders', 'vhsys_order_notes');

        foreach ($newOrders as $i => $order) {
            $externalOrderId = isset($order['id_ped']) ? (string) $order['id_ped'] : null;
            $orderDetails = $hasVhsysOrderNotes && $externalOrderId ? $ordersService->fetchExternalOrder($externalOrderId) : null;
            $orderDetailsData = is_array($orderDetails['data'] ?? null) ? $orderDetails['data'] : [];
            $vhsysOrderNotes = $this->extractVhsysOrderNotes($orderDetailsData ?: $order);

            $dataOrders = [

                'order_id' => $externalOrderId,
                'order_sequence' => isset($order['id_pedido']) ? (int) $order['id_pedido'] : null,
                'client_id' => $order['id_cliente'] ?? null,
                'client_name' => $order['nome_cliente'] ?? null,
                'order_notes' => null,
                'order_date' => $order['data_cad_pedido'] ?? null,
                'order_status' => 'pending',
            ];

            if ($hasVhsysOrderNotes) {
                $dataOrders['vhsys_order_notes'] = $vhsysOrderNotes;
            }

            $validateOrders = Validator::make($dataOrders, [
                'order_id' => 'required|string|max:255',
                'order_sequence' => 'required|integer',
                'client_id' => 'required|integer',
                'client_name' => 'required|string|max:255',
                'order_notes' => 'nullable|string',
                'vhsys_order_notes' => 'nullable|string',
                'order_date' => 'required|date_format:Y-m-d H:i:s',
                'order_status' => 'required|in:pending,in_progress,done,cancelled',
            ]);

            if ($validateOrders->fails()) {
                $errors[] = [
                    'index' => $i,
                    'order_id' => $dataOrders['order_id'],
                    'errors' => $validateOrders->errors(),
                ];

                continue;
            }

            $payload[] = [
                'order_id' => $dataOrders['order_id'],
                'order_sequence' => (int) $dataOrders['order_sequence'],
                'client_id' => (int) $dataOrders['client_id'],
                'client_name' => $dataOrders['client_name'],
                'order_notes' => $dataOrders['order_notes'],
                'order_date' => $dataOrders['order_date'],
                'order_status' => $dataOrders['order_status'],
                'updated_at' => now(),
                'created_at' => now(),
            ];

            if ($hasVhsysOrderNotes) {
                $payload[array_key_last($payload)]['vhsys_order_notes'] = $dataOrders['vhsys_order_notes'];
            }
        }

        // salva orders primeiro
        if (! empty($payload)) {
            $updateColumns = ['order_sequence', 'client_id', 'client_name', 'order_date', 'updated_at'];

            if ($hasVhsysOrderNotes) {
                $updateColumns[] = 'vhsys_order_notes';
            }

            Orders::upsert(
                $payload,
                ['order_id'],
                $updateColumns
            );

            VhsysOrderSyncCandidate::query()
                ->whereIn('external_order_id', array_column($payload, 'order_id'))
                ->delete();
        }

        // Sincroniza produtos somente dos pedidos ainda ausentes no banco local.
        foreach ($payload as $savedOrder) {
            $productsSynced[] = $this->syncProductsFromExternal($savedOrder['order_id']);
        }

        Log::info('Sincronizacao geral VHSYS concluida', [
            'requested_by' => $request->user()?->id,
            'total_consulted' => count($orders['data']),
            'ignored_by_status' => $ignoredByStatus,
            'eligible_status' => count($eligibleOrders),
            'synchronized' => count($payload),
            'full_scan' => $isFullScan,
            'queue_checked' => $checkedCandidates,
            'queue_promoted' => $promotedCandidates,
        ]);

        if ($isFullScan) {
            $syncState->update(['full_scan_completed_at' => now()]);
        }

        return response()->json([
            'status' => 'success',
            'total_from_api' => count($orders['data']),
            'ignored_by_status' => $ignoredByStatus,
            'eligible_status' => count($eligibleOrders),
            'new_orders' => count($newOrders),
            'saved_or_updated' => count($payload),
            'validation_errors_count' => count($errors),
            'validation_errors' => $errors,
            'products_synced' => $productsSynced,
            'full_scan' => $isFullScan,
            'queue_pending' => VhsysOrderSyncCandidate::query()->count(),
            'queue_checked' => $checkedCandidates,
            'queue_promoted' => $promotedCandidates,
        ], 200);
    }

     private function queueExternalOrders(array $orders): void {
        $rows = collect($orders)
            ->filter(fn ($order) => trim((string) ($order['id_ped'] ?? '')) !== '')
            ->map(fn ($order) => [
                'external_order_id' => trim((string) $order['id_ped']),
                'order_sequence' => isset($order['id_pedido']) ? (int) $order['id_pedido'] : null,
                'external_status' => $order['status_pedido'] ?? null,
                'snapshot' => json_encode($order, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'last_checked_at' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ])
            ->values()
            ->all();

        if ($rows === []) {
            return;
        }

        VhsysOrderSyncCandidate::query()->upsert(
            $rows,
            ['external_order_id'],
            ['order_sequence', 'external_status', 'snapshot', 'updated_at']
        );
    }

    private function isInProgressExternalStatus(mixed $status): bool
    {
        $normalized = Str::lower(preg_replace('/\s+/u', ' ', trim((string) $status)) ?? '');

        return $normalized === Str::lower('Em Andamento');
    }

    /**
     * Sync de produtos recebendo o id_pedido externo (order_id string)
     */
    private function syncProductsFromExternal(string $externalOrderId): array
    {
        $ordersService = new OrdersService;
        $response = $ordersService->fetchExternalOrdersItens($externalOrderId);

        if (! is_array($response) || ! isset($response['data']) || ! is_array($response['data'])) {
            return [
                'external_order_id' => $externalOrderId,
                'status' => 'error',
                'message' => 'Invalid payload for products',
            ];
        }

        $initialQueueStage = StageQueueStage::query()
            ->where('active', true)
            ->orderBy('stage_queue_id')
            ->orderBy('stage_order')
            ->first();

        if (! $initialQueueStage) {
            return [
                'external_order_id' => $externalOrderId,
                'status' => 'error',
                'message' => 'No active stage/queue configuration found',
            ];
        }

        $payload = [];
        $errors = [];
        $productDetailsCache = [];
        $hasProductQuantity = Schema::hasColumn('products', 'product_quantity');
        $hasProductImageUrl = Schema::hasColumn('products', 'product_image_url');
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
            $externalProductId = $item['id_produto'] ?? null;
            $productDetailsData = [];

            if ($hasProductImageUrl && ! empty($externalProductId)) {
                $cacheKey = (string) $externalProductId;

                if (! array_key_exists($cacheKey, $productDetailsCache)) {
                    $externalProduct = $ordersService->fetchExternalProduct($externalProductId);
                    $productDetailsCache[$cacheKey] = is_array($externalProduct['data'] ?? null)
                        ? $externalProduct['data']
                        : [];
                }

                $productDetailsData = $productDetailsCache[$cacheKey];
            }

            $data = [
                'external_item_id' => $item['id_ped_produto'] ?? null,
                'external_product_id' => $externalProductId,
                'order_id' => $externalOrderId,
                'product_description' => $item['desc_produto'] ?? null,
                'current_stage_id' => $item['current_stage_id'] ?? null,
                'stage_queue_id' => $item['stage_queue_id'] ?? null,
            ];

            if ($hasProductQuantity) {
                $data['product_quantity'] = $this->normalizeProductQuantity($item['qtde_produto'] ?? null);
            }

            if ($hasProductImageUrl) {
                $data['product_image_url'] = $this->extractProductImageUrl($productDetailsData);
            }

            $v = Validator::make($data, [
                'external_item_id' => 'required|integer',
                'external_product_id' => 'nullable|integer',
                'order_id' => 'required|string|max:255',
                'product_description' => 'required|string|max:255',
                'product_quantity' => 'nullable|numeric',
                'product_image_url' => 'nullable|string',
                'current_stage_id' => 'nullable|integer',
                'stage_queue_id' => 'nullable|integer',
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
                'external_item_id' => (int) $data['external_item_id'],
                'external_product_id' => $data['external_product_id'] ? (int) $data['external_product_id'] : null,
                'order_id' => (string) $data['order_id'],
                'product_description' => $data['product_description'],
                'product_status' => $existingProductStatus,
                'current_stage_id' => $currentStageId,
                'stage_queue_id' => $stageQueueId,
                'product_barcode' => (int) $data['external_item_id'],
                'updated_at' => now(),
                'created_at' => now(),
            ];

            if ($hasProductQuantity) {
                $payload[array_key_last($payload)]['product_quantity'] = $data['product_quantity'];
            }

            if ($hasProductImageUrl) {
                $payload[array_key_last($payload)]['product_image_url'] = $data['product_image_url'];
            }
        }

        if (! empty($payload)) {
            $updateColumns = [
                'external_product_id',
                'order_id',
                'product_description',
                'current_stage_id',
                'stage_queue_id',
                'updated_at',
            ];

            if ($hasProductQuantity) {
                $updateColumns[] = 'product_quantity';
            }

            if ($hasProductImageUrl) {
                $updateColumns[] = 'product_image_url';
            }

            Products::upsert(
                $payload,
                ['external_item_id'],
                $updateColumns
            );
        }

        return [
            'external_order_id' => $externalOrderId,
            'total_from_api' => count($response['data']),
            'saved_or_updated' => count($payload),
            'validation_errors_count' => count($errors),
        ];
    }

    public function previewVhsysNewItems(Request $request, $orderId)
    {
        $order = $this->findOrder($orderId);

        if (! $order) {
            return response()->json(['message' => 'Pedido nao encontrado.'], 404);
        }

        $vhsysOrderNotes = $this->syncVhsysOrderNotes($order);
        $externalItems = $this->fetchNormalizedExternalOrderItems((string) $order->order_id);
        if (! $externalItems['ok']) {
            return response()->json([
                'status' => 'error',
                'message' => $externalItems['message'],
                'validation_errors' => $externalItems['errors'] ?? [],
            ], $externalItems['http_status'] ?? 502);
        }

        $newItems = $this->filterNewExternalItems($externalItems['items']);

        return response()->json([
            'status' => 'success',
            'message' => count($newItems) > 0
                ? 'Foram encontrados novos itens no VHSYS.'
                : 'Nenhum item novo encontrado no VHSYS para este pedido.',
            'data' => [
                'order_id' => (string) $order->order_id,
                'order_sequence' => (int) $order->order_sequence,
                'total_from_vhsys' => count($externalItems['items']),
                'new_items_count' => count($newItems),
                'new_items' => array_values($newItems),
                'vhsys_order_notes' => $vhsysOrderNotes,
            ],
        ]);
    }

    public function refreshFromVhsys(Request $request, $orderId)
    {
        $order = $this->findOrder($orderId);
        if (! $order) {
            return response()->json(['message' => 'Pedido nao encontrado.'], 404);
        }

        $service = new OrdersService;
        $orderResponse = $service->fetchExternalOrder((string) $order->order_id);
        $externalOrder = is_array($orderResponse['data'] ?? null) ? $orderResponse['data'] : null;
        if (! is_array($externalOrder)) {
            return response()->json(['status' => 'error', 'message' => 'Nao foi possivel consultar o pedido no VHSYS. Nenhum dado foi alterado.'], 502);
        }

        $externalItems = $this->fetchNormalizedExternalOrderItems((string) $order->order_id);
        if (! $externalItems['ok']) {
            return response()->json([
                'status' => 'error',
                'message' => $externalItems['message'].' Nenhum dado foi alterado.',
                'validation_errors' => $externalItems['errors'] ?? [],
            ], $externalItems['http_status'] ?? 502);
        }

        $incoming = collect($externalItems['items'])->keyBy('external_item_id');
        $result = DB::transaction(function () use ($order, $externalOrder, $incoming) {
            $lockedOrder = Orders::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            $existing = Products::query()->where('order_id', $lockedOrder->order_id)->lockForUpdate()->get();
            $conflicts = [];

            foreach ($existing as $product) {
                $item = $incoming->get((int) $product->external_item_id);
                if (! $item || $product->product_status === 'pending') {
                    continue;
                }
                $oldQuantity = (float) ($product->product_quantity ?? 0);
                $newQuantity = (float) ($item['product_quantity'] ?? 0);
                if ($newQuantity < $oldQuantity) {
                    $conflicts[] = [
                        'external_item_id' => (int) $product->external_item_id,
                        'description' => $product->product_description,
                        'current_quantity' => $oldQuantity,
                        'vhsys_quantity' => $newQuantity,
                        'product_status' => $product->product_status,
                        'message' => 'A quantidade foi reduzida, mas o item ja iniciou a producao.',
                    ];
                }
            }

            if ($conflicts !== []) {
                return ['conflicts' => $conflicts];
            }

            $orderChanges = $this->externalOrderPayload($externalOrder);
            $beforeOrder = $lockedOrder->only(array_keys($orderChanges));
            $lockedOrder->fill($orderChanges)->save();
            $changedOrderFields = array_keys(array_filter($orderChanges, fn ($value, $key) => $beforeOrder[$key] != $value, ARRAY_FILTER_USE_BOTH));
            $added = $updated = $removed = [];

            foreach ($incoming as $externalItemId => $item) {
                $product = $existing->firstWhere('external_item_id', (int) $externalItemId);
                if (! $product) {
                    $product = Products::create([
                        'order_id' => $lockedOrder->order_id,
                        'external_item_id' => (int) $externalItemId,
                        'external_product_id' => $item['external_product_id'],
                        'product_description' => $item['product_description'],
                        'product_quantity' => $item['product_quantity'],
                        'product_image_url' => $item['product_image_url'],
                        'external_additional_info' => $item['external_additional_info'] ?? null,
                        'product_status' => 'pending',
                        'current_stage_id' => $item['current_stage_id'],
                        'stage_queue_id' => $item['stage_queue_id'],
                        'product_barcode' => (int) $externalItemId,
                    ]);
                    $added[] = (int) $externalItemId;

                    continue;
                }

                $values = [
                    'external_product_id' => $item['external_product_id'],
                    'product_description' => $item['product_description'],
                    'product_quantity' => $item['product_quantity'],
                    'product_image_url' => $item['product_image_url'],
                    'external_additional_info' => $item['external_additional_info'] ?? null,
                    'is_removed' => false,
                    'removed_at' => null,
                ];
                $product->fill($values);
                if ($product->isDirty()) {
                    $updated[] = (int) $externalItemId;
                    $product->save();
                }
            }

            foreach ($existing as $product) {
                if (! $incoming->has((int) $product->external_item_id) && ! $product->is_removed) {
                    $product->update(['is_removed' => true, 'removed_at' => now()]);
                    $removed[] = (int) $product->external_item_id;
                }
            }

            return compact('changedOrderFields', 'added', 'updated', 'removed') + ['conflicts' => []];
        });

        if ($result['conflicts'] !== []) {
            return response()->json([
                'status' => 'conflict',
                'message' => 'A atualizacao foi cancelada porque ha reducao de quantidade em itens ja iniciados. Nenhum dado foi alterado.',
                'data' => $result,
            ], 409);
        }

        Log::info('Pedido atualizado individualmente pelo VHSYS', [
            'requested_by' => $request->user()?->id,
            'order_id' => $order->order_id,
            'changes' => $result,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Pedido atualizado integralmente pelo VHSYS.',
            'data' => $result,
        ]);
    }

    private function externalOrderPayload(array $data): array
    {
        $first = function (array $keys) use ($data) {
            foreach ($keys as $key) {
                if (array_key_exists($key, $data) && $data[$key] !== '') {
                    return $data[$key];
                }
            }

            return null;
        };

        return [
            'client_id' => (int) ($first(['id_cliente', 'cliente_id']) ?? 0),
            'client_name' => (string) ($first(['nome_cliente', 'razao_cliente', 'cliente']) ?? ''),
            'client_address' => $first(['endereco_cliente', 'endereco', 'endereco_entrega']),
            'client_city' => $first(['cidade_cliente', 'cidade', 'cidade_entrega']),
            'client_state' => $first(['uf_cliente', 'estado', 'uf']),
            'vhsys_order_notes' => $this->extractVhsysOrderNotes($data),
            'invoice_number' => $first(['numero_nota_fiscal', 'numero_nf', 'nota_fiscal']),
            'carrier_name' => $first(['nome_transportadora', 'transportadora']),
            'order_date' => $first(['data_cad_pedido', 'data_pedido']) ?: now(),
            'external_status' => $first(['status_pedido']),
            'order_total' => $this->normalizeMoney($first(['valor_total_pedido', 'total_pedido', 'valor_total'])),
            'external_payload' => $data,
            'external_synced_at' => now(),
        ];
    }

    private function normalizeMoney(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        $normalized = trim((string) $value);
        if (str_contains($normalized, ',')) {
            $normalized = str_replace(['.', ','], ['', '.'], $normalized);
        }

        return is_numeric($normalized) ? number_format((float) $normalized, 2, '.', '') : null;
    }

    public function addVhsysNewItems(Request $request, $orderId)
    {
        $payload = $request->validate([
            'external_item_ids' => ['required', 'array', 'min:1'],
            'external_item_ids.*' => ['required', 'integer'],
        ]);

        $order = $this->findOrder($orderId);

        if (! $order) {
            return response()->json(['message' => 'Pedido nao encontrado.'], 404);
        }

        $vhsysOrderNotes = $this->syncVhsysOrderNotes($order);
        $externalItems = $this->fetchNormalizedExternalOrderItems((string) $order->order_id);
        if (! $externalItems['ok']) {
            return response()->json([
                'status' => 'error',
                'message' => $externalItems['message'],
                'validation_errors' => $externalItems['errors'] ?? [],
            ], $externalItems['http_status'] ?? 502);
        }

        $selectedIds = collect($payload['external_item_ids'])
            ->map(fn ($id) => (int) $id)
            ->filter()
            ->unique()
            ->values();

        $itemsByExternalId = collect($externalItems['items'])->keyBy('external_item_id');
        $missingSelectedIds = $selectedIds
            ->reject(fn ($id) => $itemsByExternalId->has($id))
            ->values()
            ->all();

        if (! empty($missingSelectedIds)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Alguns itens selecionados nao foram encontrados no retorno atual do VHSYS.',
                'missing_external_item_ids' => $missingSelectedIds,
            ], 422);
        }

        $selectedItems = $selectedIds
            ->map(fn ($id) => $itemsByExternalId->get($id))
            ->filter()
            ->values();

        $result = DB::transaction(function () use ($order, $selectedItems, $selectedIds) {
            $lockedOrder = Orders::query()
                ->whereKey($order->id)
                ->lockForUpdate()
                ->first();

            $existingIds = Products::query()
                ->whereIn('external_item_id', $selectedIds->all())
                ->lockForUpdate()
                ->pluck('external_item_id')
                ->map(fn ($id) => (int) $id)
                ->all();

            $existingIdsLookup = array_fill_keys($existingIds, true);
            $addedItems = [];
            $skippedExistingIds = [];

            foreach ($selectedItems as $item) {
                $externalItemId = (int) $item['external_item_id'];

                if (isset($existingIdsLookup[$externalItemId])) {
                    $skippedExistingIds[] = $externalItemId;

                    continue;
                }

                $createPayload = [
                    'external_item_id' => $externalItemId,
                    'external_product_id' => $item['external_product_id'] ? (int) $item['external_product_id'] : null,
                    'order_id' => (string) $lockedOrder->order_id,
                    'product_description' => $item['product_description'],
                    'product_status' => 'pending',
                    'current_stage_id' => (int) $item['current_stage_id'],
                    'stage_queue_id' => (int) $item['stage_queue_id'],
                    'product_barcode' => $externalItemId,
                ];

                if (Schema::hasColumn('products', 'product_quantity')) {
                    $createPayload['product_quantity'] = $item['product_quantity'] ?? null;
                }

                if (Schema::hasColumn('products', 'product_image_url')) {
                    $createPayload['product_image_url'] = $item['product_image_url'] ?? null;
                }

                $product = Products::create($createPayload);

                $addedItems[] = $this->formatVhsysNewItem($product->toArray());
                $existingIdsLookup[$externalItemId] = true;
            }

            if (! empty($addedItems) && $lockedOrder->order_status === 'done') {
                $lockedOrder->update(['order_status' => 'pending']);
            }

            return [
                'added_items' => $addedItems,
                'skipped_existing_external_item_ids' => array_values(array_unique($skippedExistingIds)),
            ];
        });

        return response()->json([
            'status' => 'success',
            'message' => count($result['added_items']) > 0
                ? 'Novos itens adicionados ao pedido com sucesso.'
                : 'Nenhum item novo foi adicionado. Os itens selecionados ja existiam no pedido.',
            'data' => [
                'order_id' => (string) $order->order_id,
                'added_items_count' => count($result['added_items']),
                'added_items' => $result['added_items'],
                'skipped_existing_external_item_ids' => $result['skipped_existing_external_item_ids'],
                'vhsys_order_notes' => $vhsysOrderNotes,
            ],
        ]);
    }

    private function findOrder(string|int $orderId): ?Orders
    {
        return Orders::query()
            ->where('id', $orderId)
            ->orWhere('order_id', (string) $orderId)
            ->first();
    }

    private function fetchNormalizedExternalOrderItems(string $externalOrderId): array
    {
        $ordersService = new OrdersService;
        $response = $ordersService->fetchExternalOrdersItens($externalOrderId);

        if (! is_array($response) || ! isset($response['data']) || ! is_array($response['data'])) {
            $externalMessage = is_array($response)
                ? trim((string) ($response['message'] ?? $response['error'] ?? ''))
                : '';

            return [
                'ok' => false,
                'message' => 'Nao foi possivel consultar os itens do pedido no VHSYS: '
                    .($externalMessage !== '' ? $externalMessage : 'resposta vazia ou indisponivel da API externa.'),
                'http_status' => 502,
            ];
        }

        $initialQueueStage = $this->getInitialQueueStage();
        if (! $initialQueueStage) {
            return [
                'ok' => false,
                'message' => 'Nenhuma fila/etapa ativa foi configurada para iniciar novos itens.',
                'http_status' => 409,
            ];
        }

        $errors = [];
        $items = [];
        $productDetailsCache = [];
        $hasProductQuantity = Schema::hasColumn('products', 'product_quantity');
        $hasProductImageUrl = Schema::hasColumn('products', 'product_image_url');

        foreach ($response['data'] as $i => $item) {
            $externalProductId = $item['id_produto'] ?? null;
            $productDetailsData = [];

            if ($hasProductImageUrl && ! empty($externalProductId)) {
                $cacheKey = (string) $externalProductId;

                if (! array_key_exists($cacheKey, $productDetailsCache)) {
                    $externalProduct = $ordersService->fetchExternalProduct($externalProductId);
                    $productDetailsCache[$cacheKey] = is_array($externalProduct['data'] ?? null)
                        ? $externalProduct['data']
                        : [];
                }

                $productDetailsData = $productDetailsCache[$cacheKey];
            }

            $data = [
                'external_item_id' => $item['id_ped_produto'] ?? null,
                'external_product_id' => $externalProductId,
                'order_id' => $externalOrderId,
                'product_description' => $item['desc_produto'] ?? null,
                'current_stage_id' => (int) $initialQueueStage->stage_id,
                'stage_queue_id' => (int) $initialQueueStage->stage_queue_id,
            ];

            if ($hasProductQuantity) {
                $data['product_quantity'] = $this->normalizeProductQuantity($item['qtde_produto'] ?? null);
            }

            if ($hasProductImageUrl) {
                $data['product_image_url'] = $this->extractProductImageUrl($productDetailsData);
            }

            $v = Validator::make($data, [
                'external_item_id' => 'required|integer',
                'external_product_id' => 'nullable|integer',
                'order_id' => 'required|string|max:255',
                'product_description' => 'required|string|max:255',
                'product_quantity' => 'nullable|numeric',
                'product_image_url' => 'nullable|string',
                'current_stage_id' => 'required|integer',
                'stage_queue_id' => 'required|integer',
            ]);

            if ($v->fails()) {
                $errors[] = ['index' => $i, 'external_item_id' => $data['external_item_id'], 'errors' => $v->errors()];

                continue;
            }

            $items[] = $this->formatVhsysNewItem($data);
            $items[array_key_last($items)]['external_additional_info'] = $item;
        }

        return [
            'ok' => true,
            'items' => $items,
            'errors' => $errors,
        ];
    }

    private function getInitialQueueStage(): ?StageQueueStage
    {
        return StageQueueStage::query()
            ->where('active', true)
            ->orderBy('stage_queue_id')
            ->orderBy('stage_order')
            ->first();
    }

    private function filterNewExternalItems(array $items): array
    {
        $externalItemIds = collect($items)
            ->pluck('external_item_id')
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        if ($externalItemIds->isEmpty()) {
            return [];
        }

        $existingIds = Products::query()
            ->whereIn('external_item_id', $externalItemIds->all())
            ->pluck('external_item_id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $existingLookup = array_fill_keys($existingIds, true);

        return collect($items)
            ->reject(fn ($item) => isset($existingLookup[(int) $item['external_item_id']]))
            ->values()
            ->all();
    }

    private function formatVhsysNewItem(array $item): array
    {
        return [
            'external_item_id' => (int) $item['external_item_id'],
            'external_product_id' => isset($item['external_product_id']) && $item['external_product_id'] !== null
                ? (int) $item['external_product_id']
                : null,
            'product_description' => (string) $item['product_description'],
            'product_quantity' => $item['product_quantity'] ?? null,
            'product_image_url' => $item['product_image_url'] ?? null,
            'current_stage_id' => isset($item['current_stage_id']) ? (int) $item['current_stage_id'] : null,
            'stage_queue_id' => isset($item['stage_queue_id']) ? (int) $item['stage_queue_id'] : null,
        ];
    }

    private function syncVhsysOrderNotes(Orders $order): ?string
    {
        if (! Schema::hasColumn('orders', 'vhsys_order_notes')) {
            return null;
        }

        $ordersService = new OrdersService;
        $response = $ordersService->fetchExternalOrder((string) $order->order_id);
        $data = is_array($response['data'] ?? null) ? $response['data'] : [];

        if ($data === []) {
            return $order->vhsys_order_notes ?? null;
        }

        $vhsysOrderNotes = $this->extractVhsysOrderNotes($data);
        $order->update([
            'vhsys_order_notes' => $vhsysOrderNotes,
        ]);

        return $vhsysOrderNotes;
    }

    private function extractVhsysOrderNotes(array $order): ?string
    {
        foreach ([
            'obs_pedido',
            'observacao_pedido',
            'pedido_observacao',
            'observacao',
            'observacoes',
            'obs',
            'info_complementar',
            'dados_adicionais',
        ] as $key) {
            $value = trim((string) ($order[$key] ?? ''));

            if ($value !== '') {
                return $value;
            }
        }

        return null;
    }

    private function normalizeProductQuantity(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        $normalized = str_replace(',', '.', trim((string) $value));

        return is_numeric($normalized)
            ? number_format((float) $normalized, 4, '.', '')
            : null;
    }

    private function extractProductImageUrl(array $product): ?string
    {
        $directKeys = [
            'product_image_url',
            'image_url',
            'url_imagem',
            'imagem_url',
            'url',
            'src',
            'link',
            'path',
            'arquivo',
            'arquivo_url',
            'url_original',
            'url_thumb',
            'url_miniatura',
            'imagem_produto',
            'foto_produto',
            'foto',
            'imagem',
            'image',
        ];

        foreach ($directKeys as $key) {
            $value = trim((string) ($product[$key] ?? ''));

            if ($value !== '') {
                return $value;
            }
        }

        $images = $product['imagens'] ?? $product['images'] ?? [];
        if (! is_array($images)) {
            return null;
        }

        foreach ($images as $image) {
            if (is_string($image) && trim($image) !== '') {
                return Products::normalizeProductImageUrl(trim($image));
            }

            if (! is_array($image)) {
                continue;
            }

            foreach ([
                'url',
                'src',
                'link',
                'path',
                'arquivo',
                'arquivo_url',
                'url_imagem',
                'imagem_url',
                'url_original',
                'url_thumb',
                'url_miniatura',
                'foto_thumb',
                'foto_grande',
                'imagem',
                'image',
                'foto',
                'foto_produto',
            ] as $key) {
                $value = trim((string) ($image[$key] ?? ''));

                if ($value !== '') {
                    return Products::normalizeProductImageUrl($value);
                }
            }
        }

        return null;
    }

    public function index(Request $request)
    {
        $orders = Orders::all();
        $orderIds = $orders->pluck('order_id')->all();
        $productsByOrderId = empty($orderIds)
            ? collect()
            : Products::query()
                ->whereIn('products.order_id', $orderIds)
                ->leftJoin('stages', 'products.current_stage_id', '=', 'stages.id')
                ->leftJoin('stage_queues', 'products.stage_queue_id', '=', 'stage_queues.id')
                ->select('products.*', 'stages.stage_name as current_stage_name', 'stage_queues.queue_name as stage_queue_name')
                ->get()
                ->groupBy('order_id');

        $allProducts = $productsByOrderId->flatten(1);
        $productIds = $allProducts->pluck('id')->all();
        $stageLogsByProductId = empty($productIds)
            ? collect()
            : Stage_log::query()
                ->whereIn('product_id', $productIds)
                ->orderBy('id')
                ->with(['pauses' => fn ($query) => $query->orderBy('id')])
                ->get(['id', 'product_id', 'stage_id', 'started_at', 'stopped_at'])
                ->groupBy('product_id');

        $queueSequencesByProductId = Schema::hasTable('production_item_queues') && ! empty($productIds)
            ? ProductionItemQueue::query()
                ->whereIn('production_item_queues.product_id', $productIds)
                ->leftJoin('stage_queues', 'stage_queues.id', '=', 'production_item_queues.stage_queue_id')
                ->leftJoin('stages', 'stages.id', '=', 'production_item_queues.current_stage_id')
                ->orderBy('production_item_queues.position')
                ->get([
                    'production_item_queues.id',
                    'production_item_queues.product_id',
                    'production_item_queues.stage_queue_id',
                    'production_item_queues.current_stage_id',
                    'production_item_queues.position',
                    'production_item_queues.status',
                    'production_item_queues.started_at',
                    'production_item_queues.finished_at',
                    'stage_queues.queue_name',
                    'stages.stage_name as current_stage_name',
                ])
                ->groupBy('product_id')
            : collect();
        $variationsByProductId = empty($productIds) ? collect() : ProductionProductVariation::query()
            ->whereIn('production_product_id', $productIds)
            ->with('productVariation')
            ->get()
            ->groupBy('production_product_id');

        $missingImageProductIds = $allProducts
            ->filter(fn ($product) => empty($product->product_image_url) && ! empty($product->external_product_id))
            ->pluck('external_product_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();
        $vhsysImagesByProductId = $missingImageProductIds->isEmpty()
            ? collect()
            : ProdutoVhsys::query()
                ->whereIn('id_vhsys', $missingImageProductIds->all())
                ->get(['id_vhsys', 'dados_json'])
                ->mapWithKeys(fn ($item) => [
                    (int) $item->id_vhsys => is_array($item->dados_json)
                        ? $this->extractProductImageUrl($item->dados_json)
                        : null,
                ]);

        foreach ($orders as $order) {
            $orderProducts = $productsByOrderId->get($order->order_id, collect())
                ->map(function ($product) use ($stageLogsByProductId, $queueSequencesByProductId, $vhsysImagesByProductId, $variationsByProductId) {
                    if (empty($product->product_image_url) && ! empty($product->external_product_id)) {
                        $product->product_image_url = $vhsysImagesByProductId->get((int) $product->external_product_id);
                    }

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
                    $product->queue_sequence = $queueSequencesByProductId
                        ->get((int) $product->id, collect())
                        ->map(fn ($row) => [
                            'id' => (int) $row->id,
                            'product_id' => (int) $row->product_id,
                            'stage_queue_id' => (int) $row->stage_queue_id,
                            'stage_queue_name' => (string) ($row->queue_name ?? ''),
                            'current_stage_id' => $row->current_stage_id ? (int) $row->current_stage_id : null,
                            'current_stage_name' => $row->current_stage_name ?? null,
                            'position' => (int) $row->position,
                            'status' => (string) $row->status,
                            'started_at' => $this->toIsoString($row->started_at),
                            'finished_at' => $this->toIsoString($row->finished_at),
                        ])
                        ->values();
                    $product->product_variations = $variationsByProductId->get((int) $product->id, collect())->map(fn ($allocation) => [
                        'id' => (int) $allocation->product_variation_id,
                        'name' => (string) $allocation->productVariation->name,
                        'quantity' => (float) $allocation->quantity,
                        'thumbnail_url' => $allocation->productVariation->thumbnail_path ? Storage::disk('public')->url($allocation->productVariation->thumbnail_path) : null,
                    ])->values();

                    return $product;
                });
            $order->setRelation('products', $orderProducts);
        }

        return response()->json([
            'status' => 'success',
            'data' => $orders,
        ], 200);
    }

    private function getProdutoVhsysImageUrl(int $idVhsys, array &$cache): ?string
    {
        if (array_key_exists($idVhsys, $cache)) {
            return $cache[$idVhsys];
        }

        $produto = ProdutoVhsys::query()
            ->where('id_vhsys', $idVhsys)
            ->first(['dados_json']);

        $cache[$idVhsys] = is_array($produto?->dados_json)
            ? $this->extractProductImageUrl($produto->dados_json)
            : null;

        return $cache[$idVhsys];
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

    public function updateOrderNotes(Request $request, $orderId)
    {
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

        if (! $order) {
            return response()->json(['message' => 'Pedido não encontrado'], 404);
        }

        $order->update($normalizedPayload);

        return response()->json([
            'status' => 'success',
            'message' => 'Pedido atualizado com sucesso',
            'data' => $order,
        ]);
    }

    public function updatePriority(Request $request, $orderId)
    {
        if (! Schema::hasColumn('orders', 'production_priority')) {
            return response()->json([
                'message' => 'Campo de prioridade ainda nao existe. Execute as migrations do backend.',
            ], 409);
        }

        $payload = $request->validate([
            'production_priority' => ['nullable', 'integer', 'in:1,2,3'],
        ]);

        $order = Orders::where('id', $orderId)
            ->orWhere('order_id', (string) $orderId)
            ->first();

        if (! $order) {
            return response()->json(['message' => 'Pedido nao encontrado'], 404);
        }

        $order->update([
            'production_priority' => $payload['production_priority'] ?? null,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'Prioridade do pedido atualizada com sucesso',
            'data' => $order->fresh(),
        ]);
    }

    public function updateInvoiceIssued(Request $request, $orderId)
    {
        if (! Schema::hasColumn('orders', 'invoice_issued')) {
            return response()->json([
                'message' => 'Campo de nota emitida ainda nao existe. Execute as migrations do backend.',
            ], 409);
        }

        $payload = $request->validate([
            'invoice_issued' => ['required', 'boolean'],
        ]);

        $order = Orders::where('id', $orderId)
            ->orWhere('order_id', (string) $orderId)
            ->first();

        if (! $order) {
            return response()->json(['message' => 'Pedido nao encontrado'], 404);
        }

        $hasProductsNotDone = Products::query()
            ->where('order_id', $order->order_id)
            ->where('product_status', '!=', 'done')
            ->exists();

        if ($order->order_status !== 'done' || $hasProductsNotDone) {
            return response()->json([
                'message' => 'A nota so pode ser marcada para pedidos totalmente prontos.',
            ], 422);
        }

        $invoiceIssued = (bool) $payload['invoice_issued'];
        $updatePayload = [
            'invoice_issued' => $invoiceIssued,
        ];

        if (Schema::hasColumn('orders', 'invoice_issued_at')) {
            $updatePayload['invoice_issued_at'] = $invoiceIssued ? now() : null;
        }

        $order->update($updatePayload);

        return response()->json([
            'status' => 'success',
            'message' => 'Status da nota atualizado com sucesso',
            'data' => $order->fresh(),
        ]);
    }

    public function updateAdminPause(Request $request, $orderId)
    {
        if (! Schema::hasColumn('orders', 'admin_paused') || ! Schema::hasColumn('products', 'admin_paused')) {
            return response()->json([
                'message' => 'Campos de pausa administrativa ainda nao existem. Execute as migrations do backend.',
            ], 409);
        }

        $payload = $request->validate([
            'paused' => ['required', 'boolean'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $order = Orders::where('id', $orderId)
            ->orWhere('order_id', (string) $orderId)
            ->first();

        if (! $order) {
            return response()->json(['message' => 'Pedido nao encontrado'], 404);
        }

        $paused = (bool) $payload['paused'];
        $reason = trim((string) ($payload['reason'] ?? ''));

        if ($paused && $reason === '') {
            return response()->json(['message' => 'Informe o motivo da pausa.'], 422);
        }

        $orderPayload = [
            'admin_paused' => $paused,
            'admin_pause_reason' => $paused ? $reason : null,
            'admin_paused_at' => $paused ? now() : null,
        ];

        DB::transaction(function () use ($order, $orderPayload, $paused, $reason) {
            $order->update($orderPayload);

            Products::query()
                ->where('order_id', $order->order_id)
                ->where('product_status', '!=', 'done')
                ->update([
                    'admin_paused' => $paused,
                    'admin_pause_reason' => $paused ? $reason : null,
                    'admin_paused_at' => $paused ? now() : null,
                    'updated_at' => now(),
                ]);
        });

        return response()->json([
            'status' => 'success',
            'message' => $paused ? 'Pedido pausado com sucesso' : 'Pedido retomado com sucesso',
            'data' => $order->fresh('products'),
        ]);
    }

    public function cancel(Request $request, $orderId, OrderCancellationService $cancellationService)
    {
        if (! Schema::hasColumn('orders', 'cancelled_at')) {
            return response()->json([
                'message' => 'Campos de cancelamento ainda nao existem. Execute as migrations do backend.',
            ], 409);
        }

        $payload = $request->validate([
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        $order = $this->findOrder($orderId);

        if (! $order) {
            return response()->json(['message' => 'Pedido nao encontrado.'], 404);
        }

        if ($order->isCancelled()) {
            return response()->json([
                'status' => 'success',
                'message' => 'Pedido ja estava cancelado.',
                'order' => $order->fresh('products'),
            ]);
        }

        $cancelledOrder = $cancellationService->cancel(
            $order,
            $request->user(),
            trim((string) ($payload['reason'] ?? '')) ?: null
        );

        return response()->json([
            'status' => 'success',
            'message' => 'Pedido cancelado com sucesso.',
            'order' => $cancelledOrder,
        ]);
    }

    public function updateProductAdminPause(Request $request, $productId)
    {
        if (! Schema::hasColumn('products', 'admin_paused')) {
            return response()->json([
                'message' => 'Campos de pausa administrativa ainda nao existem. Execute as migrations do backend.',
            ], 409);
        }

        $payload = $request->validate([
            'paused' => ['required', 'boolean'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $product = Products::find($productId);

        if (! $product) {
            return response()->json(['message' => 'Produto nao encontrado'], 404);
        }

        if ($product->product_status === 'done') {
            return response()->json(['message' => 'Produto pronto nao pode ser pausado.'], 422);
        }

        $paused = (bool) $payload['paused'];
        $reason = trim((string) ($payload['reason'] ?? ''));

        if ($paused && $reason === '') {
            return response()->json(['message' => 'Informe o motivo da pausa.'], 422);
        }

        $product->update([
            'admin_paused' => $paused,
            'admin_pause_reason' => $paused ? $reason : null,
            'admin_paused_at' => $paused ? now() : null,
        ]);

        return response()->json([
            'status' => 'success',
            'message' => $paused ? 'Produto pausado com sucesso' : 'Produto retomado com sucesso',
            'data' => $product->fresh(),
        ]);
    }

    public function productionStockAssessment(
        Request $request,
        $orderId,
        ProductionStockService $productionStockService
    ) {
        $order = Orders::where('order_id', $orderId)->first();

        if (! $order) {
            return response()->json(['message' => 'Pedido não encontrado'], 404);
        }

        return response()->json([
            'status' => 'success',
            'data' => $productionStockService->assessOrder($order),
        ]);
    }

    public function startProduction(Request $request, $orderId, ProductionStockService $productionStockService)
    {
        $payload = $request->validate([
            'variation_allocations' => ['nullable', 'array'],
            'variation_allocations.*.product_id' => ['required', 'integer', 'distinct'],
            'variation_allocations.*.allocations' => ['required', 'array', 'min:1'],
            'variation_allocations.*.allocations.*.product_variation_id' => ['required', 'integer', 'distinct', 'exists:product_variations,id'],
            'variation_allocations.*.allocations.*.quantity' => ['required', 'integer', 'min:1'],
            'finished_stock_products' => ['nullable', 'array'],
            'finished_stock_products.*.product_id' => ['required', 'integer', 'distinct'],
            'finished_stock_products.*.product_variation_id' => ['required', 'integer', 'distinct'],
        ]);
        $order = Orders::where('order_id', $orderId)->first();

        if (! $order) {
            return response()->json(['message' => 'Pedido não encontrado'], 404);
        }

        if ($order->isCancelled()) {
            return app(OrderCancellationService::class)->productionBlockedResponse();
        }

        if (! in_array($order->order_status, ['pending', 'in_progress'], true)) {
            return response()->json(['message' => 'Producao so pode ser iniciada para pedidos pendentes ou em producao'], 400);
        }

        $hasPendingProducts = Products::query()
            ->where('order_id', $order->order_id)
            ->where('product_status', 'pending')
            ->exists();

        if (! $hasPendingProducts) {
            return response()->json(['message' => 'Nao ha itens pendentes para iniciar neste pedido'], 400);
        }

        $hasProductionItemQueues = Schema::hasTable('production_item_queues');
        $stockControl = DB::transaction(function () use ($order, $request, $payload, $productionStockService, $hasProductionItemQueues) {
            if (! empty($payload['variation_allocations'])) {
                $productionStockService->assignOrderVariations($order, $payload['variation_allocations']);
            }
            $stockControl = $productionStockService->reserveOrder($order, $request->user());
            $pendingProducts = Products::query()
                ->where('order_id', $order->order_id)
                ->where('product_status', 'pending')
                ->get();

            if ($hasProductionItemQueues) {
                $productIdsWithQueues = ProductionItemQueue::query()
                    ->whereIn('product_id', $pendingProducts->pluck('id')->all())
                    ->pluck('product_id')
                    ->map(fn ($id) => (int) $id)
                    ->flip();
                $fallbackQueueIds = $pendingProducts
                    ->filter(fn ($product) => $product->stage_queue_id && ! $productIdsWithQueues->has((int) $product->id))
                    ->pluck('stage_queue_id')
                    ->map(fn ($id) => (int) $id)
                    ->unique()
                    ->values();
                $fallbackFirstStages = StageQueueStage::query()
                    ->where('active', true)
                    ->whereIn('stage_queue_id', $fallbackQueueIds->all())
                    ->orderBy('stage_order')
                    ->get()
                    ->groupBy('stage_queue_id')
                    ->map->first();
                $now = now();
                $newQueueRows = $pendingProducts
                    ->filter(fn ($product) => $product->stage_queue_id && ! $productIdsWithQueues->has((int) $product->id))
                    ->map(function ($product) use ($fallbackFirstStages, $now) {
                        $firstStage = $fallbackFirstStages->get((int) $product->stage_queue_id);

                        return [
                            'product_id' => (int) $product->id,
                            'stage_queue_id' => (int) $product->stage_queue_id,
                            'current_stage_id' => $product->current_stage_id ?: $firstStage?->stage_id,
                            'position' => 1,
                            'status' => 'pending',
                            'created_at' => $now,
                            'updated_at' => $now,
                        ];
                    })
                    ->values()
                    ->all();

                if ($newQueueRows !== []) {
                    ProductionItemQueue::query()->insertOrIgnore($newQueueRows);
                }
            }

            $queueIds = $hasProductionItemQueues
                ? ProductionItemQueue::query()
                    ->whereIn('product_id', $pendingProducts->pluck('id')->all())
                    ->where('status', 'pending')
                    ->pluck('stage_queue_id')
                    ->filter()
                    ->map(fn ($id) => (int) $id)
                    ->unique()
                    ->values()
                : $pendingProducts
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

            $pendingQueueRowsByProductId = collect();
            if ($hasProductionItemQueues) {
                $pendingQueueRowsByProductId = ProductionItemQueue::query()
                    ->whereIn('product_id', $pendingProducts->pluck('id')->all())
                    ->where('status', 'pending')
                    ->orderBy('position')
                    ->get()
                    ->groupBy('product_id');

                foreach ($firstStageByQueue as $queueId => $firstStage) {
                    ProductionItemQueue::query()
                        ->whereIn('product_id', $pendingProducts->pluck('id')->all())
                        ->where('status', 'pending')
                        ->where('stage_queue_id', $queueId)
                        ->update([
                            'current_stage_id' => (int) $firstStage->stage_id,
                            'updated_at' => now(),
                        ]);
                }
            }

            foreach ($pendingProducts as $product) {
                if ($hasProductionItemQueues) {
                    $queueRows = $pendingQueueRowsByProductId->get((int) $product->id, collect());

                    $firstQueueRow = $queueRows->first();
                    if ($firstQueueRow) {
                        $firstQueueStage = $firstStageByQueue->get((int) $firstQueueRow->stage_queue_id);
                        if ($firstQueueStage) {
                            $product->update([
                                'stage_queue_id' => (int) $firstQueueRow->stage_queue_id,
                                'current_stage_id' => (int) $firstQueueStage->stage_id,
                            ]);
                        }
                    }

                    continue;
                }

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

            return $stockControl;
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Produção iniciada para o pedido '.$order->order_id,
            'data' => $order,
            'stock_control' => $stockControl,
        ]);
    }
}
