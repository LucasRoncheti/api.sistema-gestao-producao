<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\StageQueueParallelStageStoreRequest;
use App\Models\QueueParallelStage;
use App\Models\StageQueue;
use App\Models\StageQueueStage;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class StageQueueParallelStageController extends Controller
{
    public function index(StageQueue $stageQueue): JsonResponse
    {
        if (! $stageQueue->active) {
            return response()->json([
                'status' => 'error',
                'message' => 'Fila não encontrada',
            ], 404);
        }

        $parallelStages = QueueParallelStage::where('stage_queue_id', $stageQueue->id)
            ->orderBy('stage_id')
            ->get();

        return response()->json([
            'status' => 'ok',
            'message' => 'Configuração de paralelismo recuperada com sucesso',
            'data' => $parallelStages,
        ]);
    }

    public function store(
        StageQueueParallelStageStoreRequest $request,
        StageQueue $stageQueue
    ): JsonResponse {
        if (! $stageQueue->active) {
            return response()->json([
                'status' => 'error',
                'message' => 'Fila não encontrada',
            ], 404);
        }

        $items = collect($request->validated()['items']);

        if ($items->pluck('stage_id')->duplicates()->isNotEmpty()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Itens duplicados (stage_id repetido).',
            ], 422);
        }

        if ($items->pluck('stage_queue_id')->contains(fn (int $queueId) => $queueId !== $stageQueue->id)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Todos os itens devem usar o mesmo stage_queue_id da rota.',
            ], 422);
        }

        $validStageIds = StageQueueStage::where('stage_queue_id', $stageQueue->id)
            ->where('active', true)
            ->pluck('stage_id');

        $invalidStageIds = $items->pluck('stage_id')->diff($validStageIds)->values()->all();

        if (! empty($invalidStageIds)) {
            return response()->json([
                'status' => 'error',
                'message' => 'Existem estágios que não pertencem à fila informada.',
                'data' => ['invalid_stage_ids' => $invalidStageIds],
            ], 422);
        }

        DB::transaction(function () use ($items, $stageQueue) {
            $payloadStageIds = $items->pluck('stage_id')->values()->all();

            if (empty($payloadStageIds)) {
                QueueParallelStage::where('stage_queue_id', $stageQueue->id)
                    ->update(['active' => false]);

                return;
            }

            QueueParallelStage::where('stage_queue_id', $stageQueue->id)
                ->whereNotIn('stage_id', $payloadStageIds)
                ->update(['active' => false]);

            foreach ($items as $item) {
                $row = QueueParallelStage::where('stage_queue_id', $stageQueue->id)
                    ->where('stage_id', $item['stage_id'])
                    ->first();

                if ($row) {
                    $row->update([
                        'parallel_start_order' => $item['parallel_start_order'],
                        'parallel_end_order' => $item['parallel_end_order'],
                        'active' => $item['active'],
                    ]);

                    continue;
                }

                QueueParallelStage::create([
                    'stage_queue_id' => $stageQueue->id,
                    'stage_id' => $item['stage_id'],
                    'parallel_start_order' => $item['parallel_start_order'],
                    'parallel_end_order' => $item['parallel_end_order'],
                    'active' => $item['active'],
                ]);
            }
        });

        $parallelStages = QueueParallelStage::where('stage_queue_id', $stageQueue->id)
            ->orderBy('stage_id')
            ->get();

        return response()->json([
            'status' => 'ok',
            'message' => 'Configuração de paralelismo atualizada com sucesso!',
            'data' => $parallelStages,
        ]);
    }
}
