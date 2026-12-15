<?php

namespace Tests\Feature;

use App\Models\Orders;
use App\Models\Products;
use App\Models\ProductSupplyComposition;
use App\Models\ProdutoVhsys;
use App\Models\Stage;
use App\Models\StageQueue;
use App\Models\StageQueueStage;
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

    public function test_each_manufactured_supply_variation_uses_only_its_own_recipe(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'status' => true]);
        Sanctum::actingAs($admin);
        $output = Supply::query()->create(['name' => 'Capa de cadeira', 'unit_measure' => 'UN', 'current_stock' => 0, 'minimum_stock' => 0, 'status' => 'active']);
        $leather = Supply::query()->create(['name' => 'Couro', 'unit_measure' => 'M', 'current_stock' => 30, 'minimum_stock' => 0, 'status' => 'active']);
        $blackOutput = $output->variations()->where('is_default', true)->firstOrFail();
        $blackOutput->update(['name' => 'Preta']);
        $pinkOutput = $output->variations()->create(['name' => 'Rosa', 'unit_measure' => 'UN', 'current_stock' => 0, 'minimum_stock' => 0, 'status' => 'active']);
        $blackLeather = $leather->variations()->where('is_default', true)->firstOrFail();
        $blackLeather->update(['name' => 'Preto', 'current_stock' => 10]);
        $pinkLeather = $leather->variations()->create(['name' => 'Rosa', 'unit_measure' => 'M', 'current_stock' => 20, 'minimum_stock' => 0, 'status' => 'active']);

        $this->putJson("/api/v1/stock/supplies/{$output->id}/composition", [
            'output_supply_variation_id' => $blackOutput->id,
            'items' => [['supply_id' => $leather->id, 'supply_variation_id' => $blackLeather->id, 'quantity' => 2]],
        ])->assertOk();
        $this->putJson("/api/v1/stock/supplies/{$output->id}/composition", [
            'output_supply_variation_id' => $pinkOutput->id,
            'items' => [['supply_id' => $leather->id, 'supply_variation_id' => $pinkLeather->id, 'quantity' => 3]],
        ])->assertOk();

        $this->assertDatabaseCount('supply_compositions', 2);
        $this->getJson("/api/v1/stock/supplies/{$output->id}/composition?output_supply_variation_id={$pinkOutput->id}")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.component_supply_variation.name', 'Rosa')
            ->assertJsonPath('data.0.component_supply_variation.available_stock', 20);

        $stage = Stage::query()->create(['stage_key' => 'sewing', 'stage_name' => 'Costura']);
        $queue = StageQueue::query()->create(['queue_name' => 'Capas', 'active' => true]);
        StageQueueStage::query()->create(['stage_queue_id' => $queue->id, 'stage_id' => $stage->id, 'stage_order' => 1, 'active' => true]);
        $response = $this->postJson('/api/v1/stock/stock-orders', [
            'output_supply_id' => $output->id,
            'output_supply_variation_id' => $pinkOutput->id,
            'quantity' => 2,
            'stage_queue_id' => $queue->id,
            'immediate' => false,
        ])->assertCreated();

        $orderId = $response->json('data.order_id');
        $productionProduct = Products::query()->where('order_id', $orderId)->firstOrFail();
        $this->getJson("/api/v1/orders/{$orderId}/production-stock-assessment")
            ->assertOk()
            ->assertJsonCount(1, 'data.items.0.supplies')
            ->assertJsonPath('data.items.0.supplies.0.supply_variation_id', $pinkLeather->id)
            ->assertJsonPath('data.items.0.supplies.0.required', 6);
        $this->assertDatabaseHas('stock_reservations', [
            'production_product_id' => $productionProduct->id,
            'supply_variation_id' => $pinkLeather->id,
            'quantity' => 6,
        ]);
        $this->assertDatabaseMissing('stock_reservations', [
            'production_product_id' => $productionProduct->id,
            'supply_variation_id' => $blackLeather->id,
        ]);
    }

    public function test_fractional_compositions_preserve_stock_consumption(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'status' => true]);
        Sanctum::actingAs($admin);
        foreach ([['UN', 0.5, 3, [], 1.5], ['M', 0.5, 3, [], 1.5], ['M2', 3, 1, [['height_cm' => 100, 'width_cm' => 300, 'quantity' => 0.5]], 1.5]] as [$unit, $consumption, $quantity, $pieces, $expected]) {
            [$product, $supply] = $this->catalog();
            $supply->update(['unit_measure' => $unit]);
            $supplyVariation = $supply->variations()->where('is_default', true)->firstOrFail();
            $supplyVariation->update(['unit_measure' => $unit]);
            $variation = $product->variations()->where('is_default', true)->firstOrFail();
            $this->putJson("/api/v1/produtos-vhsys/{$product->id}/insumos", [
                'product_variation_id' => $variation->id,
                'items' => [['supply_id' => $supply->id, 'supply_variation_id' => $supplyVariation->id, 'quantity' => $consumption, 'pieces' => $pieces]],
            ])->assertOk();
            [$order, $item] = $this->order($product, $quantity);
            $service = app(ProductionStockService::class);
            $service->assignOrderVariations($order, [['product_id' => $item->id, 'allocations' => [
                ['product_variation_id' => $variation->id, 'quantity' => $quantity],
            ]]]);
            $assessment = $service->assessOrder($order);
            $this->assertEquals($expected, $assessment['items'][0]['supplies'][0]['required']);
            $service->reserveOrder($order, $admin);
            $service->reserveOrder($order, $admin);
            $this->assertSame(1, $item->stockReservations()->count());
            $this->assertDatabaseHas('stock_reservations', ['production_product_id' => $item->id, 'quantity' => $expected, 'status' => 'active']);
            $this->assertSame(20.0, (float) $supplyVariation->fresh()->current_stock);
            $service->consumeForCompletedProduct($item, $admin);
            $service->consumeForCompletedProduct($item, $admin);
            $this->assertSame(20 - $expected, (float) $supplyVariation->fresh()->current_stock);
            $this->assertSame(20 - $expected, (float) $supply->fresh()->current_stock);
            $this->assertDatabaseHas('stock_movements', ['production_product_id' => $item->id, 'supply_variation_id' => $supplyVariation->id, 'quantity' => $expected, 'movement_type' => 'production_consumption']);
        }
    }

    public function test_used_variation_cannot_be_deleted_and_composition_removal_preserves_reservations(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'status' => true]);
        Sanctum::actingAs($admin);
        [$product, $supply] = $this->catalog();
        $variation = $product->variations()->create(['name' => 'Azul', 'status' => 'active']);
        $supplyVariation = $supply->variations()->firstOrFail();
        $variation->compositions()->create(['product_id' => $product->id, 'supply_id' => $supply->id, 'supply_variation_id' => $supplyVariation->id, 'quantity' => 0.5]);
        [$order, $item] = $this->order($product, 3);
        $service = app(ProductionStockService::class);
        $service->assignOrderVariations($order, [['product_id' => $item->id, 'allocations' => [
            ['product_variation_id' => $variation->id, 'quantity' => 3],
        ]]]);
        $this->deleteJson("/api/v1/produtos-vhsys/{$product->id}/variations/{$variation->id}")->assertUnprocessable();
        $service->reserveOrder($order, $admin);
        $this->putJson("/api/v1/produtos-vhsys/{$product->id}/insumos", [
            'product_variation_id' => $variation->id,
            'items' => [],
            'remove_from_all_supply_ids' => [$supply->id],
        ])->assertOk();
        $this->assertDatabaseHas('stock_reservations', ['production_product_id' => $item->id, 'quantity' => 1.5, 'status' => 'active']);
        $service->consumeForCompletedProduct($item, $admin);
        $this->assertSame(18.5, (float) $supplyVariation->fresh()->current_stock);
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
