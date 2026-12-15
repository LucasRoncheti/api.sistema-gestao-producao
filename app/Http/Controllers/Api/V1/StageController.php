<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\StageStoreRequest;
use App\Http\Requests\StageUpdateRequest;
use App\Models\Stage;
use Illuminate\Http\JsonResponse;

class StageController extends Controller
{
    public function index(): JsonResponse
    {

        $stages = Stage::query()
            ->with([
                'users:id,name,role',
                'checklistItems:id,stage_id,description,position,is_checked',
            ])
            ->where('active', true)
            ->orderBy('id')
            ->select('id', 'stage_key', 'stage_name')
            ->get();

        return response()->json([
            'status' => 'ok',
            'message' => 'Estágios recuperados com sucesso',
            'data' => $stages,
        ]);
    }

    public function store(StageStoreRequest $request): JsonResponse
    {
        $stage = Stage::create($request->validated());

        return response()->json([
            'status' => 'ok',
            'message' => 'Estágio criado com sucesso',
            'data' => $stage,
        ], 201);
    }

    public function show(Stage $stage): JsonResponse
    {
        if (! $stage->active) {
            return response()->json([
                'status' => 'error',
                'message' => 'Estágio não encontrado',
            ], 404);
        }

        return response()->json([
            'status' => 'ok',
            'message' => 'Estágio recuperado com sucesso',
            'data' => $stage,
        ]);
    }

    public function update(StageUpdateRequest $request, Stage $stage): JsonResponse
    {
        $stage->update($request->validated());

        return response()->json([
            'status' => 'ok',
            'message' => 'Estágio atualizado com sucesso',
            'data' => $stage->fresh(),
        ]);
    }

    public function destroy(Stage $stage): JsonResponse
    {
        $stage->update(['active' => false]);

        return response()->json([
            'status' => 'ok',
            'message' => 'Estágio desativado com sucesso',
            'data' => null,
        ]);
    }
}
