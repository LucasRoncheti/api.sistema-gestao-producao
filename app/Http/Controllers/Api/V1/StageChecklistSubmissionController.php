<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Stage_log;
use Illuminate\Http\JsonResponse;

class StageChecklistSubmissionController extends Controller
{
    public function show(Stage_log $stageLog): JsonResponse
    {
        $submission = $stageLog->checklistSubmission()
            ->with([
                'user:id,name',
                'collaborator:id,name',
                'stage:id,stage_name',
                'responses:id,submission_id,description_snapshot,answer',
            ])
            ->first();

        if (! $submission) {
            return response()->json([
                'status' => 'ok',
                'message' => 'Esta conclusão não possui checklist registrado.',
                'data' => null,
            ]);
        }

        return response()->json([
            'status' => 'ok',
            'data' => [
                'id' => $submission->id,
                'stage_log_id' => $submission->stage_log_id,
                'stage_name' => $submission->stage?->stage_name,
                'operator' => [
                    'id' => $submission->user?->id,
                    'name' => $submission->user?->name,
                ],
                'collaborator' => [
                    'id' => $submission->collaborator?->id,
                    'name' => $submission->collaborator_name ?? $submission->collaborator?->name,
                ],
                'observations' => $submission->observations,
                'completed_at' => $submission->completed_at?->toISOString(),
                'responses' => $submission->responses->map(fn ($response): array => [
                    'id' => $response->id,
                    'description' => $response->description_snapshot,
                    'answer' => (bool) $response->answer,
                ])->values(),
            ],
        ]);
    }
}
