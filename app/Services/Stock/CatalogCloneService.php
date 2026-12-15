<?php

namespace App\Services\Stock;

use App\Models\ProdutoVhsys;
use App\Models\Supply;
use App\Services\Vhsys\ProdutosVhsysSyncService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class CatalogCloneService
{
    public function __construct(private readonly ProdutosVhsysSyncService $productsSyncService) {}

    public function cloneSupply(Supply $source, string $name): Supply
    {
        return DB::transaction(function () use ($source, $name) {
            $source->load(['variations', 'manufacturingComponents']);

            $clone = $source->replicate();
            $clone->fill([
                'name' => $name,
                'current_stock' => 0,
                'stock_unit_quantity' => 0,
                'thumbnail_path' => $this->cloneStoredPath($source->thumbnail_path),
            ])->save();

            // O evento de criacao garante a variacao padrao em cadastros comuns.
            // Na copia ela e substituida pelo conjunto completo da origem.
            $clone->variations()->delete();
            $variationMap = [];
            foreach ($source->variations as $variation) {
                $variationClone = $variation->replicate();
                $variationClone->fill([
                    'supply_id' => $clone->id,
                    'current_stock' => 0,
                    'thumbnail_path' => $this->cloneStoredPath($variation->thumbnail_path),
                ])->save();
                $variationMap[$variation->id] = $variationClone->id;
            }

            foreach ($source->manufacturingComponents as $composition) {
                $sourceOutputVariationId = $composition->output_supply_variation_id
                    ?: $source->variations->firstWhere('is_default', true)?->id;
                if (! $sourceOutputVariationId || ! isset($variationMap[$sourceOutputVariationId])) {
                    throw new \LogicException('A composição original não possui uma variação de saída válida.');
                }
                $compositionClone = $composition->replicate();
                $compositionClone->fill([
                    'output_supply_id' => $clone->id,
                    'output_supply_variation_id' => $variationMap[$sourceOutputVariationId],
                ])->save();
            }

            return $clone->fresh(['category', 'subcategory', 'variations']);
        });
    }

    public function cloneProduct(ProdutoVhsys $source, string $name): ProdutoVhsys
    {
        $source->load(['variations.compositions']);
        $clone = $this->productsSyncService->criarProduto($this->productPayload($source, $name));

        return DB::transaction(function () use ($source, $clone) {
            $clone->variations()->delete();
            $variationMap = [];

            foreach ($source->variations as $variation) {
                $variationClone = $variation->replicate();
                $variationClone->fill([
                    'product_id' => $clone->id,
                    'current_stock' => 0,
                    'thumbnail_path' => $this->cloneStoredPath($variation->thumbnail_path),
                ])->save();
                $variationMap[$variation->id] = $variationClone;
            }

            foreach ($source->variations as $variation) {
                $variationClone = $variationMap[$variation->id];
                foreach ($variation->compositions as $composition) {
                    $compositionClone = $composition->replicate();
                    $compositionClone->fill([
                        'product_id' => $clone->id,
                        'product_variation_id' => $variationClone->id,
                    ])->save();
                }
            }

            $clone->update(['estoque_informado' => 0, 'thumbnail_path' => $this->cloneStoredPath($source->thumbnail_path)]);

            return $clone->fresh(['variations']);
        });
    }

    private function productPayload(ProdutoVhsys $source, string $name): array
    {
        $data = $source->dados_json ?? [];
        $photo = data_get($data, 'foto_produto');

        return array_filter([
            'desc_produto' => $name,
            // O codigo do produto nao e repetido para evitar conflito no VHSYS.
            'cod_produto' => null,
            'marca_produto' => $source->marca,
            'unidade_produto' => $source->unidade ?: 'UN',
            'estoque_produto' => 0,
            'minimo_produto' => data_get($data, 'minimo_produto', 0),
            'maximo_produto' => data_get($data, 'maximo_produto'),
            'valor_produto' => $source->preco_venda,
            'valor_custo_produto' => $source->preco_custo,
            'descricao_produto' => $source->descricao,
            'tipo_produto' => data_get($data, 'tipo_produto', 'Produto'),
            'status_produto' => $source->ativo ? 'Ativo' : 'Inativo',
            'foto_produto' => is_string($photo) ? $photo : null,
        ], fn ($value) => $value !== null && $value !== '');
    }

    private function cloneStoredPath(?string $sourcePath): ?string
    {
        if (! $sourcePath || ! Storage::disk('public')->exists($sourcePath)) {
            return null;
        }

        $directory = pathinfo($sourcePath, PATHINFO_DIRNAME);
        $extension = pathinfo($sourcePath, PATHINFO_EXTENSION);
        $fileName = (string) Str::uuid().($extension !== '' ? '.'.$extension : '');
        $targetPath = ($directory === '.' ? '' : $directory.'/').$fileName;

        return Storage::disk('public')->copy($sourcePath, $targetPath) ? $targetPath : null;
    }
}
