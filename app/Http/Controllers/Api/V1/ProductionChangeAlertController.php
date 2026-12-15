<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\AcknowledgeProductionChangeAlertsRequest;
use App\Models\ProductionChangeAlert;
use App\Services\Production\ProductionAlertReceiptService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProductionChangeAlertController extends Controller
{
    public function index(Request $request, ProductionAlertReceiptService $receipts): JsonResponse
    {
        $query = ProductionChangeAlert::query()
            ->join('orders', 'orders.order_id', '=', 'production_change_alerts.order_id')
            ->join('users', 'users.id', '=', 'production_change_alerts.changed_by');

        $alerts = $receipts->applyVisibility(
            $query->toBase(),
            ProductionAlertReceiptService::CHANGE,
            'production_change_alerts',
            $request->user(),
        )
            ->orderBy('production_change_alerts.created_at')
            ->get([
                'production_change_alerts.id', 'production_change_alerts.order_id',
                'production_change_alerts.product_id', 'production_change_alerts.subject',
                'production_change_alerts.changes', 'production_change_alerts.created_at',
                'orders.order_sequence', 'orders.client_name', 'users.name as changed_by_name',
            ])->map(fn ($alert) => [
                'id' => (int) $alert->id,
                'order_id' => (string) $alert->order_id,
                'order_number' => '#'.ltrim((string) ($alert->order_sequence ?: $alert->order_id), '#'),
                'client_name' => (string) $alert->client_name,
                'subject' => (string) $alert->subject,
                'changes' => is_array($alert->changes) ? $alert->changes : (json_decode((string) $alert->changes, true) ?: []),
                'changed_by_name' => (string) $alert->changed_by_name,
                'created_at' => $alert->created_at,
            ])->values();

        return response()->json(['alerts' => $alerts, 'count' => $alerts->count()]);
    }

    public function acknowledge(AcknowledgeProductionChangeAlertsRequest $request, ProductionAlertReceiptService $receipts): JsonResponse
    {
        $count = $receipts->acknowledge(
            ProductionAlertReceiptService::CHANGE,
            'production_change_alerts',
            $request->validated('alert_ids'),
            (int) $request->user()->id,
        );

        return response()->json(['message' => 'Alterações confirmadas.', 'acknowledged_count' => $count]);
    }
}
