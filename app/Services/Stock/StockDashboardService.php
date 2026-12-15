<?php

namespace App\Services\Stock;

use App\Models\ProdutoVhsys;
use App\Models\StockMovement;
use App\Models\Supply;
use App\Models\SupplyVariation;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class StockDashboardService
{
    public function build(): array
    {
        $supplies = Supply::query()
            ->with(['category:id,name', 'variations'])
            ->get(['id', 'category_id', 'name', 'unit_measure', 'current_stock', 'minimum_stock', 'status']);

        $activeSupplies = $supplies->where('status', 'active');
        $activeSuppliesById = $activeSupplies->keyBy('id');
        $variations = $supplies->flatMap(fn (Supply $supply) => $supply->variations);
        $activeVariations = $activeSupplies
            ->flatMap(fn (Supply $supply) => $supply->variations->where('status', 'active'));
        $products = ProdutoVhsys::query()->where('stock_type', 'product')
            ->get(['id', 'codigo', 'nome', 'preco_venda', 'preco_custo', 'unidade', 'estoque_informado', 'categoria', 'ativo', 'sincronizado_em']);
        $activeProducts = $products->where('ativo', true);
        $health = [
            'ok' => $activeVariations->filter(fn (SupplyVariation $variation) => $this->healthStatus($variation) === 'ok')->count(),
            'low' => $activeVariations->filter(fn (SupplyVariation $variation) => $this->healthStatus($variation) === 'low')->count(),
            'out' => $activeVariations->filter(fn (SupplyVariation $variation) => $this->healthStatus($variation) === 'out')->count(),
        ];

        $recentMovements = StockMovement::query()
            ->with(['user:id,name', 'supplyVariation:id,name'])
            ->where('item_type', 'supply')
            ->latest()
            ->limit(8)
            ->get();

        $movementPeriodStart = now()->subDays(13)->startOfDay();
        $periodMovements = StockMovement::query()
            ->where('item_type', 'supply')
            ->where('created_at', '>=', $movementPeriodStart)
            ->get(['id', 'item_type', 'item_id', 'movement_type', 'created_at']);

        return [
            'total_products' => ProdutoVhsys::query()->where('stock_type', 'product')->count(),
            'active_products' => $activeProducts->count(),
            'inactive_products' => $products->where('ativo', false)->count(),
            'total_supplies' => $supplies->count(),
            'active_supplies' => $activeSupplies->count(),
            'inactive_supplies' => $supplies->where('status', 'inactive')->count(),
            'total_supply_variations' => $variations->count(),
            'active_supply_variations' => $activeVariations->count(),
            'inactive_supply_variations' => $variations->count() - $activeVariations->count(),
            'products_low_stock' => ProdutoVhsys::query()->where('stock_type', 'product')
                ->whereNotNull('estoque_informado')
                ->where('estoque_informado', '>', 0)
                ->where('estoque_informado', '<=', 5)
                ->count(),
            'product_health' => [
                'ok' => $activeProducts->filter(fn (ProdutoVhsys $product) => $this->productHealthStatus($product) === 'ok')->count(),
                'low' => $activeProducts->filter(fn (ProdutoVhsys $product) => $this->productHealthStatus($product) === 'low')->count(),
                'out' => $activeProducts->filter(fn (ProdutoVhsys $product) => $this->productHealthStatus($product) === 'out')->count(),
            ],
            'product_inventory_cost_value' => round($activeProducts->sum(
                fn (ProdutoVhsys $product) => max(0, (float) $product->estoque_informado) * max(0, (float) $product->preco_custo)
            ), 2),
            'product_inventory_sale_value' => round($activeProducts->sum(
                fn (ProdutoVhsys $product) => max(0, (float) $product->estoque_informado) * max(0, (float) $product->preco_venda)
            ), 2),
            'products_without_cost' => $activeProducts->filter(fn (ProdutoVhsys $product) => (float) $product->preco_custo <= 0)->count(),
            'products_without_stock_information' => $activeProducts->whereNull('estoque_informado')->count(),
            'products_last_synced_at' => $products->max('sincronizado_em')?->toISOString(),
            'product_category_distribution' => $this->productCategoryDistribution($products),
            'critical_products' => $this->criticalProducts($activeProducts),
            'most_moved_products' => $this->mostMovedProducts(),
            'supplies_low_stock' => $health['low'],
            'items_without_stock' => ProdutoVhsys::query()->where('stock_type', 'product')
                ->where(fn ($query) => $query->whereNull('estoque_informado')->orWhere('estoque_informado', '<=', 0))
                ->count() + $health['out'],
            'movements_last_30_days' => StockMovement::query()
                ->where('item_type', 'supply')
                ->where('created_at', '>=', now()->subDays(29)->startOfDay())
                ->count(),
            'stock_health' => $health,
            'movement_trend' => $this->movementTrend($periodMovements, $movementPeriodStart),
            'category_distribution' => $this->categoryDistribution($supplies),
            'critical_supplies' => $this->criticalSupplies($activeVariations, $activeSuppliesById, 8),
            'attention_supplies' => $this->criticalSupplies($activeVariations, $activeSuppliesById),
            'most_moved_supplies' => $this->mostMovedSupplies(),
            'latest_movements' => $this->formatMovements($recentMovements),
        ];
    }

    private function healthStatus(SupplyVariation $variation): string
    {
        $stock = (float) $variation->current_stock;
        $minimum = (float) $variation->minimum_stock;

        if ($stock <= 0) {
            return 'out';
        }

        if ($minimum > 0 && $stock <= $minimum) {
            return 'low';
        }

        return 'ok';
    }

    private function productHealthStatus(ProdutoVhsys $product): string
    {
        $stock = (float) $product->estoque_informado;

        if ($stock <= 0) {
            return 'out';
        }

        if ($stock <= 5) {
            return 'low';
        }

        return 'ok';
    }

    private function movementTrend(Collection $movements, Carbon $start): array
    {
        $byDay = $movements->groupBy(fn (StockMovement $movement) => $movement->created_at->toDateString());

        return collect(range(0, 13))->map(function (int $offset) use ($byDay, $start) {
            $date = $start->copy()->addDays($offset);
            $items = $byDay->get($date->toDateString(), collect());

            return [
                'date' => $date->toDateString(),
                'entries' => $items->whereIn('movement_type', ['entry', 'manufacturing_output'])->count(),
                'exits' => $items->whereIn('movement_type', ['exit', 'production_consumption', 'manufacturing_input'])->count(),
                'adjustments' => $items->whereIn('movement_type', ['adjustment', 'correction'])->count(),
            ];
        })->all();
    }

    private function categoryDistribution(Collection $supplies): array
    {
        return $supplies
            ->groupBy(fn (Supply $supply) => $supply->category?->name ?? 'Sem categoria')
            ->map(function (Collection $items, string $name) {
                $variations = $items->flatMap(fn (Supply $supply) => $supply->variations);
                $activeVariations = $items
                    ->where('status', 'active')
                    ->flatMap(fn (Supply $supply) => $supply->variations->where('status', 'active'));

                return [
                    'name' => $name,
                    'total' => $variations->count(),
                    'critical' => $activeVariations
                        ->filter(fn (SupplyVariation $variation) => $this->healthStatus($variation) !== 'ok')
                        ->count(),
                ];
            })
            ->sortByDesc('total')
            ->take(8)
            ->values()
            ->all();
    }

    private function criticalSupplies(Collection $activeVariations, Collection $supplies, ?int $limit = null): array
    {
        $critical = $activeVariations
            ->filter(fn (SupplyVariation $variation) => $this->healthStatus($variation) !== 'ok')
            ->sortBy(function (SupplyVariation $variation) {
                $minimum = (float) $variation->minimum_stock;

                return $minimum > 0 ? (float) $variation->current_stock / $minimum : 0;
            })
            ->map(function (SupplyVariation $variation) use ($supplies) {
                $supply = $supplies->get($variation->supply_id);

                return [
                    'id' => $variation->supply_id,
                    'supply_id' => $variation->supply_id,
                    'variation_id' => $variation->id,
                    'name' => $supply?->name ?? 'Insumo removido',
                    'variation_name' => $variation->name,
                    'category_name' => $supply?->category?->name,
                    'current_stock' => $variation->current_stock,
                    'minimum_stock' => $variation->minimum_stock,
                    'unit_measure' => $variation->unit_measure,
                    'status' => $this->healthStatus($variation),
                ];
            })
            ->values();

        return ($limit === null ? $critical : $critical->take($limit))->all();
    }

    private function mostMovedSupplies(): array
    {
        $rows = StockMovement::query()
            ->selectRaw('item_id, supply_variation_id, COUNT(*) as movements_count')
            ->where('item_type', 'supply')
            ->where('created_at', '>=', now()->subDays(29)->startOfDay())
            ->groupBy('item_id', 'supply_variation_id')
            ->get();
        $supplies = Supply::query()
            ->with('variations:id,supply_id,name,is_default')
            ->whereIn('id', $rows->pluck('item_id'))
            ->get(['id', 'name'])
            ->keyBy('id');

        return $rows
            ->map(function ($row) use ($supplies) {
                $supply = $supplies->get($row->item_id);
                $variation = $row->supply_variation_id
                    ? $supply?->variations->firstWhere('id', (int) $row->supply_variation_id)
                    : $supply?->variations->firstWhere('is_default', true);
                $variationId = $variation?->id;

                return [
                    'key' => $row->item_id.':'.($variationId ?? 'legacy'),
                    'id' => (int) $row->item_id,
                    'supply_id' => (int) $row->item_id,
                    'variation_id' => $variationId,
                    'name' => $supply?->name ?? 'Insumo removido',
                    'variation_name' => $variation?->name ?? 'Movimentação legada',
                    'movements_count' => (int) $row->movements_count,
                ];
            })
            ->groupBy('key')
            ->map(function (Collection $items) {
                $first = $items->first();
                unset($first['key']);
                $first['movements_count'] = $items->sum('movements_count');

                return $first;
            })
            ->sortByDesc('movements_count')
            ->take(6)
            ->values()
            ->all();
    }

    private function productCategoryDistribution(Collection $products): array
    {
        return $products
            ->groupBy(fn (ProdutoVhsys $product) => trim((string) $product->categoria) ?: 'Sem categoria')
            ->map(function (Collection $items, string $name) {
                $active = $items->where('ativo', true);

                return [
                    'name' => $name,
                    'total' => $items->count(),
                    'critical' => $active
                        ->filter(fn (ProdutoVhsys $product) => $this->productHealthStatus($product) !== 'ok')
                        ->count(),
                    'cost_value' => round($active->sum(
                        fn (ProdutoVhsys $product) => max(0, (float) $product->estoque_informado) * max(0, (float) $product->preco_custo)
                    ), 2),
                ];
            })
            ->sortByDesc('total')
            ->take(8)
            ->values()
            ->all();
    }

    private function criticalProducts(Collection $activeProducts): array
    {
        return $activeProducts
            ->filter(fn (ProdutoVhsys $product) => $this->productHealthStatus($product) !== 'ok')
            ->sortBy(fn (ProdutoVhsys $product) => [(float) $product->estoque_informado, $product->nome])
            ->take(10)
            ->map(fn (ProdutoVhsys $product) => [
                'id' => $product->id,
                'code' => $product->codigo,
                'name' => $product->nome,
                'category_name' => $product->categoria,
                'stock' => $product->estoque_informado,
                'unit' => $product->unidade,
                'cost_price' => $product->preco_custo,
                'sale_price' => $product->preco_venda,
                'status' => $this->productHealthStatus($product),
            ])
            ->values()
            ->all();
    }

    private function mostMovedProducts(): array
    {
        $rows = StockMovement::query()
            ->selectRaw('item_id, COUNT(*) as movements_count')
            ->where('item_type', 'product')
            ->where('created_at', '>=', now()->subDays(29)->startOfDay())
            ->groupBy('item_id')
            ->orderByDesc('movements_count')
            ->limit(6)
            ->get();
        $products = ProdutoVhsys::query()->where('stock_type', 'product')
            ->whereIn('id', $rows->pluck('item_id'))
            ->get(['id', 'nome'])
            ->keyBy('id');

        return $rows->map(fn ($row) => [
            'id' => (int) $row->item_id,
            'name' => $products->get($row->item_id)?->nome ?? 'Produto removido',
            'movements_count' => (int) $row->movements_count,
        ])->all();
    }

    private function formatMovements(Collection $movements): array
    {
        $supplyIds = $movements->where('item_type', 'supply')->pluck('item_id');
        $productIds = $movements->where('item_type', 'product')->pluck('item_id');
        $supplies = Supply::query()->whereIn('id', $supplyIds)->pluck('name', 'id');
        $products = ProdutoVhsys::query()->where('stock_type', 'product')->whereIn('id', $productIds)->get(['id', 'nome', 'codigo'])->keyBy('id');

        return $movements->map(function (StockMovement $movement) use ($products, $supplies) {
            $product = $products->get($movement->item_id);

            return [
                ...$movement->toArray(),
                'item_name' => $movement->item_type === 'product'
                    ? ($product?->nome ?? 'Produto removido')
                    : ($supplies->get($movement->item_id) ?? 'Insumo removido'),
                'item_code' => $movement->item_type === 'product' ? $product?->codigo : null,
                'variation_name' => $movement->item_type === 'supply'
                    ? $movement->supplyVariation?->name
                    : $movement->productVariation?->name,
                'user_name' => $movement->user?->name,
            ];
        })->all();
    }
}
