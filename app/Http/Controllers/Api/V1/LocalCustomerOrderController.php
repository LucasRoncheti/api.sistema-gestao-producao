<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreLocalCustomerOrderRequest;
use App\Services\Orders\LocalCustomerOrderService;
use App\Services\Vhsys\VhsysClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LocalCustomerOrderController extends Controller
{
    public function clients(Request $request, VhsysClient $client): JsonResponse
    {
        $data = $request->validate(['search' => ['required', 'string', 'min:2', 'max:120'], 'page' => ['sometimes', 'integer', 'min:1', 'max:500']]);

        return response()->json(['status' => 'success', ...$client->listarClientes($data['search'], $data['page'] ?? 1)]);
    }

    public function store(StoreLocalCustomerOrderRequest $request, LocalCustomerOrderService $service): JsonResponse
    {
        $order = $service->create($request->validated(), $request->user());

        return response()->json(['status' => 'success', 'data' => ['order_id' => $order->order_id], 'message' => 'Pedido criado.'], 201);
    }
}
