<?php

namespace Tests\Feature;

use App\Models\Orders;
use App\Models\Products;
use App\Models\ProductSupplyComposition;
use App\Models\ProdutoVhsys;
use App\Models\Stage;
use App\Models\Stage_log;
use App\Models\StageQueue;
use App\Models\StageQueueStage;
use App\Models\Supply;
use App\Models\User;
use App\Services\Stock\ProductionStockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProductionStockFlowTest extends TestCase
{
    use RefreshDatabase;

    public function test_assessment_warns_without_blocking_and_reservation_is_idempotent(): void
    {
        [$admin, $order, $product, $supply] = $this->scenario(stock: 2, requiredPerUnit: 3, productQuantity: 2);
        Sanctum::actingAs($admin);

        $this->getJson("/api/v1/orders/{$order->order_id}/production-stock-assessment")
            ->assertOk()
            ->assertJsonPath('data.can_continue', true)
            ->assertJsonPath('data.has_warnings', true)
            ->assertJsonPath('data.warnings.0.code', 'insufficient_stock');

        $service = app(ProductionStockService::class);
        $service->reserveOrder($order, $admin);
        $service->reserveOrder($order, $admin);

        $this->assertDatabaseCount('stock_reservations', 1);
        $this->assertDatabaseHas('stock_reservations', [
            'production_product_id' => $product->id,
            'supply_id' => $supply->id,
            'quantity' => 6,
            'status' => 'active',
        ]);
        $this->assertSame(2.0, (float) $supply->fresh()->current_stock);
    }

    public function test_finishing_last_stage_consumes_reserved_stock_and_audits_movement(): void
    {
        [$admin, $order, $product, $supply, $stage] = $this->scenario(stock: 10, requiredPerUnit: 2, productQuantity: 2);
        $operator = User::factory()->create(['role' => 'operator', 'status' => true]);
        $operator->stages()->attach($stage->id, ['active' => true]);
        app(ProductionStockService::class)->reserveOrder($order, $admin);

        $order->update(['order_status' => 'in_progress']);
        $product->update(['product_status' => 'in_progress']);
        Stage_log::query()->create([
            'product_id' => $product->id,
            'stage_id' => $stage->id,
            'user_id' => $operator->id,
            'started_at' => now()->subMinute(),
        ]);
        Sanctum::actingAs($operator);

        $this->postJson('/api/v1/production/products/stop', [
            'product_id' => $product->id,
            'stage_id' => $stage->id,
        ])->assertOk()
            ->assertJsonPath('data.stock_consumptions', 1);

        $this->assertSame(6.0, (float) $supply->fresh()->current_stock);
        $this->assertDatabaseHas('stock_reservations', [
            'production_product_id' => $product->id,
            'status' => 'consumed',
            'consumed_by' => $operator->id,
        ]);
        $this->assertDatabaseHas('stock_movements', [
            'item_type' => 'supply',
            'item_id' => $supply->id,
            'movement_type' => 'production_consumption',
            'quantity' => 4,
            'previous_stock' => 10,
            'new_stock' => 6,
            'user_id' => $operator->id,
        ]);
    }

    public function test_cancelling_order_releases_active_reservations(): void
    {
        [$admin, $order] = $this->scenario(stock: 10, requiredPerUnit: 1, productQuantity: 1);
        app(ProductionStockService::class)->reserveOrder($order, $admin);

        app(ProductionStockService::class)->releaseOrder($order);

        $this->assertDatabaseHas('stock_reservations', [
            'status' => 'released',
        ]);
    }

    public function test_operator_cannot_assess_or_start_an_order_from_admin_flow(): void
    {
        [, $order] = $this->scenario(stock: 10, requiredPerUnit: 1, productQuantity: 1);
        $operator = User::factory()->create(['role' => 'operator', 'status' => true]);
        Sanctum::actingAs($operator);

        $this->getJson("/api/v1/orders/{$order->order_id}/production-stock-assessment")
            ->assertForbidden();
        $this->patchJson("/api/v1/orders/{$order->order_id}/start-production")
            ->assertForbidden();
        $this->assertDatabaseCount('stock_reservations', 0);
    }

    public function test_admin_must_explicitly_choose_product_variation_before_starting(): void
    {
        [$admin, $order] = $this->scenario(stock: 10, requiredPerUnit: 1, productQuantity: 1, assignVariation: false);
        Sanctum::actingAs($admin);

        $this->patchJson("/api/v1/orders/{$order->order_id}/start-production", ['variation_allocations' => []])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('variation_allocations');
    }

    public function test_variation_quantity_cannot_exceed_product_quantity(): void
    {
        [$admin, $order, $product] = $this->scenario(stock: 10, requiredPerUnit: 1, productQuantity: 1, assignVariation: false);
        Sanctum::actingAs($admin);
        $variationId = ProdutoVhsys::query()->where('id_vhsys', $product->external_product_id)->firstOrFail()->variations()->value('id');

        $this->patchJson("/api/v1/orders/{$order->order_id}/start-production", [
            'variation_allocations' => [[
                'product_id' => $product->id,
                'allocations' => [['product_variation_id' => $variationId, 'quantity' => 2]],
            ]],
        ])->assertUnprocessable()->assertJsonValidationErrors('variation_allocations');
    }

    private function scenario(float $stock, float $requiredPerUnit, float $productQuantity, bool $assignVariation = true): array
    {
        $admin = User::factory()->create(['role' => 'admin', 'status' => true]);
        $stage = Stage::query()->create(['stage_key' => 'finish', 'stage_name' => 'Finalização']);
        $queue = StageQueue::query()->create(['queue_name' => 'Fila padrão', 'active' => true]);
        StageQueueStage::query()->create([
            'stage_queue_id' => $queue->id,
            'stage_id' => $stage->id,
            'stage_order' => 1,
            'active' => true,
        ]);
        $order = Orders::query()->create([
            'order_id' => 'STOCK-'.fake()->unique()->numberBetween(1000, 9999),
            'client_id' => 1,
            'order_sequence' => fake()->unique()->numerify('####'),
            'client_name' => 'Cliente',
            'order_date' => now(),
            'order_status' => 'pending',
        ]);
        $catalogProduct = ProdutoVhsys::query()->create([
            'id_vhsys' => fake()->unique()->numberBetween(10000, 99999),
            'nome' => 'Poltrona',
            'ativo' => true,
            'stock_type' => 'product',
            'dados_json' => [],
        ]);
        $product = Products::query()->create([
            'order_id' => $order->order_id,
            'product_description' => 'Poltrona',
            'product_quantity' => $productQuantity,
            'product_status' => 'pending',
            'current_stage_id' => $stage->id,
            'stage_queue_id' => $queue->id,
            'external_item_id' => fake()->unique()->numberBetween(100000, 999999),
            'external_product_id' => $catalogProduct->id_vhsys,
        ]);
        $supply = Supply::query()->create([
            'name' => 'Espuma',
            'unit_measure' => 'UN',
            'current_stock' => $stock,
            'minimum_stock' => 0,
            'status' => 'active',
        ]);
        ProductSupplyComposition::query()->create([
            'product_id' => $catalogProduct->id,
            'supply_id' => $supply->id,
            'quantity' => $requiredPerUnit,
        ]);
        if ($assignVariation) {
            $product->variationAllocations()->create([
                'product_variation_id' => $catalogProduct->variations()->where('is_default', true)->value('id'),
                'quantity' => $productQuantity,
            ]);
        }

        return [$admin, $order, $product, $supply, $stage];
    }
}
