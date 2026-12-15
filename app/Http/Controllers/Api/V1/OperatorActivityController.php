<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Logs;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OperatorActivityController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'stage_id' => ['required', 'integer', 'exists:stages,id'],
            'per_page' => ['sometimes', 'integer', 'min:10', 'max:50'],
        ]);

        $user = $request->user();
        $stageId = (int) $validated['stage_id'];
        $stage = $user->stages()->whereKey($stageId)->first();

        if (! $stage) {
            return response()->json([
                'message' => 'A etapa informada não pertence ao operador autenticado.',
            ], 403);
        }

        $logs = Logs::query()
            ->where('user_id', $user->id)
            ->whereNotNull('event_key')
            ->where(function ($query) use ($stageId) {
                $query->where('stage_id', $stageId)->orWhereNull('stage_id');
            })
            ->latest('created_at')
            ->latest('id')
            ->paginate((int) ($validated['per_page'] ?? 30));

        $logs->through(fn (Logs $log): array => [
            'id' => (int) $log->id,
            'event_key' => (string) $log->event_key,
            'message' => (string) $log->message,
            'operator' => [
                'id' => (int) $log->user_id,
                'name' => (string) $log->user,
            ],
            'collaborator' => $log->collaborator_id || $log->collaborator_name ? [
                'id' => $log->collaborator_id ? (int) $log->collaborator_id : null,
                'name' => $log->collaborator_name,
            ] : null,
            'stage' => $log->stage_id || $log->stage_name ? [
                'id' => $log->stage_id ? (int) $log->stage_id : null,
                'name' => $log->stage_name,
            ] : null,
            'order' => $log->order_record_id || $log->order_number ? [
                'record_id' => $log->order_record_id ? (int) $log->order_record_id : null,
                'id' => $log->order_number,
                'sequence' => $log->order_sequence,
                'name' => $log->order_sequence ? 'Pedido #'.$log->order_sequence : 'Pedido '.$log->order_number,
                'client_name' => $log->client_name,
            ] : null,
            'item' => $log->product_item_id || $log->product_name ? [
                'id' => $log->product_item_id ? (int) $log->product_item_id : null,
                'name' => $log->product_name,
            ] : null,
            'occurred_at' => $log->created_at?->toISOString(),
        ]);

        return response()->json($logs);
    }
}
