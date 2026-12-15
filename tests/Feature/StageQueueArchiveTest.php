<?php

namespace Tests\Feature;

use App\Models\Orders;
use App\Models\Products;
use App\Models\StageQueue;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class StageQueueArchiveTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_archive_queue_without_removing_it_from_existing_production(): void
    {
        $admin = User::factory()->create([
            'role' => 'admin',
            'status' => true,
        ]);
        Sanctum::actingAs($admin);

        $queue = StageQueue::query()->create([
            'queue_name' => 'Fila histórica',
            'active' => true,
        ]);
        Orders::query()->create([
            'order_id' => 'ORD-FILA-HISTORICA',
            'order_sequence' => 90001,
            'client_id' => 90001,
            'client_name' => 'Cliente histórico',
            'order_date' => now(),
            'order_status' => 'done',
        ]);
        $product = Products::query()->create([
            'order_id' => 'ORD-FILA-HISTORICA',
            'product_description' => 'Produto finalizado',
            'product_quantity' => 1,
            'product_status' => 'done',
            'stage_queue_id' => $queue->id,
            'external_item_id' => 90001001,
            'external_product_id' => 90001002,
        ]);

        $this->deleteJson("/api/v1/stage-queues/{$queue->id}")
            ->assertOk()
            ->assertJsonPath('data', null);

        $this->assertDatabaseHas('stage_queues', [
            'id' => $queue->id,
            'queue_name' => 'Fila histórica',
            'active' => false,
        ]);
        $this->assertSame('Fila histórica', $product->fresh()->stageQueue?->queue_name);

        $this->getJson('/api/v1/stage-queues')
            ->assertOk()
            ->assertJsonMissing(['id' => $queue->id]);

        $this->patchJson("/api/v1/products/{$product->id}/update-stage-queue", [
            'stage_queue_id' => $queue->id,
        ])->assertUnprocessable();
    }

    public function test_operator_cannot_archive_queue(): void
    {
        $operator = User::factory()->create([
            'role' => 'operator',
            'status' => true,
        ]);
        Sanctum::actingAs($operator);

        $queue = StageQueue::query()->create([
            'queue_name' => 'Fila protegida',
            'active' => true,
        ]);

        $this->deleteJson("/api/v1/stage-queues/{$queue->id}")
            ->assertForbidden();

        $this->assertDatabaseHas('stage_queues', [
            'id' => $queue->id,
            'active' => true,
        ]);
    }
}
