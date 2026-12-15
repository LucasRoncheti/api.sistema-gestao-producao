<?php

namespace Tests\Feature;

use App\Models\Orders;
use App\Models\Products;
use App\Models\ProductSupplyComposition;
use App\Models\ProdutoVhsys;
use App\Models\Supply;
use App\Models\User;
use App\Services\Stock\ProductionStockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class StockVariationFlowTest extends TestCase
{
    use RefreshDatabase;

    public function test_creates_supply_and_product_variations_with_flexible_attributes(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'admin', 'status' => true]));
        [$product, $supply] = $this->catalog();

        $this->postJson("/api/v1/stock/supplies/{$supply->id}/variations", [
            'name' => 'Preto', 'sku' => 'COUR-PRE', 'unit_measure' => 'M', 'current_stock' => 120,
            'minimum_stock' => 10, 'status' => 'active', 'attributes' => [['name' => 'Cor', 'value' => 'Preto']],
        ])->assertCreated()->assertJsonPath('data.attributes.0.value', 'Preto');

        $this->postJson("/api/v1/produtos-vhsys/{$product->id}/variations", [
            'name' => 'Preta', 'sku' => 'POL-PRE', 'status' => 'active',
            'attributes' => [['name' => 'Base', 'value' => 'Cromada']],
        ])->assertCreated()->assertJsonPath('data.attributes.0.value', 'Cromada');
    }

    public function test_composition_requires_a_specific_variation_when_supply_has_multiple_variations(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'admin', 'status' => true]));
        [$product, $supply] = $this->catalog();
        $supply->variations()->create(['name' => 'Preto', 'unit_measure' => 'M', 'current_stock' => 10, 'minimum_stock' => 0, 'status' => 'active']);

        $this->putJson("/api/v1/produtos-vhsys/{$product->id}/insumos", ['items' => [[
            'supply_id' => $supply->id, 'quantity' => 2,
        ]]])->assertUnprocessable()->assertJsonPath('message', "Selecione uma variação para o insumo {$supply->name}.");
    }

    public function test_multiple_product_variations_reserve_and_consume_the_exact_supply_variations(): void
    {
        [$product, $supply] = $this->catalog();
        $defaultProductVariation = $product->variations()->where('is_default', true)->firstOrFail();
        $beigeProductVariation = $product->variations()->create(['name' => 'Bege', 'status' => 'active']);
        $black = $supply->variations()->where('is_default', true)->firstOrFail();
        $black->update(['name' => 'Preto', 'current_stock' => 20]);
        $beige = $supply->variations()->create(['name' => 'Bege', 'unit_measure' => 'M', 'current_stock' => 20, 'minimum_stock' => 0, 'status' => 'active']);
        ProductSupplyComposition::query()->create(['product_id' => $product->id, 'product_variation_id' => $defaultProductVariation->id, 'supply_id' => $supply->id, 'supply_variation_id' => $black->id, 'quantity' => 2]);
        ProductSupplyComposition::query()->create(['product_id' => $product->id, 'product_variation_id' => $beigeProductVariation->id, 'supply_id' => $supply->id, 'supply_variation_id' => $beige->id, 'quantity' => 3]);
        [$order, $productionProduct] = $this->order($product, 5);
        $admin = User::factory()->create(['role' => 'admin', 'status' => true]);
        $service = app(ProductionStockService::class);
        $service->assignOrderVariations($order, [['product_id' => $productionProduct->id, 'allocations' => [
            ['product_variation_id' => $defaultProductVariation->id, 'quantity' => 2],
            ['product_variation_id' => $beigeProductVariation->id, 'quantity' => 3],
        ]]]);
        $service->reserveOrder($order, $admin);

        $this->assertDatabaseHas('stock_reservations', ['supply_variation_id' => $black->id, 'quantity' => 4]);
        $this->assertDatabaseHas('stock_reservations', ['supply_variation_id' => $beige->id, 'quantity' => 9]);
        $service->consumeForCompletedProduct($productionProduct, $admin);
        $this->assertSame(16.0, (float) $black->fresh()->current_stock);
        $this->assertSame(11.0, (float) $beige->fresh()->current_stock);
        $this->assertDatabaseHas('stock_movements', ['supply_variation_id' => $beige->id, 'product_variation_id' => $beigeProductVariation->id, 'quantity' => 9]);
    }

    public function test_clones_product_variation_and_its_composition(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'admin', 'status' => true]));
        [$product, $supply] = $this->catalog();
        $variation = $product->variations()->where('is_default', true)->firstOrFail();
        ProductSupplyComposition::query()->create(['product_id' => $product->id, 'product_variation_id' => $variation->id, 'supply_id' => $supply->id, 'quantity' => 4.5]);

        $response = $this->postJson("/api/v1/produtos-vhsys/{$product->id}/variations/{$variation->id}/clone", ['name' => 'Bege', 'sku' => 'POL-BEGE'])
            ->assertCreated()->assertJsonPath('data.name', 'Bege');
        $this->assertDatabaseHas('product_supply_compositions', ['product_variation_id' => $response->json('data.id'), 'quantity' => 4.5]);
    }

    private function catalog(): array
    {
        $product = ProdutoVhsys::query()->create(['id_vhsys' => fake()->unique()->numberBetween(1000, 9999), 'nome' => 'Poltrona', 'ativo' => true, 'stock_type' => 'product', 'dados_json' => []]);
        $supply = Supply::query()->create(['name' => 'Courvin', 'unit_measure' => 'M', 'current_stock' => 20, 'minimum_stock' => 0, 'status' => 'active']);

        return [$product, $supply];
    }

    private function order(ProdutoVhsys $product, float $quantity): array
    {
        $order = Orders::query()->create(['order_id' => 'VAR-'.fake()->unique()->numberBetween(1000, 9999), 'client_id' => 1, 'order_sequence' => fake()->unique()->numerify('####'), 'client_name' => 'Cliente', 'order_date' => now(), 'order_status' => 'pending']);
        $productionProduct = Products::query()->create(['order_id' => $order->order_id, 'product_description' => $product->nome, 'product_quantity' => $quantity, 'product_status' => 'pending', 'external_item_id' => fake()->unique()->numberBetween(100000, 999999), 'external_product_id' => $product->id_vhsys]);

        return [$order, $productionProduct];
    }
}
