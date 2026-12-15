<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\StageQueueStoreRequest;
use App\Http\Requests\StageQueueUpdateRequest;
use App\Models\StageQueue;
use Illuminate\Http\JsonResponse;

class StageQueueController extends Controller
{
    public function index(): JsonResponse
    {
        $queues = StageQueue::with(['stages'])
            ->where('active', true)
            ->orderBy('id')
            ->get();

        return response()->json([
            'status'  => 'ok',
            'message' => 'Filas recuperadas com sucesso',
            'data'    => $queues,
        ]);
    }

    public function store(StageQueueStoreRequest $request): JsonResponse
    {
        $queue = StageQueue::create($request->validated());

        return response()->json([
            'status'  => 'ok',
            'message' => 'Fila criada com sucesso',
            'data'    => $queue,
        ], 201);
    }

    public function show(StageQueue $stageQueue): JsonResponse
    {
        if (! $stageQueue->active) {
            return response()->json([
                'status' => 'error',
                'message' => 'Fila não encontrada',
            ], 404);
        }

        $queue = $stageQueue->load('stages');

        return response()->json([
            'status'  => 'ok',
            'message' => 'Fila recuperada com sucesso',
            'data'    => $queue,
        ]);
    }

    public function update(
        StageQueueUpdateRequest $request,
        StageQueue $stageQueue
    ): JsonResponse {
        $stageQueue->update($request->validated());

        return response()->json([
            'status'  => 'ok',
            'message' => 'Fila atualizada com sucesso',
            'data'    => $stageQueue->fresh('stages'),
        ]);
    }

    public function destroy(StageQueue $stageQueue): JsonResponse
    {
        $stageQueue->update(['active' => false]);

        return response()->json([
            'status'  => 'ok',
            'message' => 'Fila excluída das novas seleções com sucesso',
            'data'    => null,
        ]);
    }
}
