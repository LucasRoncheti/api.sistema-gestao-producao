<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\StageQueueStageReorderRequest;
use App\Http\Requests\StageQueueStageStoreRequest;
use App\Models\StageQueue;
use App\Models\StageQueueStage;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class StageQueueStageController extends Controller
{
    public function index(StageQueue $stageQueue): JsonResponse
    {
        if (! $stageQueue->active) {
            return response()->json([
                'status' => 'error',
                'message' => 'Fila não encontrada',
            ], 404);
        }

        $stages = $stageQueue->stages()
            ->orderBy('stage_queue_stages.stage_order') // ajuste se seu pivot tiver outro nome
            ->get();

        return response()->json([
            'status' => 'ok',
            'message' => 'Estágios da fila recuperados com sucesso',
            'data' => $stages,
        ]);
    }

    public function store(
        StageQueueStageStoreRequest $request,
        StageQueue $stageQueue
    ): JsonResponse {
        if (! $stageQueue->active) {
            return response()->json([
                'status' => 'error',
                'message' => 'Fila não encontrada',
            ], 404);
        }

        $data = $request->validated();

        $stageId = (int) $data['stage_id'];
        $stageOrder = (int) $data['stage_order'];

        $existingRow = StageQueueStage::where('stage_queue_id', $stageQueue->id)
            ->where('stage_id', $stageId)
            ->first();

        if ($existingRow && $existingRow->active) {
            return response()->json([
                'status' => 'error',
                'message' => 'Este estágio já está cadastrado nesta fila.',
            ], 422);
        }

        DB::transaction(function () use (
            $stageQueue,
            $stageId,
            $stageOrder,
            $existingRow,
            &$row
        ) {

            // Empurra pra baixo quem já ocupa a posição (e os seguintes)
            StageQueueStage::where('stage_queue_id', $stageQueue->id)
                ->where('active', true)
                ->where('stage_order', '>=', $stageOrder)
                ->update([
                    'stage_order' => DB::raw('stage_order + 1'),
                ]);

            if ($existingRow) {
                $existingRow->update([
                    'stage_order' => $stageOrder,
                    'active' => true,
                ]);
                $row = $existingRow->fresh();
            } else {
                $row = StageQueueStage::create([
                    'stage_queue_id' => $stageQueue->id,
                    'stage_id' => $stageId,
                    'stage_order' => $stageOrder,
                    'active' => true,
                ]);
            }
        });

        $stages = $stageQueue->stages()
            ->orderBy('stage_queue_stages.stage_order')
            ->get();

        return response()->json([
            'status' => 'ok',
            'message' => 'Estágio adicionado à fila com sucesso',
            'data' => [
                'created' => $row,
                'stages' => $stages,
            ],
        ], 201);
    }

    public function reorder(
        StageQueueStageReorderRequest $request,
        StageQueue $stageQueue
    ): JsonResponse {
        if (! $stageQueue->active) {
            return response()->json([
                'status' => 'error',
                'message' => 'Fila não encontrada',
            ], 404);
        }

        $data = $request->validated();

        // 1) validações rápidas (evita erro 1062 antes do banco)
        $items = collect($data['items']);

        // stage_id únicos
        if ($items->pluck('stage_id')->duplicates()->isNotEmpty()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Itens duplicados (stage_id repetido).',
            ], 422);
        }

        // stage_order únicos
        if ($items->pluck('stage_order')->duplicates()->isNotEmpty()) {
            return response()->json([
                'status' => 'error',
                'message' => 'Ordem duplicada (stage_order repetido).',
            ], 422);
        }

        $stageIds = $items->pluck('stage_id')->values()->all();

        DB::transaction(function () use ($items, $stageIds, $stageQueue) {

            // 2) FASE TEMP: joga os stage_order para um range seguro (ex: +1000)
            StageQueueStage::where('stage_queue_id', $stageQueue->id)
                ->whereIn('stage_id', $stageIds)
                ->where('active', true)
                ->update([
                    'stage_order' => DB::raw('stage_order + 1000'),
                ]);

            // 3) FASE FINAL: aplica a ordem real
            foreach ($items as $item) {
                StageQueueStage::where('stage_queue_id', $stageQueue->id)
                    ->where('stage_id', $item['stage_id'])
                    ->where('active', true)
                    ->update(['stage_order' => (int) $item['stage_order']]);
            }
        });

        $stages = $stageQueue->stages()
            ->orderBy('stage_queue_stages.stage_order')
            ->get();

        return response()->json([
            'status' => 'ok',
            'message' => 'Ordem dos estágios atualizada com sucesso',
            'data' => $stages,
        ]);
    }

    public function destroy(StageQueue $stageQueue, int $stageId): JsonResponse
    {
        if (! $stageQueue->active) {
            return response()->json([
                'status' => 'error',
                'message' => 'Fila não encontrada',
            ], 404);
        }

        $updated = StageQueueStage::where('stage_queue_id', $stageQueue->id)
            ->where('stage_id', $stageId)
            ->where('active', true)
            ->update(['active' => false]);

        if (! $updated) {
            return response()->json([
                'status' => 'error',
                'message' => 'Estágio não encontrado nesta fila',
            ], 404);
        }

        $stages = $stageQueue->stages()
            ->orderBy('stage_queue_stages.stage_order')
            ->get();

        return response()->json([
            'status' => 'ok',
            'message' => 'Estágio desativado da fila com sucesso',
            'data' => $stages,
        ]);
    }
}
