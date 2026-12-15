<?php
namespace App\Services\Orders;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use App\Models\Orders;

class OrdersService
{
    private function externalHeaders(): array
    {
        return array_filter([
            'access-token' => config('services.external.access_token'),
            'secret-access-token' => config('services.external.secret_token'),
            'partner-token' => config('services.external.partner_token'),
            'Cache-Control' => 'no-cache',
            'User-Agent' => 'LineaProducao/1.0',
            'Content-Type' => 'application/json',
        ], fn ($value) => ! is_null($value) && $value !== '');
    }

    public function fetchExternalOrders(): ?array
    {
        /** @var Response $response */
        $response = Http::withHeaders($this->externalHeaders())
            ->timeout(10)
            ->get(config('services.external.api_url') . '/pedidos?order=data_pedido&sort=desc');

        return $response->successful()
            ? $response->json()
            : null;
    }

    public function fetchExternalOrdersItens(string|int $order_id): ?array
    {
        /** @var Response $response */
        $response = Http::withHeaders($this->externalHeaders())
            ->timeout(10)
            ->get(config('services.external.api_url') . '/pedidos/' . $order_id . '/produtos');

        return $response->successful()
            ? $response->json()
            : null;
    }

    public function fetchExternalOrder(string|int $order_id): ?array
    {
        /** @var Response $response */
        $response = Http::withHeaders($this->externalHeaders())
            ->timeout(10)
            ->get(config('services.external.api_url') . '/pedidos/' . $order_id);

        return $response->successful()
            ? $response->json()
            : null;
    }

    public function fetchExternalProduct(string|int $product_id): ?array
    {
        /** @var Response $response */
        $response = Http::withHeaders($this->externalHeaders())
            ->timeout(10)
            ->get(config('services.external.api_url') . '/produtos/' . $product_id);

        return $response->successful()
            ? $response->json()
            : null;
    }

    public function fetchExternalClient(string|int $client_id): ?array
    {
        $baseUrl = trim((string) config('services.external.api_url'));

        if ($baseUrl === '') {
            return null;
        }

        try {
            /** @var Response $response */
            $response = Http::withHeaders($this->externalHeaders())
                ->timeout(10)
                ->get($baseUrl . '/clientes/' . $client_id);

            if ($response->successful()) {
                return $response->json();
            }

            /** @var Response $listResponse */
            $listResponse = Http::withHeaders($this->externalHeaders())
                ->timeout(10)
                ->get($baseUrl . '/clientes', [
                    'id_cliente' => $client_id,
                    'limit' => 1,
                ]);

            return $listResponse->successful()
                ? $listResponse->json()
                : null;
        } catch (\Throwable) {
            return null;
        }
    }

     public function getLatestOrderIdInDatabase(): int{
        $latestOrder = Orders::orderBy('order_sequence', 'desc')->first();
        return $latestOrder ? (int)$latestOrder->order_sequence : 0;
    }

}
