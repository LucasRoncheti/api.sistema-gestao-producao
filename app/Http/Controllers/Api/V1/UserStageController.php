<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\UpdateUserStageNewOrderVisibilityRequest;
use App\Http\Requests\UserStageStoreRequest;
use App\Models\User;
use App\Models\UserStage;
use Illuminate\Http\JsonResponse;

class UserStageController extends Controller
{
    public function index(User $user): JsonResponse
    {
        $stages = $user->stages()->get();

        return response()->json([
            'status' => 'ok',
            'message' => 'Estágios do usuário recuperados com sucesso',
            'data' => $stages,
            'success' => true,
        ]);
    }

    public function store(
        UserStageStoreRequest $request,
        User $user
    ): JsonResponse {
        $data = $request->validated();

        $row = UserStage::where([
            'user_id' => $user->id,
            'stage_id' => $data['stage_id'],
        ])->first();

        if ($row && $row->active) {
            return response()->json([
                'status' => 'error',
                'message' => 'Esse estágio já está associado ao usuário',
                'data' => $row,
            ], 409);
        }

        if ($row && ! $row->active) {
            $row->update(['active' => true]);
        } else {
            $row = UserStage::create([
                'user_id' => $user->id,
                'stage_id' => $data['stage_id'],
                'active' => true,
            ]);
        }

        return response()->json([
            'status' => 'ok',
            'message' => 'Estágio associado ao usuário com sucesso',
            'data' => $row,
        ], 201);
    }

    public function destroy(User $user, int $stageId): JsonResponse
    {
        $updated = UserStage::where('user_id', $user->id)
            ->where('stage_id', $stageId)
            ->where('active', true)
            ->update([
                'active' => false,
                'can_view_new_orders' => false,
                'new_order_collaborator_id' => null,
            ]);

        if (! $updated) {
            return response()->json([
                'status' => 'error',
                'message' => 'Associação não encontrada',
                'success' => false,
            ], 404);
        }

        return response()->json([
            'status' => 'ok',
            'message' => 'Estágio desativado do usuário com sucesso',
            'success' => true,
        ]);
    }

    public function updateNewOrderVisibility(
        UpdateUserStageNewOrderVisibilityRequest $request,
        User $user,
        int $stageId
    ): JsonResponse {
        if ($user->role !== 'operator') {
            return response()->json([
                'status' => 'error',
                'message' => 'Somente operadores podem acompanhar novos pedidos.',
            ], 422);
        }

        $association = UserStage::query()
            ->where('user_id', $user->id)
            ->where('stage_id', $stageId)
            ->where('active', true)
            ->whereHas('stage', fn ($query) => $query->where('active', true))
            ->first();

        if (! $association) {
            return response()->json([
                'status' => 'error',
                'message' => 'O usuário precisa ser responsável por este estágio.',
            ], 404);
        }

        $association->update([
            'can_view_new_orders' => $request->boolean('enabled'),
            'new_order_collaborator_id' => $request->validated('collaborator_id'),
        ]);

        return response()->json([
            'status' => 'ok',
            'message' => $association->can_view_new_orders
                ? 'Acompanhamento de novos pedidos ativado.'
                : 'Acompanhamento de novos pedidos desativado.',
            'data' => $association->fresh(),
        ]);
    }
}
