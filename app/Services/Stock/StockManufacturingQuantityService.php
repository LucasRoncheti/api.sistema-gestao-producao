<?php

namespace App\Services\Stock;

use App\Models\Products;

class StockManufacturingQuantityService
{
    public function supplyQuantities(array $supplyIds): array
    {
        $ids = collect($supplyIds)->map(fn ($id) => (int) $id)->filter()->unique()->values();
        if ($ids->isEmpty()) {
            return [];
        }

        $quantities = [];
        $this->activeStockItems()
            ->whereIn('external_additional_info->output_supply_id', $ids->all())
            ->get(['product_quantity', 'external_additional_info'])
            ->each(function (Products $item) use (&$quantities) {
                $supplyId = (int) data_get($item->external_additional_info, 'output_supply_id');
                $quantities[$supplyId] = ($quantities[$supplyId] ?? 0) + (float) $item->product_quantity;
            });

        return $quantities;
    }

    public function supplyVariationQuantities(array $variationIds): array
    {
        $ids = collect($variationIds)->map(fn ($id) => (int) $id)->filter()->unique()->values();
        if ($ids->isEmpty()) {
            return [];
        }

        $quantities = [];
        $this->activeStockItems()
            ->whereIn('external_additional_info->output_supply_variation_id', $ids->all())
            ->get(['product_quantity', 'external_additional_info'])
            ->each(function (Products $item) use (&$quantities) {
                $variationId = (int) data_get($item->external_additional_info, 'output_supply_variation_id');
                $quantities[$variationId] = ($quantities[$variationId] ?? 0) + (float) $item->product_quantity;
            });

        return $quantities;
    }

    public function productQuantities(array $productIds): array
    {
        $ids = collect($productIds)->map(fn ($id) => (int) $id)->filter()->unique()->values();
        if ($ids->isEmpty()) {
            return [];
        }

        $quantities = [];
        $this->activeStockItems()
            ->where(function ($query) use ($ids) {
                $query->whereIn('external_product_id', $ids->all())
                    ->orWhereIn('external_additional_info->stock_product_id', $ids->all());
            })
            ->get(['external_product_id', 'product_quantity', 'external_additional_info'])
            ->each(function (Products $item) use (&$quantities) {
                $productId = (int) (data_get($item->external_additional_info, 'stock_product_id') ?: $item->external_product_id);
                $quantities[$productId] = ($quantities[$productId] ?? 0) + (float) $item->product_quantity;
            });

        return $quantities;
    }

    public function activeQuantities(): array
    {
        $supplyQuantities = [];
        $productQuantities = [];

        Products::query()
            ->where('product_status', 'in_progress')
            ->whereHas('order', fn ($query) => $query->where('order_type', 'stock'))
            ->get(['external_product_id', 'product_quantity', 'external_additional_info'])
            ->each(function (Products $item) use (&$supplyQuantities, &$productQuantities) {
                $quantity = (float) $item->product_quantity;
                $additionalInfo = $item->external_additional_info ?? [];
                $supplyId = isset($additionalInfo['output_supply_id']) ? (int) $additionalInfo['output_supply_id'] : 0;
                $productId = isset($additionalInfo['stock_product_id'])
                    ? (int) $additionalInfo['stock_product_id']
                    : (int) ($item->external_product_id ?? 0);

                if ($supplyId > 0) {
                    $supplyQuantities[$supplyId] = ($supplyQuantities[$supplyId] ?? 0) + $quantity;
                }

                if ($productId > 0) {
                    $productQuantities[$productId] = ($productQuantities[$productId] ?? 0) + $quantity;
                }
            });

        return [
            'supplies' => $supplyQuantities,
            'products' => $productQuantities,
        ];
    }

    private function activeStockItems()
    {
        return Products::query()
            ->where('product_status', 'in_progress')
            ->whereHas('order', fn ($query) => $query->where('order_type', 'stock'));
    }
}
