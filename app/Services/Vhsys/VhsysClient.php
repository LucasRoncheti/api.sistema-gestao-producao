<?php

namespace App\Services\Vhsys;

use Illuminate\Support\Facades\Http;
use RuntimeException;

class VhsysClient
{
    private int $timeoutSeconds = 20;

    /**
     * Monta os headers no backend para evitar exposicao dos tokens no front-end.
     */
    private function headers(): array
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

    /**
     * Lista produtos do VHSYS usando limit/offset conforme a API publica.
     */
    public function listarProdutos(int $limit = 250, int $maxPages = 100): array
    {
        $baseUrl = rtrim((string) config('services.external.api_url'), '/');
        $headers = $this->headers();

        if ($baseUrl === '') {
            throw new RuntimeException('URL_API_EXTERNAL nao configurada.');
        }

        if (empty($headers['access-token']) || empty($headers['secret-access-token'])) {
            throw new RuntimeException('Tokens do VHSYS nao configurados.');
        }

        $produtos = [];
        $idsSincronizados = [];
        $totalEsperado = null;
        $offset = 0;

        for ($page = 0; $page < $maxPages; $page++) {
            $response = Http::withHeaders($headers)
                ->timeout($this->timeoutSeconds)
                ->get($baseUrl . '/produtos', [
                    'limit' => $limit,
                    'offset' => $offset,
                ]);

            if (! $response->successful()) {
                throw new RuntimeException('Erro ao listar produtos no VHSYS. HTTP ' . $response->status());
            }

            $json = $response->json();
            $items = $this->extractItems($json);
            $totalEsperado ??= $this->extractTotal($json);
            $itensRecebidos = count($items);

            if (empty($items)) {
                break;
            }

            $novosNaPagina = 0;
            foreach ($items as $item) {
                if (! is_array($item)) {
                    $produtos[] = $item;
                    $novosNaPagina++;
                    continue;
                }

                $idProduto = $this->extractProdutoId($item);
                if ($idProduto !== null && isset($idsSincronizados[$idProduto])) {
                    continue;
                }

                if ($idProduto !== null) {
                    $idsSincronizados[$idProduto] = true;
                }

                $produtos[] = $item;
                $novosNaPagina++;
            }

            if ($novosNaPagina === 0) {
                break;
            }

            if ($totalEsperado !== null && count($produtos) >= $totalEsperado) {
                break;
            }

            $offset += $itensRecebidos;

            if ($totalEsperado === null && $itensRecebidos < $limit) {
                break;
            }
        }

        return $produtos;
    }

    public function buscarProduto(int $idVhsys): array
    {
        $baseUrl = rtrim((string) config('services.external.api_url'), '/');
        $response = Http::withHeaders($this->headers())
            ->timeout($this->timeoutSeconds)
            ->get($baseUrl . '/produtos/' . $idVhsys);

        if ($response->status() === 404) {
            throw new RuntimeException('Produto nao encontrado no VHSYS.');
        }

        if (! $response->successful()) {
            throw new RuntimeException('Erro ao buscar produto no VHSYS. HTTP ' . $response->status());
        }

        $items = $this->extractItems($response->json());
        $produto = $items[0] ?? null;

        if (! is_array($produto)) {
            throw new RuntimeException('Resposta incompleta ao buscar produto no VHSYS.');
        }

        return $produto;
    }

    public function atualizarProduto(int $idVhsys, array $payload): array
    {
        $baseUrl = rtrim((string) config('services.external.api_url'), '/');
        $response = Http::withHeaders($this->headers())
            ->timeout($this->timeoutSeconds)
            ->put($baseUrl . '/produtos/' . $idVhsys, $payload);

        if (! $response->successful()) {
            throw new RuntimeException('O VHSYS recusou a atualizacao do produto. HTTP ' . $response->status());
        }

        $items = $this->extractItems($response->json());
        $produto = $items[0] ?? null;

        // Algumas contas retornam somente o status no PUT; a leitura posterior
        // confirma o estado efetivamente persistido no sistema principal.
        return is_array($produto) ? $produto : $this->buscarProduto($idVhsys);
    }

    public function criarProduto(array $payload): array
    {
        $baseUrl = rtrim((string) config('services.external.api_url'), '/');
        $response = Http::withHeaders($this->headers())->timeout($this->timeoutSeconds)->post($baseUrl . '/produtos', $payload);
        if (! $response->successful()) throw new RuntimeException('O VHSYS recusou a criação do produto. HTTP ' . $response->status());
        $produto = $this->extractItems($response->json())[0] ?? null;
        if (! is_array($produto)) throw new RuntimeException('Resposta incompleta ao criar produto no VHSYS.');
        return $produto;
    }

    private function extractItems(mixed $json): array
    {
        if (! is_array($json)) {
            return [];
        }

        if (isset($json['data']) && is_array($json['data'])) {
            return array_is_list($json['data']) ? $json['data'] : [$json['data']];
        }

        return array_is_list($json) ? $json : [];
    }

    private function extractTotal(mixed $json): ?int
    {
        if (! is_array($json) || ! isset($json['paging']) || ! is_array($json['paging'])) {
            return null;
        }

        $total = isset($json['paging']['total']) && is_numeric($json['paging']['total'])
            ? (int) $json['paging']['total']
            : null;
        $totalCount = isset($json['paging']['total_count']) && is_numeric($json['paging']['total_count'])
            ? (int) $json['paging']['total_count']
            : null;

        if ($total !== null && ($totalCount === null || $total >= $totalCount)) {
            return $total;
        }

        if ($totalCount !== null) {
            return $totalCount;
        }

        foreach (['total_registros', 'records_total'] as $key) {
            if (isset($json['paging'][$key]) && is_numeric($json['paging'][$key])) return (int) $json['paging'][$key];
        }

        return null;
    }

    private function extractProdutoId(array $produto): ?int
    {
        foreach (['id_produto', 'id_registro', 'id', 'produto_id'] as $key) {
            if (isset($produto[$key]) && is_numeric($produto[$key])) {
                return (int) $produto[$key];
            }
        }

        return null;
    }
}
