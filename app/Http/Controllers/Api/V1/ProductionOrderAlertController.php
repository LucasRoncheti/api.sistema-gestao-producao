<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\AcknowledgeProductionOrderAlertsRequest;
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
        $payload = $request->validated();

        $count = $service->acknowledge($payload['alert_ids'], (int) $request->user()->id);

        return response()->json([
            'message' => 'Novos pedidos confirmados.',
            'acknowledged_count' => $count,
        ]);
    }
}
