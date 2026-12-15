<?php

namespace Tests\Feature;

use App\Models\Orders;
use App\Models\Products;
use App\Models\Stage;
use App\Models\StageQueue;
use App\Models\StageQueueStage;
use App\Models\Supply;
use App\Models\SupplyComposition;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class StockOrderIdentifierTest extends TestCase
{
    use RefreshDatabase;

    public function test_stock_orders_use_a_reference_namespace_separate_from_customer_orders(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'admin', 'status' => true]));
        Orders::query()->create([
            'order_id' => '1',
            'order_type' => 'customer',
            'order_sequence' => '1',
            'client_id' => 1,
            'client_name' => 'Cliente',
            'order_date' => now(),
            'order_status' => 'pending',
        ]);
        $stage = Stage::query()->create(['stage_key' => 'cut', 'stage_name' => 'Corte']);
        $queue = StageQueue::query()->create(['queue_name' => 'Fila estoque', 'active' => true]);
        StageQueueStage::query()->create(['stage_queue_id' => $queue->id, 'stage_id' => $stage->id, 'stage_order' => 1, 'active' => true]);
        $component = Supply::query()->create(['name' => 'MDF', 'unit_measure' => 'M2', 'current_stock' => 10, 'minimum_stock' => 0, 'status' => 'active']);
        $output = Supply::query()->create(['name' => 'Tampo', 'unit_measure' => 'UN', 'current_stock' => 0, 'minimum_stock' => 0, 'status' => 'active']);
        SupplyComposition::query()->create(['output_supply_id' => $output->id, 'component_supply_id' => $component->id, 'quantity_per_unit' => 1]);

        foreach (['EST-000001', 'EST-000002'] as $expectedReference) {
            $this->postJson('/api/v1/stock/stock-orders', [
                'output_supply_id' => $output->id,
                'quantity' => 1,
                'stage_queue_id' => $queue->id,
                'immediate' => false,
            ])->assertCreated()->assertJsonPath('data.order_id', $expectedReference);
        }

        $this->assertDatabaseHas('orders', ['order_id' => '1', 'order_type' => 'customer']);
        $this->assertDatabaseHas('orders', ['order_id' => 'EST-000001', 'order_type' => 'stock', 'order_sequence' => '1']);
        $this->assertDatabaseHas('orders', ['order_id' => 'EST-000002', 'order_type' => 'stock', 'order_sequence' => '2']);
        $this->assertSame(['EST-000001', 'EST-000002'], Products::query()->whereIn('order_id', ['EST-000001', 'EST-000002'])->orderBy('id')->pluck('order_id')->all());
    }

    public function test_supply_stock_order_assessment_uses_its_manufacturing_composition(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'admin', 'status' => true]));
        $stage = Stage::query()->create(['stage_key' => 'router', 'stage_name' => 'Router']);
        $queue = StageQueue::query()->create(['queue_name' => 'Router', 'active' => true]);
        StageQueueStage::query()->create([
            'stage_queue_id' => $queue->id,
            'stage_id' => $stage->id,
            'stage_order' => 1,
            'active' => true,
        ]);
        $component = Supply::query()->create([
            'name' => 'MDF',
            'unit_measure' => 'M2',
            'current_stock' => 10,
            'minimum_stock' => 0,
            'status' => 'active',
        ]);
        $output = Supply::query()->create([
            'name' => 'Tampo Cadeira',
            'unit_measure' => 'UN',
            'current_stock' => 0,
            'minimum_stock' => 0,
            'status' => 'active',
        ]);
        SupplyComposition::query()->create([
            'output_supply_id' => $output->id,
            'component_supply_id' => $component->id,
            'quantity_per_unit' => 2,
        ]);

        $orderResponse = $this->postJson('/api/v1/stock/stock-orders', [
            'output_supply_id' => $output->id,
            'quantity' => 1,
            'stage_queue_id' => $queue->id,
            'immediate' => false,
        ])->assertCreated();
        $orderId = $orderResponse->json('data.order_id');

        $this->getJson("/api/v1/orders/{$orderId}/production-stock-assessment")
            ->assertOk()
            ->assertJsonPath('data.has_warnings', false)
            ->assertJsonCount(0, 'data.warnings')
            ->assertJsonPath('data.items.0.supplies.0.supply_id', $component->id)
            ->assertJsonPath('data.items.0.supplies.0.required', 2)
            ->assertJsonPath('data.items.0.supplies.0.available_after', 8);

        $this->patchJson("/api/v1/orders/{$orderId}/start-production")->assertOk();
        $this->assertDatabaseCount('stock_reservations', 1);
    }
}
