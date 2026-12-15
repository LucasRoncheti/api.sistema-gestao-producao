<?php

namespace App\Services\Stock;

use App\Models\Orders;
use App\Models\Products;
use App\Models\ProductVariation;
use Illuminate\Support\Collection;

class RefurbishmentService
{
    public function configure(Products $product, bool $enabled, ?array $selections): void
    {
        $selections = $enabled ? $selections : null;
        abort_if($enabled && $selections === null, 422, 'Selecione os insumos da reforma ou confirme que não haverá troca de insumos.');
        if ($enabled) {
            $allocations = $product->variationAllocations()->get();
            $ids = array_column($selections, 'product_variation_id');
            abort_unless(count($ids) === count(array_unique($ids)) && $allocations->pluck('product_variation_id')->sort()->values()->all() === collect($ids)->map(fn ($id) => (int) $id)->sort()->values()->all(), 422, 'Configure a reforma para cada variação que será produzida.');
            foreach ($selections as $selection) {
                $variation = ProductVariation::query()->findOrFail($selection['product_variation_id']);
                $chosen = array_map('intval', $selection['supply_variation_ids']);
                $valid = $variation->compositions()->pluck('supply_variation_id')->map(fn ($id) => (int) $id)->all();
                abort_if(count($chosen) !== count(array_unique($chosen)) || array_diff($chosen, $valid) !== [], 422, 'Um insumo escolhido não pertence à composição da variação da reforma.');
            }
        }
        if ($product->stockReservations()->exists()) {
            abort_unless($product->is_refurbishment === $enabled && $product->refurbishment_supply_selections === $selections, 422, 'Este item já possui reservas. A seleção da reforma não pode ser alterada.');
        }
        $product->update(['is_refurbishment' => $enabled, 'refurbishment_supply_selections' => $selections]);
    }

    public function configureOrder(Orders $order, array $items): void
    {
        foreach ($items as $item) {
            $product = $order->products()->where('product_status', 'pending')->lockForUpdate()->find($item['product_id']);
            abort_unless($product, 422, 'O item de reforma deve estar pendente e pertencer ao pedido.');
            $this->configure($product, (bool) $item['is_refurbishment'], $item['selections'] ?? null);
        }
    }

    public function compositions(Products $product, int $variationId, Collection $compositions, bool $strict = false): Collection
    {
        if (! $product->is_refurbishment) {
            return $compositions;
        }
        $selection = collect($product->refurbishment_supply_selections ?? [])->firstWhere('product_variation_id', $variationId);
        if (! $selection) {
            abort_if($strict, 422, 'Confirme os insumos da reforma antes de iniciar a produção.');

            return collect();
        }
        $chosen = array_map('intval', $selection['supply_variation_ids']);
        abort_if($strict && array_diff($chosen, $compositions->pluck('supply_variation_id')->map(fn ($id) => (int) $id)->all()) !== [], 422, 'A composição mudou. Revise os insumos escolhidos para a reforma.');

        return $compositions->filter(fn ($item) => in_array((int) $item->supply_variation_id, $chosen, true));
    }
}
