<?php
namespace App\Services\Orders;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use App\Models\Orders;

class OrdersService
{
    public function fetchExternalOrders(): ?array
    {
        /** @var Response $response */
        $response = Http::withHeaders([
            'access-token' => config('services.external.access_token'),
            'secret-access-token' => config('services.external.secret_token'),
        ])->get(config('services.external.api_url') . '/pedidos?order=data_pedido&sort=desc');

        return $response->successful()
            ? $response->json()
            : null;
    }

    public function fetchExternalOrdersItens(string|int $order_id): ?array
    {
        /** @var Response $response */
        $response = Http::withHeaders([
            'access-token' => config('services.external.access_token'),
            'secret-access-token' => config('services.external.secret_token'),
        ])->get(config('services.external.api_url') . '/pedidos/' . $order_id . '/produtos');

        return $response->successful()
            ? $response->json()
            : null;
    }

     public function getLatestOrderIdInDatabase(): int{
        $latestOrder = Orders::orderBy('order_sequence', 'desc')->first();
        return $latestOrder ? (int)$latestOrder->order_sequence : 0;
    }

}
