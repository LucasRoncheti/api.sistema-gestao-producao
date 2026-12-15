<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\ProductionDeadlineSettingsRequest;
use App\Http\Requests\UpdateOrderDeliveryDateRequest;
use App\Models\Orders;
use App\Services\Orders\ProductionDeliveryDeadline;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class ProductionDeadlineController extends Controller
{
    public function settings(ProductionDeliveryDeadline $deadline): JsonResponse
    {
        return response()->json($deadline->settings());
    }

    public function updateSettings(ProductionDeadlineSettingsRequest $request, ProductionDeliveryDeadline $deadline): JsonResponse
    {
        $deadline->updateSettings($request->validated());

        return response()->json($deadline->settings());
    }

    public function updateOrder(UpdateOrderDeliveryDateRequest $request, string $orderId, ProductionDeliveryDeadline $deadline): JsonResponse
    {
        $date = $request->validated('expected_delivery_date');

        $order = DB::transaction(function () use ($orderId, $date): Orders {
            $order = Orders::query()->where('order_id', $orderId)->lockForUpdate()->firstOrFail();
            abort_if(! in_array($order->order_status, ['pending', 'in_progress'], true) || $order->isCancelled(), 422, 'A previsão só pode ser alterada para pedidos pendentes ou em produção.');
            $order->update(['expected_delivery_date' => $date]);

            return $order;
        });

        return response()->json([
            'delivery_deadline' => $deadline->forOrder($order->expected_delivery_date, $order->order_status === 'in_progress'),
        ]);
    }
}
