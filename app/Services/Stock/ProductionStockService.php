<?php

namespace App\Services\Stock;

use App\Models\Orders;
use App\Models\ProductionProductVariation;
use App\Models\Products;
use App\Models\ProductVariation;
use App\Models\ProdutoVhsys;
use App\Models\StockMovement;
use App\Models\StockReservation;
use App\Models\Supply;
use App\Models\SupplyVariation;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class ProductionStockService
{
    public function assignOrderVariations(Orders $order, array $items): void
    {
        $products = Products::query()->where('order_id', $order->order_id)->where('product_status', 'pending')->get()->keyBy('id');
        foreach ($items as $item) {
            $product = $products->get((int) $item['product_id']);
            if (! $product) {
                throw ValidationException::withMessages(['variation_allocations' => 'Um item informado não pertence ao pedido ou não está pendente.']);
            }
            $catalog = ProdutoVhsys::query()->where('id_vhsys', $product->external_product_id)->firstOrFail();
            $allocations = collect($item['allocations']);
            if ($allocations->pluck('product_variation_id')->unique()->count() !== $allocations->count()) {
                throw ValidationException::withMessages(['variation_allocations' => "NÃ£o repita a mesma variaÃ§Ã£o em {$product->product_description}."]);
            }
            if ($allocations->contains(fn ($allocation) => (float) $allocation['quantity'] <= 0 || (float) $allocation['quantity'] > (float) $product->product_quantity)) {
                throw ValidationException::withMessages(['variation_allocations' => "Cada quantidade de variaÃ§Ã£o de {$product->product_description} deve ser maior que zero e nÃ£o pode ultrapassar {$product->product_quantity}."]);
            }
            $total = $allocations->sum(fn ($allocation) => (float) $allocation['quantity']);
            if (abs($total - (float) $product->product_quantity) > 0.0001) {
                throw ValidationException::withMessages(['variation_allocations' => "A soma das variações de {$product->product_description} deve ser {$product->product_quantity}."]);
            }
            $variationIds = $allocations->pluck('product_variation_id');
            if (ProductVariation::query()->where('product_id', $catalog->id)->where('status', 'active')->whereIn('id', $variationIds)->count() !== $variationIds->unique()->count()) {
                throw ValidationException::withMessages(['variation_allocations' => "Há uma variação inválida em {$product->product_description}."]);
            }
            $product->variationAllocations()->delete();
            foreach ($item['allocations'] as $allocation) {
                $product->variationAllocations()->create($allocation);
            }
        }
    }

    public function assessOrder(Orders $order): array
    {
        $products = Products::query()
            ->where('order_id', $order->order_id)
            ->where('product_status', 'pending')
            ->get();

        return $this->assessProducts($products);
    }

    private function assessProducts(
        Collection $products,
        ?Collection $catalogProducts = null,
        ?Collection $outputSupplies = null
    ): array {
        $reservedBySupply = StockReservation::query()
            ->where('status', 'active')
            ->whereNotIn('production_product_id', $products->pluck('id')->all())
            ->selectRaw('supply_variation_id, SUM(quantity) as total')
            ->groupBy('supply_variation_id')
            ->pluck('total', 'supply_variation_id');

        $projectedReservations = [];
        $warnings = [];
        $items = [];
        $catalogProducts ??= $this->catalogProductsFor($products);
        $outputSupplies ??= $this->outputSuppliesFor($products);

        foreach ($products as $product) {
            $assessment = $this->assessProduct(
                $product,
                $catalogProducts->get((int) $product->external_product_id),
                $outputSupplies->get((int) data_get($product->external_additional_info, 'output_supply_id')),
                $reservedBySupply,
                $projectedReservations
            );
            $items[] = $assessment;
            array_push($warnings, ...$assessment['warnings']);
        }

        return [
            'can_continue' => true,
            'has_warnings' => $warnings !== [],
            'warnings' => $warnings,
            'items' => $items,
        ];
    }

    public function reserveOrder(Orders $order, ?User $user): array
    {
        $products = Products::query()
            ->where('order_id', $order->order_id)
            ->where('product_status', 'pending')
            ->lockForUpdate()
            ->get();
        $catalogProducts = $this->catalogProductsFor($products);
        $outputSupplies = $this->outputSuppliesFor($products);
        $assessment = $this->assessProducts($products, $catalogProducts, $outputSupplies);
        $productsWithReservations = StockReservation::query()
            ->whereIn('production_product_id', $products->pluck('id')->all())
            ->pluck('production_product_id')
            ->map(fn ($id) => (int) $id)
            ->flip();
        $created = 0;

        foreach ($products as $product) {
            if ($productsWithReservations->has((int) $product->id)) {
                continue;
            }

            $catalogProduct = $catalogProducts->get((int) $product->external_product_id);
            $outputSupply = $outputSupplies->get((int) data_get($product->external_additional_info, 'output_supply_id'));
            if (! $catalogProduct && ! $outputSupply) {
                continue;
            }

            if ($outputSupply) {
                foreach ($outputSupply->manufacturingComponents as $composition) {
                    $supplyVariationId = $composition->component_supply_variation_id
                        ?: $composition->componentSupply->variations()->where('is_default', true)->value('id');
                    StockReservation::query()->create([
                        'production_product_id' => $product->id, 'supply_id' => $composition->component_supply_id,
                        'supply_variation_id' => $supplyVariationId,
                        'quantity' => (float) $composition->quantity_per_unit * (float) $product->product_quantity,
                        'status' => 'active', 'reserved_by' => $user?->id, 'reserved_at' => now(),
                    ]);
                    $created++;
                }

                continue;
            }

            foreach ($this->variationAllocations($product, $catalogProduct, true) as $allocation) {
                foreach ($allocation->productVariation->compositions as $composition) {
                    StockReservation::query()->create([
                        'production_product_id' => $product->id,
                        'production_product_variation_id' => $allocation->id,
                        'catalog_product_id' => $catalogProduct->id,
                        'product_variation_id' => $allocation->product_variation_id,
                        'supply_id' => $composition->supply_id,
                        'supply_variation_id' => $composition->supply_variation_id,
                        'quantity' => (float) $composition->quantity * (float) $allocation->quantity,
                        'status' => 'active', 'reserved_by' => $user?->id, 'reserved_at' => now(),
                    ]);
                    $created++;
                }
            }
        }

        return [...$assessment, 'reservations_created' => $created];
    }

    public function consumeForCompletedProduct(Products $product, ?User $user): int
    {
        $reservations = StockReservation::query()
            ->where('production_product_id', $product->id)
            ->where('status', 'active')
            ->lockForUpdate()
            ->get();

        foreach ($reservations as $reservation) {
            $variation = SupplyVariation::query()->lockForUpdate()->findOrFail($reservation->supply_variation_id);
            $supply = Supply::query()->lockForUpdate()->findOrFail($variation->supply_id);
            $previousStock = (float) $variation->current_stock;
            $quantity = (float) $reservation->quantity;
            $newStock = $previousStock - $quantity;

            $variation->update(['current_stock' => $newStock]);
            $supply->update(['current_stock' => $supply->variations()->sum('current_stock')]);
            StockMovement::query()->create([
                'item_type' => 'supply',
                'item_id' => $supply->id,
                'supply_variation_id' => $variation->id,
                'product_variation_id' => $reservation->product_variation_id,
                'production_product_id' => $product->id,
                'movement_type' => 'production_consumption',
                'quantity' => $quantity,
                'previous_stock' => $previousStock,
                'new_stock' => $newStock,
                'note' => sprintf(
                    'Baixa automática da produção: pedido %s, item #%d (%s).',
                    $product->order_id,
                    $product->id,
                    $product->product_description
                ),
                'user_id' => $user?->id,
            ]);
            $reservation->update([
                'status' => 'consumed',
                'consumed_by' => $user?->id,
                'consumed_at' => now(),
            ]);
        }

        $order = $product->order;
        if ($order?->isStockOrder()) {
            $outputSupplyId = (int) data_get($product->external_additional_info, 'output_supply_id');
            if ($outputSupplyId > 0) {
                $output = Supply::query()->lockForUpdate()->findOrFail($outputSupplyId);
                $outputVariationId = (int) data_get($product->external_additional_info, 'output_supply_variation_id');
                $outputVariation = $outputVariationId > 0 ? $output->variations()->lockForUpdate()->findOrFail($outputVariationId) : $output->variations()->where('is_default', true)->lockForUpdate()->firstOrFail();
                $previousStock = (float) $outputVariation->current_stock;
                $quantity = (float) $product->product_quantity;
                $outputVariation->update(['current_stock' => $previousStock + $quantity]);
                $output->update(['current_stock' => $output->variations()->sum('current_stock')]);
                StockMovement::query()->create(['item_type' => 'supply', 'item_id' => $output->id, 'supply_variation_id' => $outputVariation->id, 'production_product_id' => $product->id, 'movement_type' => 'manufacturing_output', 'quantity' => $quantity, 'previous_stock' => $previousStock, 'new_stock' => $previousStock + $quantity, 'note' => "Entrada por pedido de estoque concluído: {$order->order_id}.", 'user_id' => $user?->id]);
            }
            $stockProductId = (int) data_get($product->external_additional_info, 'stock_product_id');
            if ($stockProductId > 0) {
                $stockProduct = ProdutoVhsys::query()->lockForUpdate()->where('id_vhsys', $stockProductId)->first();
                if ($stockProduct) {
                    $productVariationId = (int) data_get($product->external_additional_info, 'product_variation_id');
                    $productVariation = $productVariationId > 0 ? $stockProduct->variations()->lockForUpdate()->findOrFail($productVariationId) : $stockProduct->variations()->where('is_default', true)->lockForUpdate()->firstOrFail();
                    $productVariation->increment('current_stock', (float) $product->product_quantity);
                    $stockProduct->update(['estoque_informado' => $stockProduct->variations()->sum('current_stock')]);
                }
            }
        }

        return $reservations->count();
    }

    public function releaseOrder(Orders $order): int
    {
        return StockReservation::query()
            ->whereIn('production_product_id', Products::query()
                ->where('order_id', $order->order_id)
                ->select('id'))
            ->where('status', 'active')
            ->update([
                'status' => 'released',
                'released_at' => now(),
                'updated_at' => now(),
            ]);
    }

    private function assessProduct(
        Products $product,
        ?ProdutoVhsys $catalogProduct,
        ?Supply $outputSupply,
        Collection $reservedBySupply,
        array &$projectedReservations
    ): array {
        $warnings = [];
        $supplies = [];
        $allocations = collect();
        $hasSavedVariationAllocation = $product->variationAllocations()->exists();

        if (! $catalogProduct && ! $outputSupply) {
            $warnings[] = [
                'code' => 'product_not_mapped',
                'product_id' => $product->id,
                'message' => "O produto {$product->product_description} não foi localizado no catálogo VHSYS. Nenhum insumo será reservado.",
            ];
        } else {
            $allocations = $outputSupply ? collect() : $this->variationAllocations($product, $catalogProduct, false);
            $compositions = $outputSupply?->manufacturingComponents ?? $allocations->flatMap(fn ($allocation) => $allocation->productVariation->compositions->map(function ($composition) use ($allocation) {
                $composition->setAttribute('allocated_quantity', $allocation->quantity);

                return $composition;
            }));
            if (! $outputSupply && ! $hasSavedVariationAllocation && $catalogProduct->variations->where('status', 'active')->isNotEmpty()) {
                $warnings[] = ['code' => 'product_variation_required', 'product_id' => $product->id, 'message' => "Selecione as variações do produto {$product->product_description} antes de iniciar a produção."];
            }
            if ($compositions->isEmpty()) {
                $warnings[] = [
                    'code' => 'composition_missing',
                    'product_id' => $product->id,
                    'message' => "O produto {$product->product_description} não possui composição de insumos. A produção poderá seguir sem reserva.",
                ];
            }

            foreach ($compositions as $composition) {
                $supply = $outputSupply ? $composition->componentSupply : $composition->supply;
                $supplyVariation = $outputSupply
                    ? ($composition->componentSupplyVariation ?: $supply?->variations->firstWhere('is_default', true))
                    : $composition->supplyVariation;
                if (! $supply) {
                    continue;
                }

                $quantityPerUnit = $outputSupply
                    ? (float) $composition->quantity_per_unit
                    : (float) $composition->quantity;
                $required = $quantityPerUnit * (float) $product->product_quantity;
                if (! $outputSupply) {
                    $required = $quantityPerUnit * (float) $composition->allocated_quantity;
                }
                if (! $supplyVariation) {
                    continue;
                }
                $alreadyReserved = (float) ($reservedBySupply->get($supplyVariation->id) ?? 0);
                $projected = (float) ($projectedReservations[$supplyVariation->id] ?? 0);
                $available = (float) $supplyVariation->current_stock - $alreadyReserved - $projected;
                $afterReservation = $available - $required;

                $supplies[] = [
                    'supply_id' => $supply->id,
                    'supply_variation_id' => $supplyVariation->id,
                    'name' => "{$supply->name} / {$supplyVariation->name}",
                    'unit' => $supplyVariation->unit_measure,
                    'required' => $required,
                    'physical_stock' => (float) $supplyVariation->current_stock,
                    'reserved' => $alreadyReserved + $projected,
                    'available' => $available,
                    'available_after' => $afterReservation,
                ];

                if ($supply->status !== 'active') {
                    $warnings[] = [
                        'code' => 'supply_inactive',
                        'product_id' => $product->id,
                        'supply_id' => $supply->id,
                        'message' => "O insumo {$supply->name} está inativo, mas será reservado para manter a composição registrada.",
                    ];
                }

                if ($afterReservation < 0) {
                    $warnings[] = [
                        'code' => 'insufficient_stock',
                        'product_id' => $product->id,
                        'supply_id' => $supply->id,
                        'message' => sprintf(
                            'Estoque insuficiente de %s: necessário %.4f %s, disponível %.4f %s. A produção poderá continuar.',
                            $supply->name,
                            $required,
                            $supply->unit_measure,
                            max($available, 0),
                            $supply->unit_measure
                        ),
                    ];
                }

                $projectedReservations[$supplyVariation->id] = $projected + $required;
            }
        }

        return [
            'product_id' => $product->id,
            'external_product_id' => $product->external_product_id,
            'description' => $product->product_description,
            'quantity' => (float) $product->product_quantity,
            'catalog_product_id' => $catalogProduct?->id,
            'requires_variation_selection' => ! $outputSupply && ! $hasSavedVariationAllocation && $catalogProduct?->variations->where('status', 'active')->isNotEmpty(),
            'product_variations' => $catalogProduct?->variations->where('status', 'active')->map(fn ($variation) => ['id' => $variation->id, 'name' => $variation->name, 'sku' => $variation->sku])->values()->all() ?? [],
            'variation_allocations' => $hasSavedVariationAllocation ? $allocations->map(fn ($allocation) => ['product_variation_id' => $allocation->product_variation_id ?: $allocation->productVariation->id, 'quantity' => (float) $allocation->quantity])->values()->all() : [],
            'supplies' => $supplies,
            'warnings' => $warnings,
        ];
    }

    private function catalogProductsFor(Collection $products): Collection
    {
        $externalProductIds = $products->pluck('external_product_id')->filter()->unique()->values();
        if ($externalProductIds->isEmpty()) {
            return collect();
        }

        return ProdutoVhsys::query()
            ->whereIn('id_vhsys', $externalProductIds->all())
            ->where('stock_type', 'product')
            ->with(['variations.compositions.supply', 'variations.compositions.supplyVariation'])
            ->get()
            ->keyBy(fn ($product) => (int) $product->id_vhsys);
    }

    private function outputSuppliesFor(Collection $products): Collection
    {
        $outputSupplyIds = $products
            ->map(fn ($product) => (int) data_get($product->external_additional_info, 'output_supply_id'))
            ->filter()
            ->unique()
            ->values();

        if ($outputSupplyIds->isEmpty()) {
            return collect();
        }

        return Supply::query()
            ->whereIn('id', $outputSupplyIds->all())
            ->with(['manufacturingComponents.componentSupply.variations', 'manufacturingComponents.componentSupplyVariation'])
            ->get()
            ->keyBy(fn ($supply) => (int) $supply->id);
    }

    private function variationAllocations(Products $product, ProdutoVhsys $catalogProduct, bool $required): Collection
    {
        $allocations = ProductionProductVariation::query()->where('production_product_id', $product->id)->with('productVariation.compositions.supplyVariation')->get();
        if ($allocations->isNotEmpty()) {
            return $allocations;
        }
        $active = $catalogProduct->variations->where('status', 'active');
        if ($required && $active->isNotEmpty()) {
            throw ValidationException::withMessages(['variation_allocations' => "Escolha a variaÃ§Ã£o do item {$product->product_description} antes de iniciar a produÃ§Ã£o."]);
        }
        if ($active->count() === 1) {
            return collect([(new ProductionProductVariation(['quantity' => $product->product_quantity]))->setRelation('productVariation', $active->first())]);
        }
        if ($required) {
            throw ValidationException::withMessages(['variation_allocations' => "Defina as variações do item {$product->product_description}."]);
        }

        return collect();
    }
}
