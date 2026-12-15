<?php

namespace App\Services\Vhsys;

use App\Models\ProdutoVhsys;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ProdutosVhsysSyncService
{
    public function __construct(private readonly VhsysClient $client) {}

    /**
     * Sincroniza produtos usando id_vhsys como chave: atualiza existentes e insere novos.
     */
    public function sincronizar(): array
    {
        $this->liberarTempoDeExecucao();

        $produtos = $this->expandirProdutosVariados($this->client->listarProdutos());
        $agora = now();
        $inseridos = 0;
        $atualizados = 0;
        $ignorados = 0;

        DB::transaction(function () use ($produtos, $agora, &$inseridos, &$atualizados, &$ignorados) {
            foreach ($produtos as $produto) {
                if (! is_array($produto)) {
                    $ignorados++;

                    continue;
                }

                $payload = $this->mapearProduto($produto, $agora);

                if (! $payload) {
                    $ignorados++;

                    continue;
                }

                $registro = ProdutoVhsys::withTrashed()->where('id_vhsys', $payload['id_vhsys'])->first();

                if ($registro) {
                    $registro->update(collect($payload)->except('stock_type')->all());
                    $atualizados++;

                    continue;
                }

                ProdutoVhsys::query()->create($payload + ['stock_type' => 'product']);
                $inseridos++;
            }
        });

        return [
            'total_vhsys' => count($produtos),
            'inseridos' => $inseridos,
            'atualizados' => $atualizados,
            'ignorados' => $ignorados,
            'sincronizado_em' => $agora->toISOString(),
        ];
    }

    public function sincronizarProduto(ProdutoVhsys $registro): ProdutoVhsys
    {
        $agora = now();
        $payload = $this->mapearProduto($this->client->buscarProduto($registro->id_vhsys), $agora);

        if (! $payload || $payload['id_vhsys'] !== $registro->id_vhsys) {
            throw new \RuntimeException('Resposta invalida ao sincronizar o produto no VHSYS.');
        }

        $registro->update($payload);

        return $registro->fresh();
    }

    public function atualizarProduto(ProdutoVhsys $registro, array $payloadVhsys): ProdutoVhsys
    {
        $produtoVhsys = $this->client->atualizarProduto($registro->id_vhsys, $payloadVhsys);
        $payload = $this->mapearProduto($produtoVhsys, now());

        if (! $payload || $payload['id_vhsys'] !== $registro->id_vhsys) {
            throw new \RuntimeException('O VHSYS retornou dados incompletos depois da atualizacao.');
        }

        $registro->update($payload);

        return $registro->fresh();
    }

    public function criarProduto(array $payloadVhsys): ProdutoVhsys
    {
        $payload = $this->mapearProduto($this->client->criarProduto($payloadVhsys), now());
        if (! $payload) {
            throw new \RuntimeException('O VHSYS retornou dados incompletos depois da criação.');
        }

        return ProdutoVhsys::query()->create($payload + ['stock_type' => 'product']);
    }

    private function mapearProduto(array $produto, $agora): ?array
    {
        $idVhsys = $this->firstInt($produto, ['id_produto', 'id_registro', 'id', 'produto_id']);
        $nome = $this->firstString($produto, ['desc_produto', 'nome_produto', 'nome', 'descricao', 'produto']);

        if (! $idVhsys || $nome === null) {
            return null;
        }

        return [
            'id_vhsys' => $idVhsys,
            'codigo' => $this->firstString($produto, ['cod_produto', 'codigo', 'codigo_produto', 'referencia', 'sku']),
            'nome' => Str::limit($nome, 255, ''),
            'descricao' => $this->firstString($produto, ['obs_produto', 'descricao_produto', 'descricao', 'observacoes', 'obs']),
            'preco_venda' => $this->firstDecimal($produto, ['preco_produto', 'preco_venda', 'valor_produto', 'valor']),
            'preco_custo' => $this->firstDecimal($produto, ['valor_custo_produto', 'preco_custo', 'custo_produto', 'valor_custo']),
            'unidade' => $this->firstString($produto, ['unidade', 'unidade_produto', 'sigla_unidade']),
            'estoque_informado' => $this->firstDecimal($produto, [
                'estoque_produto',
                'estoque',
                'qtde_estoque',
                'saldo_estoque',
                'saldo_produto',
                'quantidade',
            ]),
            'categoria' => $this->firstString($produto, ['categoria', 'nome_categoria', 'categoria_produto']),
            'marca' => $this->firstString($produto, ['marca_produto', 'marca', 'nome_marca']),
            'ativo' => $this->resolveAtivo($produto),
            'dados_json' => $produto,
            'sincronizado_em' => $agora,
        ];
    }

    private function firstString(array $data, array $keys): ?string
    {
        foreach ($keys as $key) {
            if (isset($data[$key]) && trim((string) $data[$key]) !== '') {
                return trim((string) $data[$key]);
            }
        }

        return null;
    }

    private function firstInt(array $data, array $keys): ?int
    {
        foreach ($keys as $key) {
            if (isset($data[$key]) && is_numeric($data[$key])) {
                return (int) $data[$key];
            }
        }

        return null;
    }

    private function firstDecimal(array $data, array $keys): ?float
    {
        foreach ($keys as $key) {
            if (! isset($data[$key]) || trim((string) $data[$key]) === '') {
                continue;
            }

            $rawValue = trim((string) $data[$key]);
            $value = str_contains($rawValue, ',')
                ? str_replace(['.', ','], ['', '.'], $rawValue)
                : $rawValue;

            if (is_numeric($value)) {
                return (float) $value;
            }
        }

        return null;
    }

    private function resolveAtivo(array $produto): bool
    {
        $status = strtolower((string) ($produto['status_produto'] ?? $produto['status'] ?? $produto['situacao'] ?? $produto['ativo'] ?? ''));

        if (in_array($status, ['0', 'inativo', 'inactive', 'excluido', 'excluido(a)'], true)) {
            return false;
        }

        if (isset($produto['lixeira']) && (string) $produto['lixeira'] === '1') {
            return false;
        }

        return true;
    }

    private function expandirProdutosVariados(array $produtos): array
    {
        $expandidos = [];

        foreach ($produtos as $produto) {
            $expandidos[] = $produto;

            if (! is_array($produto) || empty($produto['variacoes']) || ! is_array($produto['variacoes'])) {
                continue;
            }

            foreach ($produto['variacoes'] as $variacao) {
                if (! is_array($variacao)) {
                    $expandidos[] = $variacao;

                    continue;
                }

                $expandidos[] = array_merge(
                    collect($produto)
                        ->except(['id_produto', 'id_registro', 'id', 'produto_id', 'variacoes', 'grades', 'imagens'])
                        ->all(),
                    $variacao
                );
            }
        }

        return $expandidos;
    }

    private function liberarTempoDeExecucao(): void
    {
        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }

        @ini_set('max_execution_time', '0');
    }
}
