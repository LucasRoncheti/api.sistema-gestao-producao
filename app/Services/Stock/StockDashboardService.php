<?php

namespace App\Services\Stock;

use App\Models\ProdutoVhsys;
use App\Models\StockMovement;
use App\Models\Supply;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class StockDashboardService
{
    public function build(): array
    {
        $supplies = Supply::query()
            ->with('category:id,name')
            ->get(['id', 'category_id', 'name', 'unit_measure', 'current_stock', 'minimum_stock', 'status']);

        $activeSupplies = $supplies->where('status', 'active');
        $products = ProdutoVhsys::query()->where('stock_type', 'product')
            ->get(['id', 'codigo', 'nome', 'preco_venda', 'preco_custo', 'unidade', 'estoque_informado', 'categoria', 'ativo', 'sincronizado_em']);
        $activeProducts = $products->where('ativo', true);
        $health = [
            'ok' => $activeSupplies->filter(fn (Supply $supply) => $this->healthStatus($supply) === 'ok')->count(),
            'low' => $activeSupplies->filter(fn (Supply $supply) => $this->healthStatus($supply) === 'low')->count(),
            'out' => $activeSupplies->filter(fn (Supply $supply) => $this->healthStatus($supply) === 'out')->count(),
        ];

        $recentMovements = StockMovement::query()
            ->with('user:id,name')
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
            'critical_supplies' => $this->criticalSupplies($activeSupplies),
            'most_moved_supplies' => $this->mostMovedSupplies(),
            'latest_movements' => $this->formatMovements($recentMovements),
        ];
    }

    private function healthStatus(Supply $supply): string
    {
        $stock = (float) $supply->current_stock;
        $minimum = (float) $supply->minimum_stock;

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
                return [
                    'name' => $name,
                    'total' => $items->count(),
                    'critical' => $items
                        ->where('status', 'active')
                        ->filter(fn (Supply $supply) => $this->healthStatus($supply) !== 'ok')
                        ->count(),
                ];
            })
            ->sortByDesc('total')
            ->take(8)
            ->values()
            ->all();
    }

    private function criticalSupplies(Collection $activeSupplies): array
    {
        return $activeSupplies
            ->filter(fn (Supply $supply) => $this->healthStatus($supply) !== 'ok')
            ->sortBy(function (Supply $supply) {
                $minimum = (float) $supply->minimum_stock;

                return $minimum > 0 ? (float) $supply->current_stock / $minimum : 0;
            })
            ->take(8)
            ->map(fn (Supply $supply) => [
                'id' => $supply->id,
                'name' => $supply->name,
                'category_name' => $supply->category?->name,
                'current_stock' => $supply->current_stock,
                'minimum_stock' => $supply->minimum_stock,
                'unit_measure' => $supply->unit_measure,
                'status' => $this->healthStatus($supply),
            ])
            ->values()
            ->all();
    }

    private function mostMovedSupplies(): array
    {
        $rows = StockMovement::query()
            ->selectRaw('item_id, COUNT(*) as movements_count')
            ->where('item_type', 'supply')
            ->where('created_at', '>=', now()->subDays(29)->startOfDay())
            ->groupBy('item_id')
            ->orderByDesc('movements_count')
            ->limit(6)
            ->get();
        $supplies = Supply::query()
            ->whereIn('id', $rows->pluck('item_id'))
            ->get(['id', 'name'])
            ->keyBy('id');

        return $rows->map(fn ($row) => [
            'id' => (int) $row->item_id,
            'name' => $supplies->get($row->item_id)?->name ?? 'Insumo removido',
            'movements_count' => (int) $row->movements_count,
        ])->all();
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
                'user_name' => $movement->user?->name,
            ];
        })->all();
    }
}
