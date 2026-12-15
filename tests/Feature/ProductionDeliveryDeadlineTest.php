<?php

namespace Tests\Feature;

use App\Models\Orders;
use App\Models\Products;
use App\Models\Stage;
use App\Models\StageQueue;
use App\Models\StageQueueStage;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProductionDeliveryDeadlineTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_starts_production_and_all_views_show_the_same_deadline(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-01 02:59:00 UTC'));
        $order = Orders::factory()->create(['order_id' => 'DELIVERY-01', 'order_status' => 'pending']);
        $stage = Stage::query()->create(['stage_key' => 'marcenaria', 'stage_name' => 'Marcenaria', 'active' => true]);
        $queue = StageQueue::query()->create(['queue_name' => 'Produção', 'active' => true]);
        StageQueueStage::query()->create(['stage_id' => $stage->id, 'stage_queue_id' => $queue->id, 'stage_order' => 1, 'active' => true]);
        Products::factory()->create(['order_id' => $order->order_id, 'stage_queue_id' => $queue->id, 'current_stage_id' => $stage->id]);

        $admin = User::factory()->create(['role' => 'admin']);
        $operator = User::factory()->create(['role' => 'operator']);
        $operator->stages()->attach($stage, ['active' => true]);
        $display = User::factory()->create(['role' => 'painel']);

        $this->getJson('/api/v1/admin/orders')->assertUnauthorized();
        $this->patchJson('/api/v1/orders/DELIVERY-01/delivery-date', ['expected_delivery_date' => '2026-12-01'])->assertUnauthorized();
        Sanctum::actingAs($operator);
        $this->patchJson('/api/v1/orders/DELIVERY-01/delivery-date', ['expected_delivery_date' => '2026-12-01'])->assertForbidden();
        $this->putJson('/api/v1/production/deadline-settings', ['warning_starts_day' => 1, 'late_starts_day' => 3])->assertForbidden();

        Sanctum::actingAs($admin);
        $this->getJson('/api/v1/production/deadline-settings')->assertExactJson(['warning_starts_day' => -1, 'late_starts_day' => 0]);
        $this->patchJson('/api/v1/orders/DELIVERY-01/start-production', ['expected_delivery_date' => '2026-02-30'])
            ->assertUnprocessable()->assertJsonValidationErrors('expected_delivery_date');
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'order_status' => 'pending', 'expected_delivery_date' => null]);
        $this->patchJson('/api/v1/orders/DELIVERY-01/start-production', ['expected_delivery_date' => '2026-12-01'])
            ->assertOk()->assertJsonPath('data.expected_delivery_date', '2026-12-01');

        $this->getJson('/api/v1/admin/orders')->assertOk()
            ->assertJsonPath('data.0.delivery_deadline', ['date' => '2026-12-01', 'status' => 'warning']);
        $this->getJson('/api/v1/orders')->assertOk()
            ->assertJsonMissingPath('data.0.delivery_deadline')->assertJsonMissingPath('data.0.expected_delivery_date');
        $this->getJson('/api/v1/dashboard/production')->assertOk()
            ->assertJsonPath('pipeline.0.products.0.delivery_deadline.status', 'warning')
            ->assertJsonPath('tabs.pedidos_em_producao.0.delivery_deadline.date', '2026-12-01');

        Sanctum::actingAs($operator);
        $this->getJson('/api/v1/production/dashboard')->assertOk()->assertJsonPath('items.0.delivery_deadline.status', 'warning');
        $this->getJson('/api/v1/production/orders-summary')->assertOk()->assertJsonPath('orders.0.delivery_deadline.status', 'warning');
        Sanctum::actingAs($display, ['factory-panel:read']);
        $this->getJson('/api/v1/factory-panel/items')->assertOk()->assertJsonPath('items.0.delivery_deadline.status', 'warning');

        $this->travelTo(CarbonImmutable::parse('2026-12-01 03:00:00 UTC'));
        $this->getJson('/api/v1/factory-panel/orders')->assertOk()->assertJsonPath('orders.0.delivery_deadline.status', 'late');

        Sanctum::actingAs($admin);
        $this->putJson('/api/v1/production/deadline-settings', ['warning_starts_day' => 2, 'late_starts_day' => 2])
            ->assertUnprocessable()->assertJsonValidationErrors('warning_starts_day');
        $this->putJson('/api/v1/production/deadline-settings', ['warning_starts_day' => 1, 'late_starts_day' => 3])->assertOk();
        $this->getJson('/api/v1/dashboard/production')->assertOk()->assertJsonPath('pipeline.0.products.0.delivery_deadline.status', 'on_time');
        $this->patchJson('/api/v1/orders/DELIVERY-01/delivery-date', ['expected_delivery_date' => null])
            ->assertOk()->assertJsonPath('delivery_deadline', ['date' => null, 'status' => 'unscheduled']);
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'expected_delivery_date' => null]);
    }

    public function test_admin_can_schedule_pending_orders_but_cannot_change_completed_orders(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        Sanctum::actingAs($admin);
        Orders::factory()->create(['order_id' => 'DELIVERY-PENDING', 'order_status' => 'pending']);
        Orders::factory()->create(['order_id' => 'DELIVERY-DONE', 'order_status' => 'done']);

        $this->patchJson('/api/v1/orders/DELIVERY-PENDING/delivery-date', [])
            ->assertUnprocessable()->assertJsonValidationErrors('expected_delivery_date');
        $this->patchJson('/api/v1/orders/DELIVERY-PENDING/delivery-date', ['expected_delivery_date' => '2026-12-09'])
            ->assertOk()->assertJsonPath('delivery_deadline', ['date' => '2026-12-09', 'status' => null]);
        $this->patchJson('/api/v1/orders/DELIVERY-DONE/delivery-date', ['expected_delivery_date' => '2026-12-09'])
            ->assertUnprocessable();
    }
}
