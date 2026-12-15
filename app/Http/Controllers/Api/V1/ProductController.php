<?php

namespace App\Http\Controllers\Api\V1;


use App\Http\Controllers\Controller;
use App\Http\Requests\ProductStageQueueUpdateRequest;
use Illuminate\Http\Request;
use App\Models\Orders;
use App\Models\Products;
use App\Models\QueueParallelStage;
use App\Models\StageQueueStage;
use App\Models\OperatorGeneralPause;
use App\Models\ProductStageReturn;
use App\Models\Stage;
use Illuminate\Http\JsonResponse;
use App\Models\Stage_log;
use App\Models\StageLogPause;
use App\Models\Logs;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Carbon\CarbonInterface;


class ProductController extends Controller
{



    function updateProductNotes(Request $request, $productId)
    {

        $request->validate([
            'product_notes' => 'nullable|string',
        ]);

        $product = Products::find($productId);

        if (!$product) {
            return response()->json(['message' => 'Product not found'], 404);
        }

        $product->update($request->only(['product_notes']));
        return response()->json([
            'status' => 'success',
            'message' => 'produto atualizado com sucesso',
            'data' => $product
        ]);
    }


    function updateProductStageQueue(ProductStageQueueUpdateRequest $request, $productId)
    {

        $product = Products::find($productId);

        if (!$product) {
            return response()->json(['message' => 'Produto não encontrado'], 404);
        }

        if ($product->product_status !== 'pending') {
            return response()->json(['message' => 'Apenas produtos com status "Pendente" podem ter a fila de produção atualizada'], 400);
        }

        $stageQueueId = $request->input('stage_queue_id');
        $firstStage = null;

        if (! is_null($stageQueueId)) {
            $firstStage = StageQueueStage::where('stage_queue_id', $stageQueueId)
                ->orderBy('stage_order')
                ->first();
        }

        $product->update([
            'current_stage_id' => $firstStage?->stage_id, // null se não retornar nada
            'stage_queue_id' => $stageQueueId
        ]);

        $product->load('currentStage:id,stage_name');

        return response()->json([
            'status' => 'success',
            'message' => 'Fila de produção do produto atualizado com sucesso',
            'data' => [
                ...$product->toArray(),
                'current_stage_name' => $product->currentStage?->stage_name,
            ]
        ]);
    }

    public function start(Request $request): JsonResponse
    {
        [$payload, $payloadError] = $this->parseActionPayload($request);
        if ($payloadError) {
            return $payloadError;
        }

        [$product, $operatorStageId, $errorResponse] = $this->resolveOperatorProduct($request, $payload, 'start');
        if ($errorResponse) {
            return $errorResponse;
        }

        [$executionContext, $executionContextError] = $this->resolveExecutionContext($product, $operatorStageId);
        if ($executionContextError) {
            return $executionContextError;
        }

        if ($product->product_status === 'done') {
            return response()->json([
                'message' => 'Produto já finalizado.',
            ], 409);
        }

        if ($this->isProductAdminPaused($product)) {
            return response()->json([
                'message' => 'Produto pausado pelo administrador: ' . ($product->admin_pause_reason ?: 'sem motivo informado'),
            ], 409);
        }

        $alreadyOpenLog = Stage_log::query()
            ->where('product_id', $product->id)
            ->where('stage_id', $operatorStageId)
            ->whereNull('stopped_at')
            ->exists();

        if ($alreadyOpenLog) {
            return response()->json([
                'message' => 'Esta etapa já foi iniciada para o produto.',
            ], 409);
        }

        $alreadyCompletedLog = Stage_log::query()
            ->where('product_id', $product->id)
            ->where('stage_id', $operatorStageId)
            ->whereNotNull('stopped_at')
            ->exists();

        if ($alreadyCompletedLog) {
            return response()->json([
                'message' => 'Esta etapa já foi finalizada para o produto.',
            ], 409);
        }

        try {
            DB::beginTransaction();

            $product->update(['product_status' => 'in_progress']);
            $product->load('currentStage:id,stage_key,stage_name');

            Stage_log::create([
                'product_id' => $product->id,
                'stage_id' => $operatorStageId,
                'user_id' => $request->user()?->id,
            ]);

            DB::commit();

            return response()->json([
                'status' => 'success',
                'message' => 'Produto iniciado com sucesso.',
                'data' => $this->buildProductionProductPayload($product),
            ]);
        } catch (\Throwable $e) {
            DB::rollBack();

            return response()->json([
                'status'  => 'error',
                'message' => 'Erro ao iniciar o produto.',
                // opcional: em produção, evite expor $e->getMessage()
                'error'   => $e->getMessage(),
            ], 500);
        }
    }

