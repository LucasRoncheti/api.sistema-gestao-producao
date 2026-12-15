<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\ProductStageQueueUpdateRequest;
use App\Models\OperatorGeneralPause;
use App\Models\Orders;
use App\Models\ProductionItemQueue;
use App\Models\Products;
use App\Models\ProductStageReturn;
use App\Models\ProdutoVhsys;
use App\Models\QueueParallelStage;
use App\Models\Stage;
use App\Models\Stage_log;
use App\Models\StageChecklistSubmission;
use App\Models\StageLogPause;
use App\Models\StageQueueStage;
use App\Services\Audit\OperatorActivityLogger;
use App\Services\Orders\OrderCancellationService;
use App\Services\Stock\ProductionStockService;
use Carbon\CarbonInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ProductController extends Controller
{
    public function updateProductNotes(Request $request, $productId)
    {

        $request->validate([
            'product_notes' => 'nullable|string',
        ]);

        $product = Products::find($productId);

        if (! $product) {
            return response()->json(['message' => 'Product not found'], 404);
        }

        $product->update($request->only(['product_notes']));

        return response()->json([
            'status' => 'success',
            'message' => 'produto atualizado com sucesso',
            'data' => $product,
        ]);
    }

    public function updateProductStageQueue(ProductStageQueueUpdateRequest $request, $productId)
    {

        $product = Products::find($productId);

        if (! $product) {
            return response()->json(['message' => 'Produto não encontrado'], 404);
        }

        if (app(OrderCancellationService::class)->isCancelled($product)) {
            return app(OrderCancellationService::class)->productionBlockedResponse();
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
            'stage_queue_id' => $stageQueueId,
        ]);

        if ($stageQueueId && Schema::hasTable('production_item_queues')) {
            DB::transaction(function () use ($product, $stageQueueId, $firstStage) {
                ProductionItemQueue::query()
                    ->where('product_id', $product->id)
                    ->delete();

                ProductionItemQueue::create([
                    'product_id' => $product->id,
                    'stage_queue_id' => $stageQueueId,
                    'current_stage_id' => $firstStage?->stage_id,
                    'position' => 1,
                    'status' => $product->product_status === 'done' ? 'done' : 'pending',
                    'finished_at' => $product->product_status === 'done' ? now() : null,
                ]);
            });
        }

        $product->load('currentStage:id,stage_name');

        return response()->json([
            'status' => 'success',
            'message' => 'Fila de produção do produto atualizado com sucesso',
            'data' => [
                ...$product->toArray(),
                'current_stage_name' => $product->currentStage?->stage_name,
                'queue_sequence' => $this->buildProductQueueSequencePayload($product->fresh()),
            ],
        ]);
    }

    public function queueSequence(Request $request, $productId): JsonResponse
    {
        $product = Products::query()->find($productId);

        if (! $product) {
            return response()->json(['message' => 'Produto nao encontrado'], 404);
        }

        $this->ensureProductQueueRows($product);

        return response()->json([
            'status' => 'success',
            'data' => $this->buildProductQueueSequencePayload($product->fresh()),
        ]);
    }

    public function updateQueueSequence(Request $request, $productId): JsonResponse
    {
        $product = Products::query()->find($productId);

        if (! $product) {
            return response()->json(['message' => 'Produto nao encontrado'], 404);
        }

        if (app(OrderCancellationService::class)->isCancelled($product)) {
            return app(OrderCancellationService::class)->productionBlockedResponse();
        }

        if ($product->product_status !== 'pending') {
            return response()->json([
                'message' => 'As filas paralelas so podem ser alteradas enquanto o produto estiver pendente.',
            ], 422);
        }

        $payload = $request->validate([
            'queues' => ['required', 'array', 'min:1'],
            'queues.*.stage_queue_id' => [
                'required',
                'integer',
                Rule::exists('stage_queues', 'id')->where('active', true),
            ],
        ]);

        $queueIds = collect($payload['queues'])
            ->pluck('stage_queue_id')
            ->map(fn ($id) => (int) $id)
            ->values();

        if ($queueIds->duplicates()->isNotEmpty()) {
            return response()->json(['message' => 'Nao repita a mesma fila no produto.'], 422);
        }

        $firstStagesByQueue = StageQueueStage::query()
            ->whereIn('stage_queue_id', $queueIds->all())
            ->where('active', true)
            ->orderBy('stage_order')
            ->get()
            ->groupBy('stage_queue_id')
            ->map(fn ($rows) => $rows->first());

        $missingQueueIds = $queueIds
            ->reject(fn ($id) => $firstStagesByQueue->has($id))
            ->values()
            ->all();

        if (! empty($missingQueueIds)) {
            return response()->json([
                'message' => 'Todas as filas selecionadas precisam ter ao menos uma etapa ativa.',
                'missing_stage_queue_ids' => $missingQueueIds,
            ], 422);
        }

        DB::transaction(function () use ($product, $queueIds, $firstStagesByQueue) {
            ProductionItemQueue::query()
                ->where('product_id', $product->id)
                ->delete();

            $position = 1;
            foreach ($queueIds as $queueId) {
                $firstStage = $firstStagesByQueue->get($queueId);
                ProductionItemQueue::create([
                    'product_id' => $product->id,
                    'stage_queue_id' => $queueId,
                    'current_stage_id' => (int) $firstStage->stage_id,
                    'position' => $position++,
                    'status' => 'pending',
                ]);
            }

            $firstQueueId = (int) $queueIds->first();
            $firstStage = $firstStagesByQueue->get($firstQueueId);
            $product->update([
                'stage_queue_id' => $firstQueueId,
                'current_stage_id' => (int) $firstStage->stage_id,
            ]);
        });

        return response()->json([
            'status' => 'success',
            'message' => 'Filas paralelas do produto atualizadas com sucesso.',
            'data' => $this->buildProductQueueSequencePayload($product->fresh()),
        ]);
    }

    public function start(Request $request): JsonResponse
    {
        [$payload, $payloadError] = $this->parseActionPayload($request);
        if ($payloadError) {
            return $payloadError;
        }

        [$product, $operatorStageId, $productionItemQueue, $errorResponse] = $this->resolveOperatorProduct($request, $payload, 'start');
        if ($errorResponse) {
            return $errorResponse;
        }

        if (app(OrderCancellationService::class)->isCancelled($product)) {
            return app(OrderCancellationService::class)->productionBlockedResponse();
        }

        [$executionContext, $executionContextError] = $this->resolveExecutionContext($product, $operatorStageId, $productionItemQueue);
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
                'message' => 'Produto pausado pelo administrador: '.($product->admin_pause_reason ?: 'sem motivo informado'),
            ], 409);
        }

        $alreadyOpenLog = Stage_log::query()
            ->where('product_id', $product->id)
            ->when($productionItemQueue, fn ($query) => $query->where('production_item_queue_id', $productionItemQueue->id))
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
            ->when($productionItemQueue, fn ($query) => $query->where('production_item_queue_id', $productionItemQueue->id))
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
                'production_item_queue_id' => $productionItemQueue?->id,
                'stage_id' => $operatorStageId,
                'user_id' => $request->user()?->id,
                'started_at' => now(),
            ]);

            if ($productionItemQueue && $productionItemQueue->status === 'pending') {
                $productionItemQueue->update([
                    'status' => 'in_progress',
                    'started_at' => $productionItemQueue->started_at ?? now(),
                ]);
            }

            $this->recordProductionEventLog(
                $request,
                'task_started',
                sprintf('Etapa iniciada. Produto ID %d, etapa ID %d.', (int) $product->id, (int) $operatorStageId),
                $product,
                (int) $operatorStageId,
            );

            DB::commit();

            return response()->json([
                'status' => 'success',
                'message' => 'Produto iniciado com sucesso.',
                'data' => $this->buildProductionProductPayload($product),
            ]);
        } catch (\Throwable $e) {
            DB::rollBack();
            $this->logProductionException($request, $e, 'start', $product);

            return response()->json([
                'status' => 'error',
                'message' => 'Não foi possível iniciar a tarefa. Tente novamente.',
            ], 500);
        }
    }

    public function stop(Request $request, ProductionStockService $productionStockService): JsonResponse
    {
        [$payload, $payloadError] = $this->parseActionPayload($request);
        if ($payloadError) {
            return $payloadError;
        }

        [$product, $operatorStageId, $productionItemQueue, $errorResponse] = $this->resolveOperatorProduct($request, $payload, 'stop');
        if ($errorResponse) {
            return $errorResponse;
        }

        if (app(OrderCancellationService::class)->isCancelled($product)) {
            return app(OrderCancellationService::class)->productionBlockedResponse();
        }

        if ($this->isProductAdminPaused($product)) {
            return response()->json([
                'message' => 'Produto pausado pelo administrador: '.($product->admin_pause_reason ?: 'sem motivo informado'),
            ], 409);
        }

        $openStageLog = Stage_log::query()
            ->where('product_id', $product->id)
            ->when($productionItemQueue, fn ($query) => $query->where('production_item_queue_id', $productionItemQueue->id))
            ->where('stage_id', $operatorStageId)
            ->whereNull('stopped_at')
            ->latest('id')
            ->first();

        if (! $openStageLog) {
            return response()->json([
                'message' => 'Esta etapa não foi iniciada para o produto.',
            ], 409);
        }

        $checklistItems = Stage::query()
            ->findOrFail($operatorStageId)
            ->checklistItems()
            ->get(['stage_checklist_items.id', 'description']);

        $checklistData = null;
        if ($checklistItems->isNotEmpty()) {
            $checklistData = $request->validate([
                'completion_checklist' => ['required', 'array', 'size:'.$checklistItems->count()],
                'completion_checklist.*.item_id' => ['required', 'integer', 'distinct'],
                'completion_checklist.*.answer' => ['required', 'boolean'],
                'checklist_observations' => ['nullable', 'string', 'max:2000'],
            ]);

            $expectedIds = $checklistItems->pluck('id')->map(fn ($id) => (int) $id)->sort()->values();
            $receivedIds = collect($checklistData['completion_checklist'])
                ->pluck('item_id')
                ->map(fn ($id) => (int) $id)
                ->sort()
                ->values();

            if ($expectedIds->all() !== $receivedIds->all()) {
                throw ValidationException::withMessages([
                    'completion_checklist' => 'Responda todos os itens do checklist da etapa atual.',
                ]);
            }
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

            if ($checklistData !== null) {
                $collaborator = $request->attributes->get('collaborator');
                $submission = StageChecklistSubmission::query()->create([
                    'stage_log_id' => $openStageLog->id,
                    'product_id' => $product->id,
                    'stage_id' => $operatorStageId,
                    'user_id' => $request->user()->id,
                    'collaborator_id' => $collaborator?->id,
                    'collaborator_name' => $collaborator?->name,
                    'observations' => filled($checklistData['checklist_observations'] ?? null)
                        ? trim($checklistData['checklist_observations'])
                        : null,
                    'completed_at' => now(),
                ]);

                $answersByItemId = collect($checklistData['completion_checklist'])
                    ->keyBy(fn (array $answer): int => (int) $answer['item_id']);

                $submission->responses()->createMany(
                    $checklistItems->map(fn ($item): array => [
                        'checklist_item_id' => $item->id,
                        'description_snapshot' => $item->description,
                        'answer' => (bool) $answersByItemId->get($item->id)['answer'],
                    ])->all(),
                );
            }

            $openStageLog->update([
                'stopped_at' => now(),
            ]);

            $timingPayload = $this->buildStageLogTimingPayload($openStageLog->fresh());

            $progress = $this->advancePipelineByQueueAndParallelRules($product, $productionItemQueue);
            $consumedReservations = $progress['done']
                ? $productionStockService->consumeForCompletedProduct($product, $request->user())
                : 0;
            $this->markOrderAsDoneWhenAllProductsAreDone((string) $product->order_id);

            $product->load('currentStage:id,stage_key,stage_name');

            $this->recordProductionEventLog(
                $request,
                'task_finished',
                sprintf(
                    'Etapa finalizada. Produto ID %d, etapa ID %d, tempo produtivo %d segundos, pausas %d segundos.',
                    (int) $product->id,
                    (int) $operatorStageId,
                    (int) $timingPayload['productive_seconds'],
                    (int) $timingPayload['paused_seconds']
                ),
                $product,
                (int) $operatorStageId,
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
                    'stock_consumptions' => $consumedReservations,
                ],
            ]);
        } catch (\Throwable $e) {
            DB::rollBack();
            $this->logProductionException($request, $e, 'stop', $product);

            return response()->json([
                'status' => 'error',
                'message' => 'Não foi possível finalizar a tarefa. Tente novamente.',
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

        [$product, $operatorStageId, $productionItemQueue, $errorResponse] = $this->resolveOperatorProduct($request, $payload, 'pause');
        if ($errorResponse) {
            return $errorResponse;
        }

        if (app(OrderCancellationService::class)->isCancelled($product)) {
            return app(OrderCancellationService::class)->productionBlockedResponse();
        }

        if ($this->isProductAdminPaused($product)) {
            return response()->json([
                'message' => 'Produto pausado pelo administrador: '.($product->admin_pause_reason ?: 'sem motivo informado'),
            ], 409);
        }

        $openStageLog = Stage_log::query()
            ->where('product_id', $product->id)
            ->when($productionItemQueue, fn ($query) => $query->where('production_item_queue_id', $productionItemQueue->id))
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
                'task_paused',
                sprintf(
                    'Pausa registrada. Produto ID %d, etapa ID %d, motivo: %s',
                    (int) $product->id,
                    (int) $operatorStageId,
                    $reason
                ),
                $product,
                (int) $operatorStageId,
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
            $this->logProductionException($request, $e, 'pause', $product);

            return response()->json([
                'status' => 'error',
                'message' => 'Não foi possível pausar a tarefa. Tente novamente.',
            ], 500);
        }
    }

    public function resume(Request $request): JsonResponse
    {
        [$payload, $payloadError] = $this->parseActionPayload($request);
        if ($payloadError) {
            return $payloadError;
        }

        [$product, $operatorStageId, $productionItemQueue, $errorResponse] = $this->resolveOperatorProduct($request, $payload, 'resume');
        if ($errorResponse) {
            return $errorResponse;
        }

        if (app(OrderCancellationService::class)->isCancelled($product)) {
            return app(OrderCancellationService::class)->productionBlockedResponse();
        }

        $openStageLog = Stage_log::query()
            ->where('product_id', $product->id)
            ->when($productionItemQueue, fn ($query) => $query->where('production_item_queue_id', $productionItemQueue->id))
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
                'task_resumed',
                sprintf(
                    'Pausa finalizada. Produto ID %d, etapa ID %d, motivo: %s',
                    (int) $product->id,
                    (int) $operatorStageId,
                    (string) $openPause->reason
                ),
                $product,
                (int) $operatorStageId,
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
            $this->logProductionException($request, $e, 'resume', $product);

            return response()->json([
                'status' => 'error',
                'message' => 'Não foi possível retomar a tarefa. Tente novamente.',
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

        [$product, $operatorStageId, $productionItemQueue, $errorResponse] = $this->resolveOperatorProduct($request, $payload, 'return');
        if ($errorResponse) {
            return $errorResponse;
        }

        if (app(OrderCancellationService::class)->isCancelled($product)) {
            return app(OrderCancellationService::class)->productionBlockedResponse();
        }

        $currentQueueStage = StageQueueStage::query()
            ->where('stage_queue_id', $productionItemQueue?->stage_queue_id ?? $product->stage_queue_id)
            ->where('stage_id', $operatorStageId)
            ->where('active', true)
            ->first();

        if (! $currentQueueStage) {
            return response()->json(['message' => 'Etapa atual nao encontrada na fila do produto.'], 409);
        }

        $stageQueueId = (int) ($productionItemQueue?->stage_queue_id ?? $product->stage_queue_id);
        $parallelRule = $this->resolveParallelRuleForStage(
            $stageQueueId,
            (int) $operatorStageId,
        );

        $returnFromOrder = $parallelRule
            ? (int) $parallelRule->parallel_start_order
            : (int) $currentQueueStage->stage_order;
        $parallelStageIds = QueueParallelStage::query()
            ->where('stage_queue_id', $stageQueueId)
            ->where('active', true)
            ->pluck('stage_id');

        $previousQueueStage = StageQueueStage::query()
            ->where('stage_queue_id', $stageQueueId)
            ->where('active', true)
            ->where('stage_order', '<', $returnFromOrder)
            ->when($parallelStageIds->isNotEmpty(), fn ($query) => $query->whereNotIn('stage_id', $parallelStageIds))
            ->orderByDesc('stage_order')
            ->first();

        if (! $previousQueueStage) {
            return response()->json([
                'message' => 'Não é possível retornar esta operação porque ela está no início da fila. Se precisar interromper o trabalho, pause a operação.',
            ], 409);
        }

        $openStageLog = Stage_log::query()
            ->where('product_id', $product->id)
            ->when($productionItemQueue, fn ($query) => $query->where('production_item_queue_id', $productionItemQueue->id))
            ->where('stage_id', $operatorStageId)
            ->whereNull('stopped_at')
            ->latest('id')
            ->first();
        $hadOpenStageLog = (bool) $openStageLog;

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

            $nextStatus = ($hadOpenStageLog || $this->hasOpenStageLogsForProduct((int) $product->id, $productionItemQueue))
                ? 'in_progress'
                : 'pending';

            $product->update([
                'current_stage_id' => (int) $previousQueueStage->stage_id,
                'product_status' => $nextStatus,
            ]);

            if ($productionItemQueue) {
                $productionItemQueue->update([
                    'current_stage_id' => (int) $previousQueueStage->stage_id,
                    'status' => $nextStatus,
                    'finished_at' => null,
                ]);
            }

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
                'task_returned',
                sprintf(
                    'Produto retornado para etapa anterior. Produto ID %d, de %s para %s, motivo: %s',
                    (int) $product->id,
                    $fromStage?->stage_name ?? ('Etapa '.$operatorStageId),
                    $toStage?->stage_name ?? ('Etapa '.$previousQueueStage->stage_id),
                    $reason
                ),
                $product,
                (int) $operatorStageId,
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
            $this->logProductionException($request, $e, 'return_previous', $product);

            return response()->json([
                'status' => 'error',
                'message' => 'Não foi possível retornar a tarefa para a etapa anterior. Tente novamente.',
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
                'general_pause_started',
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
            $this->logProductionException($request, $e, 'pause_all');

            return response()->json([
                'status' => 'error',
                'message' => 'Não foi possível iniciar a pausa geral. Tente novamente.',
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
                'general_pause_finished',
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
            $this->logProductionException($request, $e, 'resume_all');

            return response()->json([
                'status' => 'error',
                'message' => 'Não foi possível encerrar a pausa geral. Tente novamente.',
            ], 500);
        }
    }

    private function buildProductionProductPayload(Products $product): array
    {
        $variationAllocations = $product->variationAllocations()->with('productVariation')->get();
        $variationPayload = $variationAllocations->map(fn ($allocation) => [
            'id' => (int) $allocation->product_variation_id,
            'name' => (string) $allocation->productVariation->name,
            'quantity' => (float) $allocation->quantity,
            'thumbnail_url' => $allocation->productVariation->thumbnail_path ? Storage::disk('public')->url($allocation->productVariation->thumbnail_path) : null,
        ])->values()->all();
        $selectColumns = [
            'products.id',
            'products.order_id',
            'orders.order_sequence',
            'orders.order_notes',
            'orders.order_status',
            'orders.cancelled_at',
            'orders.cancelled_by',
            'orders.cancellation_reason',
            'orders.client_name',
            'products.product_description',
            'products.product_barcode',
            'products.external_product_id',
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
                'productVariations' => $variationPayload,
                'product_variations' => $variationPayload,
                'current_stage_name' => $product->currentStage?->stage_name,
                'adminPaused' => (bool) ($product->admin_paused ?? false),
                'admin_paused' => (bool) ($product->admin_paused ?? false),
                'adminPauseReason' => $product->admin_pause_reason ?? null,
                'admin_pause_reason' => $product->admin_pause_reason ?? null,
                'adminPausedAt' => $product->admin_paused_at?->toISOString(),
                'admin_paused_at' => $product->admin_paused_at?->toISOString(),
                'orderStatus' => $product->order?->order_status ?? null,
                'order_status' => $product->order?->order_status ?? null,
                'cancelledAt' => $product->order?->cancelled_at?->toISOString(),
                'cancelled_at' => $product->order?->cancelled_at?->toISOString(),
                'cancellationReason' => $product->order?->cancellation_reason ?? null,
                'cancellation_reason' => $product->order?->cancellation_reason ?? null,
                'isCancelled' => app(OrderCancellationService::class)->isCancelled($product),
                'is_cancelled' => app(OrderCancellationService::class)->isCancelled($product),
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

        $productImageUrl = $item->product_image_url ?? null;
        $variationImageUrl = collect($variationPayload)->pluck('thumbnail_url')->filter()->first();
        if ($variationImageUrl) {
            $productImageUrl = $variationImageUrl;
        }
        if (empty($productImageUrl) && ! empty($item->external_product_id)) {
            $produtoVhsys = ProdutoVhsys::query()
                ->where('id_vhsys', (int) $item->external_product_id)
                ->first(['dados_json']);

            $productImageUrl = is_array($produtoVhsys?->dados_json)
                ? $this->extractProdutoVhsysImageUrl($produtoVhsys->dados_json)
                : null;
        }

        return [
            'id' => (int) $item->id,
            'orderId' => (string) $item->order_id,
            'orderSequence' => (int) $item->order_sequence,
            'clientName' => (string) $item->client_name,
            'productDescription' => (string) $item->product_description,
            'productQuantity' => $item->product_quantity ?? null,
            'product_quantity' => $item->product_quantity ?? null,
            'productImageUrl' => $productImageUrl,
            'product_image_url' => $productImageUrl,
            'productVariations' => $variationPayload,
            'product_variations' => $variationPayload,
            'adminPaused' => (bool) ($item->admin_paused ?? false),
            'admin_paused' => (bool) ($item->admin_paused ?? false),
            'adminPauseReason' => $item->admin_pause_reason ?? null,
            'admin_pause_reason' => $item->admin_pause_reason ?? null,
            'adminPausedAt' => $item->admin_paused_at?->toISOString(),
            'admin_paused_at' => $item->admin_paused_at?->toISOString(),
            'orderStatus' => $item->order_status ?? null,
            'order_status' => $item->order_status ?? null,
            'cancelledAt' => $item->cancelled_at?->toISOString(),
            'cancelled_at' => $item->cancelled_at?->toISOString(),
            'cancellationReason' => $item->cancellation_reason ?? null,
            'cancellation_reason' => $item->cancellation_reason ?? null,
            'isCancelled' => (string) ($item->order_status ?? '') === OrderCancellationService::CANCELLED_STATUS || ! is_null($item->cancelled_at ?? null),
            'is_cancelled' => (string) ($item->order_status ?? '') === OrderCancellationService::CANCELLED_STATUS || ! is_null($item->cancelled_at ?? null),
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

    private function extractProdutoVhsysImageUrl(array $produto): ?string
    {
        $images = $produto['imagens'] ?? $produto['images'] ?? [];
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
                'foto_thumb',
                'foto_grande',
                'url_thumb',
                'url_miniatura',
                'url',
                'src',
                'link',
                'foto',
                'foto_produto',
                'imagem',
            ] as $key) {
                $value = trim((string) ($image[$key] ?? ''));

                if ($value !== '') {
                    return Products::normalizeProductImageUrl($value);
                }
            }
        }

        return null;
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
            return [null, null, null, response()->json(['message' => 'Produto nao encontrado.'], 404)];
        }

        $user = $request->user();
        $allowedStageIds = $user->stages()->pluck('stages.id')->map(fn ($id) => (int) $id)->values();

        if ($allowedStageIds->isEmpty()) {
            return [null, null, null, response()->json([
                'message' => 'Operador não possui etapas vinculadas.',
            ], 403)];
        }

        $productionItemQueue = null;
        $requestedQueueId = isset($payload['production_item_queue_id']) ? (int) $payload['production_item_queue_id'] : null;

        if ($requestedQueueId && Schema::hasTable('production_item_queues')) {
            $productionItemQueue = ProductionItemQueue::query()
                ->where('id', $requestedQueueId)
                ->where('product_id', $product->id)
                ->first();

            if (! $productionItemQueue) {
                return [null, null, null, response()->json([
                    'message' => 'Fila paralela do produto nao encontrada.',
                ], 404)];
            }
        }

        $requestedStageId = isset($payload['stage_id']) ? (int) $payload['stage_id'] : null;
        if (! empty($requestedStageId)) {
            if (! $allowedStageIds->contains($requestedStageId)) {
                return [null, null, null, response()->json([
                    'message' => 'Etapa informada não pertence às permissões do operador.',
                ], 403)];
            }

            return [$product, $requestedStageId, $productionItemQueue, null];
        }

        $currentQueueStage = $this->resolveCurrentQueueStage($product, $productionItemQueue);
        if (! $currentQueueStage) {
            return [null, null, null, response()->json([
                'message' => 'Configuração inconsistente: etapa atual não está ativa na fila do produto.',
            ], 409)];
        }

        $allowedQueueStages = StageQueueStage::query()
            ->where('stage_queue_id', $productionItemQueue?->stage_queue_id ?? $product->stage_queue_id)
            ->where('active', true)
            ->whereIn('stage_id', $allowedStageIds->all())
            ->orderBy('stage_order')
            ->get();

        if ($allowedQueueStages->isEmpty()) {
            return [null, null, null, response()->json([
                'message' => 'Operador não possui etapa nesta fila de produção.',
            ], 403)];
        }

        if (in_array($action, ['stop', 'pause', 'resume'], true)) {
            $runningStageLog = Stage_log::query()
                ->where('product_id', $product->id)
                ->when($productionItemQueue, fn ($query) => $query->where('production_item_queue_id', $productionItemQueue->id))
                ->whereIn('stage_id', $allowedQueueStages->pluck('stage_id')->all())
                ->whereNull('stopped_at')
                ->latest('id')
                ->first();

            if ($runningStageLog) {
                if (! $productionItemQueue && $runningStageLog->production_item_queue_id) {
                    $productionItemQueue = ProductionItemQueue::query()->find($runningStageLog->production_item_queue_id);
                }

                return [$product, (int) $runningStageLog->stage_id, $productionItemQueue, null];
            }
        }

        $parallelRulesByStage = QueueParallelStage::query()
            ->where('stage_queue_id', $productionItemQueue?->stage_queue_id ?? $product->stage_queue_id)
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
            return [null, null, null, response()->json([
                'message' => 'Produto não pertence às etapas permitidas para o operador nesta ordem da fila.',
            ], 403)];
        }

        $notCompletedRows = $eligibleStageRows
            ->reject(fn ($row) => $this->isStageCompletedForProduct((int) $product->id, (int) $row->stage_id, $productionItemQueue))
            ->values();

        if ($notCompletedRows->count() === 1) {
            return [$product, (int) $notCompletedRows->first()->stage_id, $productionItemQueue, null];
        }

        if ($notCompletedRows->isNotEmpty()) {
            $currentStageId = $productionItemQueue?->current_stage_id ?? $product->current_stage_id;
            $currentRow = $notCompletedRows->firstWhere('stage_id', (int) $currentStageId);
            if ($currentRow) {
                return [$product, (int) $currentRow->stage_id, $productionItemQueue, null];
            }
        }

        return [null, null, null, response()->json([
            'message' => 'Informe stage_id para identificar em qual etapa o operador está atuando.',
        ], 422)];
    }

    private function resolveExecutionContext(Products $product, int $operatorStageId, ?ProductionItemQueue $productionItemQueue = null): array
    {
        $currentQueueStage = $this->resolveCurrentQueueStage($product, $productionItemQueue);
        if (! $currentQueueStage) {
            return [null, response()->json([
                'message' => 'Configuração inconsistente: etapa atual não está ativa na fila do produto.',
                'data' => [
                    'product_id' => (int) $product->id,
                    'stage_queue_id' => (int) ($productionItemQueue?->stage_queue_id ?? $product->stage_queue_id),
                    'current_stage_id' => (int) ($productionItemQueue?->current_stage_id ?? $product->current_stage_id),
                ],
            ], 409)];
        }

        $operatorQueueStage = StageQueueStage::query()
            ->where('stage_queue_id', $productionItemQueue?->stage_queue_id ?? $product->stage_queue_id)
            ->where('stage_id', $operatorStageId)
            ->where('active', true)
            ->first();

        if (! $operatorQueueStage) {
            return [null, response()->json([
                'message' => 'Etapa do operador não pertence à fila ativa do produto.',
            ], 409)];
        }

        $parallelRule = $this->resolveParallelRuleForStage(
            (int) ($productionItemQueue?->stage_queue_id ?? $product->stage_queue_id),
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

    private function resolveCurrentQueueStage(Products $product, ?ProductionItemQueue $productionItemQueue = null): ?StageQueueStage
    {
        return StageQueueStage::query()
            ->where('stage_queue_id', $productionItemQueue?->stage_queue_id ?? $product->stage_queue_id)
            ->where('stage_id', $productionItemQueue?->current_stage_id ?? $product->current_stage_id)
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

    private function isStageCompletedForProduct(int $productId, int $stageId, ?ProductionItemQueue $productionItemQueue = null): bool
    {
        return Stage_log::query()
            ->where('product_id', $productId)
            ->when($productionItemQueue, fn ($query) => $query->where('production_item_queue_id', $productionItemQueue->id))
            ->where('stage_id', $stageId)
            ->whereNotNull('stopped_at')
            ->exists();
    }

    private function hasOpenStageLogsForProduct(int $productId, ?ProductionItemQueue $productionItemQueue = null): bool
    {
        return Stage_log::query()
            ->where('product_id', $productId)
            ->when($productionItemQueue, fn ($query) => $query->where('production_item_queue_id', $productionItemQueue->id))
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

    private function recordProductionEventLog(
        Request $request,
        string $eventKey,
        string $message,
        ?Products $product = null,
        ?int $stageId = null,
    ): void
    {
        $user = $request->user();
        $collaborator = $request->attributes->get('collaborator');
        $context = $product
            ? sprintf('Pedido %s · item ID %d. ', (string) $product->order_id, (int) $product->id)
            : '';

        if (! $user) {
            return;
        }

        app(OperatorActivityLogger::class)->record(
            $user,
            $eventKey,
            $context.$message,
            $product,
            $stageId ? Stage::query()->find($stageId) : null,
            $collaborator,
            'update',
        );
    }

    private function logProductionException(Request $request, \Throwable $exception, string $action, ?Products $product = null): void
    {
        $collaborator = $request->attributes->get('collaborator');

        Log::error('Falha técnica em uma ação operacional de produção.', [
            'action' => $action,
            'exception' => $exception,
            'user_id' => $request->user()?->id,
            'collaborator_id' => $collaborator?->id,
            'product_id' => $product?->id,
            'order_id' => $product?->order_id,
        ]);
    }

    private function isProductAdminPaused(Products $product): bool
    {
        return Schema::hasColumn('products', 'admin_paused') && (bool) $product->admin_paused;
    }

    private function advancePipelineByQueueAndParallelRules(Products $product, ?ProductionItemQueue $productionItemQueue = null): array
    {
        $advanced = false;
        $maxIterations = 100;
        $stageQueueId = $productionItemQueue?->stage_queue_id ?? $product->stage_queue_id;
        $parallelStageIdsInQueue = QueueParallelStage::query()
            ->where('stage_queue_id', $stageQueueId)
            ->where('active', true)
            ->pluck('stage_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        while ($maxIterations-- > 0) {
            $currentQueueStage = $this->resolveCurrentQueueStage($product, $productionItemQueue);
            if (! $currentQueueStage) {
                break;
            }

            $currentOrder = (int) $currentQueueStage->stage_order;
            $currentStageId = (int) $currentQueueStage->stage_id;

            $baseStageDone = $this->isStageCompletedForProduct((int) $product->id, $currentStageId, $productionItemQueue);
            if (! $baseStageDone) {
                break;
            }

            $parallelStagesThatCloseHere = QueueParallelStage::query()
                ->where('stage_queue_id', $stageQueueId)
                ->where('active', true)
                ->where('parallel_end_order', $currentOrder)
                ->pluck('stage_id')
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values();

            $allClosingParallelDone = $parallelStagesThatCloseHere
                ->every(fn (int $stageId) => $this->isStageCompletedForProduct((int) $product->id, $stageId, $productionItemQueue));

            if (! $allClosingParallelDone) {
                break;
            }

            $nextQueueStage = StageQueueStage::query()
                ->where('stage_queue_id', $stageQueueId)
                ->where('active', true)
                ->where('stage_order', '>', $currentOrder)
                ->when(
                    $parallelStageIdsInQueue->isNotEmpty(),
                    fn ($query) => $query->whereNotIn('stage_id', $parallelStageIdsInQueue->all())
                )
                ->orderBy('stage_order')
                ->first();

            if (! $nextQueueStage) {
                if ($productionItemQueue) {
                    $productionItemQueue->update([
                        'status' => 'done',
                        'finished_at' => now(),
                    ]);

                    $allQueuesDone = ! ProductionItemQueue::query()
                        ->where('product_id', $product->id)
                        ->whereNotIn('status', ['done', 'skipped'])
                        ->exists();

                    if ($allQueuesDone) {
                        $product->update(['product_status' => 'done']);
                    } else {
                        $nextOpenQueue = ProductionItemQueue::query()
                            ->where('product_id', $product->id)
                            ->whereNotIn('status', ['done', 'skipped'])
                            ->orderBy('position')
                            ->first();

                        if ($nextOpenQueue) {
                            $product->update([
                                'stage_queue_id' => (int) $nextOpenQueue->stage_queue_id,
                                'current_stage_id' => (int) $nextOpenQueue->current_stage_id,
                                'product_status' => $this->hasOpenStageLogsForProduct((int) $product->id) ? 'in_progress' : 'pending',
                            ]);
                        }
                    }

                    return [
                        'done' => $allQueuesDone,
                        'advanced' => $advanced,
                    ];
                }

                $product->update(['product_status' => 'done']);

                return [
                    'done' => true,
                    'advanced' => $advanced,
                ];
            }

            if ($productionItemQueue) {
                $productionItemQueue->update([
                    'current_stage_id' => (int) $nextQueueStage->stage_id,
                    'status' => $this->hasOpenStageLogsForProduct((int) $product->id, $productionItemQueue) ? 'in_progress' : 'pending',
                ]);
            } else {
                $product->update([
                    'current_stage_id' => (int) $nextQueueStage->stage_id,
                ]);
            }

            $advanced = true;
        }

        if ($productionItemQueue) {
            $productionItemQueue->update([
                'status' => $this->hasOpenStageLogsForProduct((int) $product->id, $productionItemQueue) ? 'in_progress' : 'pending',
            ]);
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
            'production_item_queue_id' => ['nullable', 'integer'],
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

    private function ensureProductQueueRows(Products $product): void
    {
        if (! Schema::hasTable('production_item_queues') || ! $product->stage_queue_id) {
            return;
        }

        $exists = ProductionItemQueue::query()
            ->where('product_id', $product->id)
            ->exists();

        if ($exists) {
            return;
        }

        $firstStage = StageQueueStage::query()
            ->where('stage_queue_id', $product->stage_queue_id)
            ->where('active', true)
            ->orderBy('stage_order')
            ->first();

        ProductionItemQueue::create([
            'product_id' => $product->id,
            'stage_queue_id' => (int) $product->stage_queue_id,
            'current_stage_id' => $product->current_stage_id ?: $firstStage?->stage_id,
            'position' => 1,
            'status' => in_array($product->product_status, ['pending', 'in_progress', 'done'], true)
                ? $product->product_status
                : 'pending',
            'started_at' => $product->product_status === 'in_progress' ? now() : null,
            'finished_at' => $product->product_status === 'done' ? now() : null,
        ]);
    }

    private function buildProductQueueSequencePayload(?Products $product): array
    {
        if (! $product || ! Schema::hasTable('production_item_queues')) {
            return [];
        }

        return ProductionItemQueue::query()
            ->where('product_id', $product->id)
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
            ->map(fn ($row) => [
                'id' => (int) $row->id,
                'product_id' => (int) $row->product_id,
                'stage_queue_id' => (int) $row->stage_queue_id,
                'stage_queue_name' => (string) ($row->queue_name ?? ''),
                'current_stage_id' => $row->current_stage_id ? (int) $row->current_stage_id : null,
                'current_stage_name' => $row->current_stage_name ?? null,
                'position' => (int) $row->position,
                'status' => (string) $row->status,
                'started_at' => $row->started_at,
                'finished_at' => $row->finished_at,
            ])
            ->values()
            ->all();
    }
}
