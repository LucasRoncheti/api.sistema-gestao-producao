<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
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
            'status'  => 'ok',
            'message' => 'Estágios do usuário recuperados com sucesso',
            'data'    => $stages,
            'success' => true,
        ]);
    }

    public function store(
        UserStageStoreRequest $request,
        User $user
    ): JsonResponse {
        $data = $request->validated();

        $row = UserStage::where([
            'user_id'  => $user->id,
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
                'user_id'  => $user->id,
                'stage_id' => $data['stage_id'],
                'active'   => true,
            ]);
        }

        return response()->json([
            'status'  => 'ok',
            'message' => 'Estágio associado ao usuário com sucesso',
            'data'    => $row,
        ], 201);
    }

    public function destroy(User $user, int $stageId): JsonResponse
    {
        $updated = UserStage::where('user_id', $user->id)
            ->where('stage_id', $stageId)
            ->where('active', true)
            ->update(['active' => false]);

        if (! $updated) {
            return response()->json([
                'status' => 'error',
                'message' => 'Associação não encontrada',
                'success' => false,
            ], 404);
        }

        return response()->json([
            'status'  => 'ok',
            'message' => 'Estágio desativado do usuário com sucesso',
            'success' => true,
        ]);
    }
}