    public function stop(Request $request): JsonResponse
    {
        [$payload, $payloadError] = $this->parseActionPayload($request);
        if ($payloadError) {
            return $payloadError;
        }

        [$product, $operatorStageId, $errorResponse] = $this->resolveOperatorProduct($request, $payload, 'stop');
        if ($errorResponse) {
            return $errorResponse;
        }


        if ($this->isProductAdminPaused($product)) {
            return response()->json([
                'message' => 'Produto pausado pelo administrador: ' . ($product->admin_pause_reason ?: 'sem motivo informado'),
            ], 409);
        }

        $openStageLog = Stage_log::query()
            ->where('product_id', $product->id)
            ->where('stage_id', $operatorStageId)
            ->whereNull('stopped_at')
            ->latest('id')
            ->first();

        if (! $openStageLog) {
            return response()->json([
                'message' => 'Esta etapa não foi iniciada para o produto.',
            ], 409);
        }

        try {
            DB::beginTransaction();

            StageLogPause::query()
                ->where('stage_log_id', $openStageLog->id)
                ->whereNull('resumed_at')
                ->update([
                    'resumed_at' => now(),
                    'updated_at' => now(),
                ]);

            $openStageLog->update([
                'stopped_at' => now(),
            ]);

            $timingPayload = $this->buildStageLogTimingPayload($openStageLog->fresh());

            $progress = $this->advancePipelineByQueueAndParallelRules($product);
            $this->markOrderAsDoneWhenAllProductsAreDone((string) $product->order_id);

            $product->load('currentStage:id,stage_key,stage_name');

            $this->recordProductionEventLog(
                $request,
                sprintf(
                    'Etapa finalizada. Produto ID %d, etapa ID %d, tempo produtivo %d segundos, pausas %d segundos.',
                    (int) $product->id,
                    (int) $operatorStageId,
                    (int) $timingPayload['productive_seconds'],
                    (int) $timingPayload['paused_seconds']
                )
            );

            DB::commit();

            $message = $progress['done']
                ? 'Produto finalizado em todas as etapas.'
                : ($progress['advanced']
                    ? 'Produto finalizado na etapa atual e encaminhado para a próxima etapa.'
                    : 'Etapa finalizada. Aguardando etapas necessárias da fila/paralelas para liberar o próximo avanço.');

            return response()->json([
                'status' => 'success',
                'message' => $message,
                'data' => [
                    ...$this->buildProductionProductPayload($product),
                    'timing' => $timingPayload,
                ],
            ]);
        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json([
                'status'  => 'error',
                'message' => 'Erro ao finalizar o produto.',

                'error'   => $e->getMessage(),
            ], 500);
        }
    }

