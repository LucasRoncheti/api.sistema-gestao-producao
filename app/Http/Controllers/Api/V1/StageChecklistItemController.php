<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\StageChecklistItemCheckRequest;
use App\Http\Requests\StageChecklistItemStoreRequest;
use App\Models\Stage;
use App\Models\StageChecklistItem;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class StageChecklistItemController extends Controller
{
    public function store(StageChecklistItemStoreRequest $request, Stage $stage): JsonResponse
    {
        abort_unless($stage->active, 404);

        $item = DB::transaction(function () use ($request, $stage): StageChecklistItem {
            $nextPosition = ((int) $stage->checklistItems()->max('position')) + 1;

            return $stage->checklistItems()->create([
                'description' => trim($request->validated('description')),
                'position' => $nextPosition,
                'is_checked' => false,
            ]);
        });

        return response()->json([
            'status' => 'ok',
            'message' => 'Item adicionado ao checklist',
            'data' => $item,
        ], 201);
    }

    public function updateCheck(
        StageChecklistItemCheckRequest $request,
        Stage $stage,
        StageChecklistItem $checklistItem
    ): JsonResponse {
        $this->ensureItemBelongsToStage($stage, $checklistItem);

        $checklistItem->update([
            'is_checked' => $request->validated('is_checked'),
        ]);

        return response()->json([
            'status' => 'ok',
            'message' => $checklistItem->is_checked
                ? 'Item validado com sucesso'
                : 'Validação do item removida',
            'data' => $checklistItem->fresh(),
        ]);
    }

    public function destroy(Stage $stage, StageChecklistItem $checklistItem): JsonResponse
    {
        $this->ensureItemBelongsToStage($stage, $checklistItem);
        $checklistItem->delete();

        return response()->json([
            'status' => 'ok',
            'message' => 'Item removido do checklist',
            'data' => null,
        ]);
    }

    private function ensureItemBelongsToStage(Stage $stage, StageChecklistItem $checklistItem): void
    {
        abort_unless($stage->active && $checklistItem->stage_id === $stage->id, 404);
    }
}
