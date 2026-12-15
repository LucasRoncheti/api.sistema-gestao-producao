<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\AcknowledgeProductionOrderAlertsRequest;
use App\Http\Requests\SnoozeProductionOrderAlertsRequest;
use App\Services\Production\ProductionOrderAlertService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProductionOrderAlertController extends Controller
{
    public function index(Request $request, ProductionOrderAlertService $service): JsonResponse
    {
        $alerts = $service->pending($request->user());

        return response()->json(['alerts' => $alerts, 'count' => $alerts->count()]);
    }

    public function acknowledge(AcknowledgeProductionOrderAlertsRequest $request, ProductionOrderAlertService $service): JsonResponse
    {
        $user = $request->user();
        if (! $service->canReceive($user)) {
            return response()->json([
                'message' => 'Este operador não acompanha avisos de novos pedidos.',
            ], 403);
        }

        $payload = $request->validated();
        $stage = null;
        $collaborator = $request->attributes->get('collaborator');

        if ($user->role === 'operator') {
            $stage = $user->stages()->whereKey((int) ($payload['stage_id'] ?? 0))->first();
            if (! $stage) {
                return response()->json([
                    'message' => 'A etapa informada não pertence ao operador autenticado.',
                ], 403);
            }

            if (! $collaborator) {
                return response()->json([
                    'message' => 'Identifique o colaborador que está confirmando a ciência.',
                    'code' => 'collaborator_session_required',
                ], 423);
            }
        }

        $count = $service->acknowledge($payload['alert_ids'], $user, $collaborator, $stage);

        return response()->json([
            'message' => 'Novos pedidos confirmados.',
            'acknowledged_count' => $count,
        ]);
    }

    public function snooze(SnoozeProductionOrderAlertsRequest $request, ProductionOrderAlertService $service): JsonResponse
    {
        $result = $service->snooze($request->validated('alert_ids'), $request->user());

        return response()->json([
            'message' => $result['snoozed_count'] > 0
                ? 'Aviso oculto da TV por 1 hora. A ciência continua pendente.'
                : 'Nenhum aviso foi alterado. Atualize a lista para consultar a situação atual.',
            ...$result,
        ]);
    }
}