    public function pause(Request $request): JsonResponse
    {
        [$payload, $payloadError] = $this->parseActionPayload($request);
        if ($payloadError) {
            return $payloadError;
        }

        $validatedReason = $request->validate([
            'reason' => ['required', 'string', 'max:255'],
        ]);

        $reason = trim((string) $validatedReason['reason']);
        if ($reason === '') {
            return response()->json([
                'message' => 'Informe o motivo da pausa.',
            ], 422);
        }

        [$product, $operatorStageId, $errorResponse] = $this->resolveOperatorProduct($request, $payload, 'pause');
        if ($errorResponse) {
            return $errorResponse;
        }

        if ($this->isProductAdminPaused($product)) {
            return response()->json([
                'message' => 'Produto pausado pelo administrador: ' . ($product->admin_pause_reason ?: 'sem motivo informado'),
            ], 409);
        }

        $openStageLog = Stage_log::query()
            ->where('product_id', $product->id)
            ->where('stage_id', $operatorStageId)
            ->whereNull('stopped_at')
            ->latest('id')
            ->first();

        if (! $openStageLog) {
            return response()->json([
                'message' => 'Esta etapa não está em execução para o produto.',
            ], 409);
        }

        $openPause = StageLogPause::query()
            ->where('stage_log_id', $openStageLog->id)
            ->whereNull('resumed_at')
            ->latest('id')
            ->first();

        if ($openPause) {
            return response()->json([
                'message' => 'Já existe uma pausa em aberto para esta etapa.',
            ], 409);
        }

        try {
            DB::beginTransaction();

            $pauseLog = StageLogPause::create([
                'stage_log_id' => $openStageLog->id,
                'user_id' => $request->user()?->id,
                'reason' => $reason,
                'paused_at' => now(),
            ]);

            $this->recordProductionEventLog(
                $request,
                sprintf(
                    'Pausa registrada. Produto ID %d, etapa ID %d, motivo: %s',
                    (int) $product->id,
                    (int) $operatorStageId,
                    $reason
                )
            );

            DB::commit();

            return response()->json([
                'status' => 'success',
                'message' => 'Produção pausada com sucesso.',
                'data' => [
                    ...$this->buildProductionProductPayload($product),
                    'timing' => $this->buildStageLogTimingPayload($openStageLog->fresh(), $pauseLog->fresh()),
                ],
            ]);
        } catch (\Throwable $e) {
            DB::rollBack();

            return response()->json([
                'status' => 'error',
                'message' => 'Erro ao pausar produção do produto.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function resume(Request $request): JsonResponse
    {
        [$payload, $payloadError] = $this->parseActionPayload($request);
        if ($payloadError) {
            return $payloadError;
        }

        [$product, $operatorStageId, $errorResponse] = $this->resolveOperatorProduct($request, $payload, 'resume');
        if ($errorResponse) {
            return $errorResponse;
        }

        $openStageLog = Stage_log::query()
            ->where('product_id', $product->id)
            ->where('stage_id', $operatorStageId)
            ->whereNull('stopped_at')
            ->latest('id')
            ->first();

        if (! $openStageLog) {
            return response()->json([
                'message' => 'Esta etapa não está em execução para o produto.',
            ], 409);
        }

        $openPause = StageLogPause::query()
            ->where('stage_log_id', $openStageLog->id)
            ->whereNull('resumed_at')
            ->latest('id')
            ->first();

        if (! $openPause) {
            return response()->json([
                'message' => 'Não existe pausa em aberto para esta etapa.',
            ], 409);
        }

        try {
            DB::beginTransaction();

            $openPause->update([
                'resumed_at' => now(),
            ]);

            $this->recordProductionEventLog(
                $request,
                sprintf(
                    'Pausa finalizada. Produto ID %d, etapa ID %d, motivo: %s',
                    (int) $product->id,
                    (int) $operatorStageId,
                    (string) $openPause->reason
                )
            );

            DB::commit();

            return response()->json([
                'status' => 'success',
                'message' => 'Produção retomada com sucesso.',
                'data' => [
                    ...$this->buildProductionProductPayload($product),
                    'timing' => $this->buildStageLogTimingPayload($openStageLog->fresh()),
                ],
            ]);
        } catch (\Throwable $e) {
            DB::rollBack();

            return response()->json([
                'status' => 'error',
                'message' => 'Erro ao retomar produção do produto.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function returnToPreviousStage(Request $request): JsonResponse
    {
        [$payload, $payloadError] = $this->parseActionPayload($request);
        if ($payloadError) {
            return $payloadError;
        }

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:255'],
        ]);

        $reason = trim((string) $validated['reason']);
        if ($reason === '') {
            return response()->json(['message' => 'Informe o motivo do retorno.'], 422);
        }

        [$product, $operatorStageId, $errorResponse] = $this->resolveOperatorProduct($request, $payload, 'return');
        if ($errorResponse) {
            return $errorResponse;
        }

        $currentQueueStage = StageQueueStage::query()
            ->where('stage_queue_id', $product->stage_queue_id)
            ->where('stage_id', $operatorStageId)
            ->where('active', true)
            ->first();

        if (! $currentQueueStage) {
            return response()->json(['message' => 'Etapa atual nao encontrada na fila do produto.'], 409);
        }

        $previousQueueStage = StageQueueStage::query()
            ->where('stage_queue_id', $product->stage_queue_id)
            ->where('active', true)
            ->where('stage_order', '<', (int) $currentQueueStage->stage_order)
            ->orderByDesc('stage_order')
            ->first();

        if (! $previousQueueStage) {
            return response()->json(['message' => 'Este produto ja esta na primeira etapa da fila.'], 409);
        }

        $openStageLog = Stage_log::query()
            ->where('product_id', $product->id)
            ->where('stage_id', $operatorStageId)
            ->whereNull('stopped_at')
            ->latest('id')
            ->first();

        try {
            DB::beginTransaction();

            if ($openStageLog) {
                StageLogPause::query()
                    ->where('stage_log_id', $openStageLog->id)
                    ->whereNull('resumed_at')
                    ->update([
                        'resumed_at' => now(),
                        'updated_at' => now(),
                    ]);

                $openStageLog->update(['stopped_at' => now()]);
            }

            Stage_log::query()
                ->where('product_id', $product->id)
                ->where('stage_id', (int) $previousQueueStage->stage_id)
                ->whereNotNull('stopped_at')
                ->delete();

            $product->update([
                'current_stage_id' => (int) $previousQueueStage->stage_id,
                'product_status' => 'in_progress',
            ]);

            ProductStageReturn::create([
                'product_id' => $product->id,
                'from_stage_id' => $operatorStageId,
                'to_stage_id' => (int) $previousQueueStage->stage_id,
                'user_id' => $request->user()?->id,
                'reason' => $reason,
                'returned_at' => now(),
            ]);

            $fromStage = Stage::query()->find($operatorStageId);
            $toStage = Stage::query()->find((int) $previousQueueStage->stage_id);

            $this->recordProductionEventLog(
                $request,
                sprintf(
                    'Produto retornado para etapa anterior. Produto ID %d, de %s para %s, motivo: %s',
                    (int) $product->id,
                    $fromStage?->stage_name ?? ('Etapa '.$operatorStageId),
                    $toStage?->stage_name ?? ('Etapa '.$previousQueueStage->stage_id),
                    $reason
                )
            );

            DB::commit();

            $product->load('currentStage:id,stage_key,stage_name');

            return response()->json([
                'status' => 'success',
                'message' => 'Produto retornado para a etapa anterior.',
                'data' => $this->buildProductionProductPayload($product),
            ]);
        } catch (\Throwable $e) {
            DB::rollBack();

            return response()->json([
                'status' => 'error',
                'message' => 'Erro ao retornar o produto para a etapa anterior.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function pauseAll(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'pause_type' => ['required', 'string', 'in:meal,shift,other'],
            'reason' => ['required', 'string', 'max:255'],
        ]);

        $reason = trim((string) $validated['reason']);
        if ($reason === '') {
            return response()->json(['message' => 'Informe o motivo da pausa geral.'], 422);
        }

        $user = $request->user();

        $alreadyOpen = OperatorGeneralPause::query()
            ->where('user_id', $user?->id)
            ->whereNull('ended_at')
            ->latest('id')
            ->first();

        if ($alreadyOpen) {
            return response()->json([
                'message' => 'Ja existe uma pausa geral em aberto para este operador.',
                'data' => $this->buildGeneralPausePayload($alreadyOpen),
            ], 409);
        }

        $openLogs = Stage_log::query()
            ->where('user_id', $user?->id)
            ->whereNull('stopped_at')
            ->get();

        if ($openLogs->isEmpty()) {
            return response()->json(['message' => 'Nao ha produtos em andamento para pausar.'], 409);
        }

        try {
            DB::beginTransaction();

            $generalPause = OperatorGeneralPause::create([
                'user_id' => $user?->id,
                'pause_type' => (string) $validated['pause_type'],
                'reason' => $reason,
                'started_at' => now(),
            ]);

            $pausedProducts = 0;
            foreach ($openLogs as $stageLog) {
                $hasOpenPause = StageLogPause::query()
                    ->where('stage_log_id', $stageLog->id)
                    ->whereNull('resumed_at')
                    ->exists();

                if ($hasOpenPause) {
                    continue;
                }

                StageLogPause::create([
                    'stage_log_id' => $stageLog->id,
                    'user_id' => $user?->id,
                    'operator_general_pause_id' => $generalPause->id,
                    'pause_scope' => 'general',
                    'pause_type' => (string) $validated['pause_type'],
                    'reason' => $reason,
                    'paused_at' => now(),
                ]);
                $pausedProducts++;
            }

            if ($pausedProducts === 0) {
                DB::rollBack();
                return response()->json(['message' => 'Todos os produtos em andamento ja estavam pausados.'], 409);
            }

            $this->recordProductionEventLog(
                $request,
                sprintf('Pausa geral iniciada. Tipo: %s, produtos pausados: %d, motivo: %s', $validated['pause_type'], $pausedProducts, $reason)
            );

            DB::commit();

            return response()->json([
                'status' => 'success',
                'message' => 'Pausa geral iniciada.',
                'data' => $this->buildGeneralPausePayload($generalPause->fresh()),
            ]);
        } catch (\Throwable $e) {
            DB::rollBack();

            return response()->json([
                'status' => 'error',
                'message' => 'Erro ao iniciar pausa geral.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function resumeAll(Request $request): JsonResponse
    {
        $user = $request->user();
        $generalPause = OperatorGeneralPause::query()
            ->where('user_id', $user?->id)
            ->whereNull('ended_at')
            ->latest('id')
            ->first();

        if (! $generalPause) {
            return response()->json(['message' => 'Nao existe pausa geral em aberto para este operador.'], 409);
        }

        try {
            DB::beginTransaction();

            $resumed = StageLogPause::query()
                ->where('operator_general_pause_id', $generalPause->id)
                ->whereNull('resumed_at')
                ->update([
                    'resumed_at' => now(),
                    'updated_at' => now(),
                ]);

            $generalPause->update([
                'ended_at' => now(),
            ]);

            $this->recordProductionEventLog(
                $request,
                sprintf('Pausa geral finalizada. Tipo: %s, produtos retomados: %d, motivo: %s', $generalPause->pause_type, (int) $resumed, $generalPause->reason)
            );

            DB::commit();

            return response()->json([
                'status' => 'success',
                'message' => 'Trabalho retomado.',
                'data' => $this->buildGeneralPausePayload($generalPause->fresh()),
            ]);
        } catch (\Throwable $e) {
            DB::rollBack();

            return response()->json([
                'status' => 'error',
                'message' => 'Erro ao retomar pausa geral.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    private function buildProductionProductPayload(Products $product): array
    {
        $selectColumns = [
            'products.id',
            'products.order_id',
            'orders.order_sequence',
            'orders.order_notes',
            'orders.client_name',
            'products.product_description',
            'products.product_barcode',
            'products.current_stage_id',
            'products.stage_queue_id',
            'stages.stage_key',
            'stages.stage_name',
            'stage_queues.queue_name',
            'products.product_status',
            'products.created_at',
            'products.updated_at',
        ];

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

        $item = Products::query()
            ->join('orders', 'orders.order_id', '=', 'products.order_id')
            ->leftJoin('stages', 'stages.id', '=', 'products.current_stage_id')
            ->leftJoin('stage_queues', 'stage_queues.id', '=', 'products.stage_queue_id')
            ->where('products.id', $product->id)
            ->select($selectColumns)
            ->first();

        if (! $item) {
            return [
                ...$product->toArray(),
                'productBarcode' => (string) $product->product_barcode,
                'current_stage_name' => $product->currentStage?->stage_name,
                'adminPaused' => (bool) ($product->admin_paused ?? false),
                'admin_paused' => (bool) ($product->admin_paused ?? false),
                'adminPauseReason' => $product->admin_pause_reason ?? null,
                'admin_pause_reason' => $product->admin_pause_reason ?? null,
                'adminPausedAt' => $product->admin_paused_at?->toISOString(),
                'admin_paused_at' => $product->admin_paused_at?->toISOString(),
                'startedAt' => $product->product_status === 'in_progress' ? $product->updated_at?->toISOString() : null,
                'finishedAt' => $product->product_status === 'done' ? $product->updated_at?->toISOString() : null,
            ];
        }

        $startedAt = null;
        $finishedAt = null;

        if ($item->product_status === 'in_progress') {
            $startedAt = $item->updated_at?->toISOString();
        } elseif ($item->product_status === 'done') {
            $finishedAt = $item->updated_at?->toISOString();
        }

        return [
            'id' => (int) $item->id,
            'orderId' => (int) $item->order_id,
            'orderSequence' => (int) $item->order_sequence,
            'clientName' => (string) $item->client_name,
            'productDescription' => (string) $item->product_description,
            'productQuantity' => $item->product_quantity ?? null,
            'product_quantity' => $item->product_quantity ?? null,
            'productImageUrl' => $item->product_image_url ?? null,
            'product_image_url' => $item->product_image_url ?? null,
            'adminPaused' => (bool) ($item->admin_paused ?? false),
            'admin_paused' => (bool) ($item->admin_paused ?? false),
            'adminPauseReason' => $item->admin_pause_reason ?? null,
            'admin_pause_reason' => $item->admin_pause_reason ?? null,
            'adminPausedAt' => $item->admin_paused_at?->toISOString(),
            'admin_paused_at' => $item->admin_paused_at?->toISOString(),
            'orderNotes' => $item->order_notes,
            'order_notes' => $item->order_notes,
            'vhsysOrderNotes' => $item->vhsys_order_notes ?? null,
            'vhsys_order_notes' => $item->vhsys_order_notes ?? null,
            'product_barcode' => $item->product_barcode,
            'productBarcode' => (string) $item->product_barcode,
            'currentStageId' => (int) $item->current_stage_id,
            'stageQueueId' => (int) $item->stage_queue_id,
            'stageKey' => (string) ($item->stage_key ?? ''),
            'stageName' => (string) ($item->stage_name ?? ''),
            'queueName' => (string) ($item->queue_name ?? ''),
            'status' => (string) $item->product_status,
            'createdAt' => $item->created_at?->toISOString(),
            'updatedAt' => $item->updated_at?->toISOString(),
            'startedAt' => $startedAt,
            'finishedAt' => $finishedAt,
            'current_stage_name' => (string) ($item->stage_name ?? ''),
        ];
    }

    private function resolveOperatorProduct(Request $request, array $payload, string $action): array
    {
        $productQuery = Products::query();

        if (! empty($payload['product_id'])) {
            $productQuery->where('id', $payload['product_id']);
        } else {
            $productQuery->where('product_barcode', $payload['product_barcode']);
        }

        $product = $productQuery->first();

        if (! $product) {
            return [null, null, response()->json(['message' => 'Produto não encontrado.'], 404)];
        }

        $user = $request->user();
        $allowedStageIds = $user->stages()->pluck('stages.id')->map(fn ($id) => (int) $id)->values();

        if ($allowedStageIds->isEmpty()) {
            return [null, null, response()->json([
                'message' => 'Operador não possui etapas vinculadas.',
            ], 403)];
        }

        $requestedStageId = isset($payload['stage_id']) ? (int) $payload['stage_id'] : null;
        if (! empty($requestedStageId)) {
            if (! $allowedStageIds->contains($requestedStageId)) {
                return [null, null, response()->json([
                    'message' => 'Etapa informada não pertence às permissões do operador.',
                ], 403)];
            }

            return [$product, $requestedStageId, null];
        }

        $currentQueueStage = $this->resolveCurrentQueueStage($product);
        if (! $currentQueueStage) {
            return [null, null, response()->json([
                'message' => 'Configuração inconsistente: etapa atual não está ativa na fila do produto.',
            ], 409)];
        }

        $allowedQueueStages = StageQueueStage::query()
            ->where('stage_queue_id', $product->stage_queue_id)
            ->where('active', true)
            ->whereIn('stage_id', $allowedStageIds->all())
            ->orderBy('stage_order')
            ->get();

        if ($allowedQueueStages->isEmpty()) {
            return [null, null, response()->json([
                'message' => 'Operador não possui etapa nesta fila de produção.',
            ], 403)];
        }

        if (in_array($action, ['stop', 'pause', 'resume'], true)) {
            $runningStageLog = Stage_log::query()
                ->where('product_id', $product->id)
                ->whereIn('stage_id', $allowedQueueStages->pluck('stage_id')->all())
                ->whereNull('stopped_at')
                ->latest('id')
                ->first();

            if ($runningStageLog) {
                return [$product, (int) $runningStageLog->stage_id, null];
            }
        }

        $parallelRulesByStage = QueueParallelStage::query()
            ->where('stage_queue_id', $product->stage_queue_id)
            ->where('active', true)
            ->whereIn('stage_id', $allowedQueueStages->pluck('stage_id')->all())
            ->get()
            ->keyBy('stage_id');

        $currentOrder = (int) $currentQueueStage->stage_order;
        $eligibleStageRows = $allowedQueueStages->filter(function ($queueStage) use ($currentOrder, $parallelRulesByStage) {
            $parallelRule = $parallelRulesByStage->get((int) $queueStage->stage_id);
            return $this->isStageExecutableAtCurrentOrder($currentOrder, $queueStage, $parallelRule);
        })->values();

        if ($eligibleStageRows->isEmpty()) {
            return [null, null, response()->json([
                'message' => 'Produto não pertence às etapas permitidas para o operador nesta ordem da fila.',
            ], 403)];
        }


        $notCompletedRows = $eligibleStageRows
            ->reject(fn ($row) => $this->isStageCompletedForProduct((int) $product->id, (int) $row->stage_id))
            ->values();

        if ($notCompletedRows->count() === 1) {
            return [$product, (int) $notCompletedRows->first()->stage_id, null];
        }

        if ($notCompletedRows->isNotEmpty()) {
            $currentRow = $notCompletedRows->firstWhere('stage_id', (int) $product->current_stage_id);
            if ($currentRow) {
                return [$product, (int) $currentRow->stage_id, null];
            }
        }

        return [null, null, response()->json([
            'message' => 'Informe stage_id para identificar em qual etapa o operador está atuando.',
        ], 422)];
    }

    private function resolveExecutionContext(Products $product, int $operatorStageId): array
    {
        $currentQueueStage = $this->resolveCurrentQueueStage($product);
        if (! $currentQueueStage) {
            return [null, response()->json([
                'message' => 'Configuração inconsistente: etapa atual não está ativa na fila do produto.',
                'data' => [
                    'product_id' => (int) $product->id,
                    'stage_queue_id' => (int) $product->stage_queue_id,
                    'current_stage_id' => (int) $product->current_stage_id,
                ],
            ], 409)];
        }

        $operatorQueueStage = StageQueueStage::query()
            ->where('stage_queue_id', $product->stage_queue_id)
            ->where('stage_id', $operatorStageId)
            ->where('active', true)
            ->first();

        if (! $operatorQueueStage) {
            return [null, response()->json([
                'message' => 'Etapa do operador não pertence à fila ativa do produto.',
            ], 409)];
        }

        $parallelRule = $this->resolveParallelRuleForStage(
            (int) $product->stage_queue_id,
            (int) $operatorStageId
        );

        if (! $this->isStageExecutableAtCurrentOrder((int) $currentQueueStage->stage_order, $operatorQueueStage, $parallelRule)) {
            return [null, response()->json([
                'message' => 'Etapa do operador não está liberada nesta ordem da fila.',
            ], 409)];
        }

        return [[
            'current_queue_stage' => $currentQueueStage,
            'operator_queue_stage' => $operatorQueueStage,
            'parallel_rule' => $parallelRule,
        ], null];
    }

    private function isStageExecutableAtCurrentOrder(int $currentOrder, StageQueueStage $operatorQueueStage, ?QueueParallelStage $parallelRule): bool
    {
        if ((int) $operatorQueueStage->stage_order === $currentOrder) {
            return true;
        }

        if (! $parallelRule) {
            return false;
        }

        return $currentOrder >= (int) $parallelRule->parallel_start_order
            && $currentOrder <= (int) $parallelRule->parallel_end_order;
    }

    private function resolveCurrentQueueStage(Products $product): ?StageQueueStage
    {
        return StageQueueStage::query()
            ->where('stage_queue_id', $product->stage_queue_id)
            ->where('stage_id', $product->current_stage_id)
            ->where('active', true)
            ->first();
    }

    private function resolveParallelRuleForStage(int $stageQueueId, int $stageId): ?QueueParallelStage
    {
        return QueueParallelStage::query()
            ->where('stage_queue_id', $stageQueueId)
            ->where('stage_id', $stageId)
            ->where('active', true)
            ->first();
    }

    private function isStageCompletedForProduct(int $productId, int $stageId): bool
    {
        return Stage_log::query()
            ->where('product_id', $productId)
            ->where('stage_id', $stageId)
            ->whereNotNull('stopped_at')
            ->exists();
    }

    private function hasOpenStageLogsForProduct(int $productId): bool
    {
        return Stage_log::query()
            ->where('product_id', $productId)
            ->whereNull('stopped_at')
            ->exists();
    }

    private function buildStageLogTimingPayload(Stage_log $stageLog, ?StageLogPause $currentPause = null): array
    {
        $endedAt = $stageLog->stopped_at ?? now();
        $elapsedSeconds = max(0, $stageLog->started_at?->diffInSeconds($endedAt) ?? 0);
        $pausedSeconds = $this->calculatePausedSecondsForStageLog($stageLog, $endedAt);
        $productiveSeconds = max(0, $elapsedSeconds - $pausedSeconds);

        $currentOpenPause = $currentPause ?: StageLogPause::query()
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
            'is_paused' => ! is_null($currentOpenPause),
            'current_pause_reason' => $currentOpenPause?->reason,
            'current_pause_started_at' => $currentOpenPause?->paused_at?->toISOString(),
        ];
    }

    private function calculatePausedSecondsForStageLog(Stage_log $stageLog, CarbonInterface $until): int
    {
        $pauses = StageLogPause::query()
            ->where('stage_log_id', $stageLog->id)
            ->get(['paused_at', 'resumed_at']);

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

    private function buildGeneralPausePayload(OperatorGeneralPause $generalPause): array
    {
        $startedAt = $generalPause->started_at;
        $endedAt = $generalPause->ended_at;

        return [
            'id' => (int) $generalPause->id,
            'user_id' => (int) $generalPause->user_id,
            'pause_type' => (string) $generalPause->pause_type,
            'reason' => (string) $generalPause->reason,
            'started_at' => $startedAt?->toISOString(),
            'ended_at' => $endedAt?->toISOString(),
            'duration_seconds' => $startedAt ? (int) $startedAt->diffInSeconds($endedAt ?? now()) : 0,
        ];
    }

    private function recordProductionEventLog(Request $request, string $message): void
    {
        $user = $request->user();

        Logs::create([
            'type' => 'update',
            'user' => $user?->name ?? 'Desconhecido',
            'user_id' => $user?->id,
            'message' => $message,
        ]);
    }

    private function isProductAdminPaused(Products $product): bool
    {
        return Schema::hasColumn('products', 'admin_paused') && (bool) $product->admin_paused;
    }

    private function advancePipelineByQueueAndParallelRules(Products $product): array
    {
        $advanced = false;
        $maxIterations = 100;
        $parallelStageIdsInQueue = QueueParallelStage::query()
            ->where('stage_queue_id', $product->stage_queue_id)
            ->where('active', true)
            ->pluck('stage_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        while ($maxIterations-- > 0) {
            $currentQueueStage = $this->resolveCurrentQueueStage($product);
            if (! $currentQueueStage) {
                break;
            }

            $currentOrder = (int) $currentQueueStage->stage_order;
            $currentStageId = (int) $currentQueueStage->stage_id;

            $baseStageDone = $this->isStageCompletedForProduct((int) $product->id, $currentStageId);
            if (! $baseStageDone) {
                break;
            }

            $parallelStagesThatCloseHere = QueueParallelStage::query()
                ->where('stage_queue_id', $product->stage_queue_id)
                ->where('active', true)
                ->where('parallel_end_order', $currentOrder)
                ->pluck('stage_id')
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values();

            $allClosingParallelDone = $parallelStagesThatCloseHere
                ->every(fn (int $stageId) => $this->isStageCompletedForProduct((int) $product->id, $stageId));

            if (! $allClosingParallelDone) {
                break;
            }

            $nextQueueStage = StageQueueStage::query()
                ->where('stage_queue_id', $product->stage_queue_id)
                ->where('active', true)
                ->where('stage_order', '>', $currentOrder)
                ->when(
                    $parallelStageIdsInQueue->isNotEmpty(),
                    fn ($query) => $query->whereNotIn('stage_id', $parallelStageIdsInQueue->all())
                )
                ->orderBy('stage_order')
                ->first();

            if (! $nextQueueStage) {
                $product->update(['product_status' => 'done']);

                return [
                    'done' => true,
                    'advanced' => $advanced,
                ];
            }

            $product->update([
                'current_stage_id' => (int) $nextQueueStage->stage_id,
            ]);

            $advanced = true;
        }

        $product->update([
            'product_status' => $this->hasOpenStageLogsForProduct((int) $product->id) ? 'in_progress' : 'pending',
        ]);

        return [
            'done' => false,
            'advanced' => $advanced,
        ];
    }

    private function parseActionPayload(Request $request): array
    {
        $payload = $request->validate([
            'product_id' => ['nullable', 'integer'],
            'product_barcode' => ['nullable', 'integer'],
            'stage_id' => ['nullable', 'integer'],
        ]);

        $rawBarcode = isset($payload['product_barcode'])
            ? trim((string) $payload['product_barcode'])
            : null;

        if ($rawBarcode !== null && $rawBarcode !== '') {
            // Scanners podem enviar prefixos/sufixos; mantemos apenas os dígitos.
            $normalizedBarcode = preg_replace('/\D+/', '', $rawBarcode);

            if ($normalizedBarcode === '') {
                return [null, response()->json([
                    'message' => 'product_barcode inválido. Informe somente dígitos.',
                ], 422)];
            }

            $payload['product_barcode'] = $normalizedBarcode;
        } else {
            $payload['product_barcode'] = null;
        }

        if (empty($payload['product_id']) && empty($payload['product_barcode'])) {
            return [null, response()->json([
                'message' => 'Informe product_id ou product_barcode.',
            ], 422)];
        }

        return [$payload, null];
    }

    private function markOrderAsDoneWhenAllProductsAreDone(string $orderId): void
    {
        $order = Orders::query()
            ->where('order_id', $orderId)
            ->first();

        if (! $order) {
            return;
        }

        $hasPendingProducts = Products::query()
            ->where('order_id', $orderId)
            ->where('product_status', '!=', 'done')
            ->exists();

        if (! $hasPendingProducts && $order->order_status !== 'done') {
            $order->update(['order_status' => 'done']);
        }
    }
}
