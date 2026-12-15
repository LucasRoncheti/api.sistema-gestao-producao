<?php

namespace Tests\Feature;

use App\Models\Orders;
use App\Models\Products;
use App\Models\QueueParallelStage;
use App\Models\Stage;
use App\Models\Stage_log;
use App\Models\StageQueue;
use App\Models\StageQueueStage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProductionDashboardStageStatusTest extends TestCase
{
    use RefreshDatabase;

    public function test_dashboard_status_is_stage_scoped_using_stage_logs(): void
    {
        $stageOne = Stage::query()->create([
            'stage_key' => 'stage_1',
            'stage_name' => 'Etapa 1',
            'active' => true,
        ]);

        $stageTwo = Stage::query()->create([
            'stage_key' => 'stage_2',
            'stage_name' => 'Etapa 2',
            'active' => true,
        ]);

        $queue = StageQueue::query()->create([
            'queue_name' => 'Fila principal',
            'queue_notes' => null,
            'active' => true,
        ]);

        StageQueueStage::query()->create([
            'stage_queue_id' => $queue->id,
            'stage_id' => $stageOne->id,
            'stage_order' => 1,
            'active' => true,
        ]);

        StageQueueStage::query()->create([
            'stage_queue_id' => $queue->id,
            'stage_id' => $stageTwo->id,
            'stage_order' => 2,
            'active' => true,
        ]);

        QueueParallelStage::query()->create([
            'stage_queue_id' => $queue->id,
            'stage_id' => $stageTwo->id,
            'parallel_start_order' => 1,
            'parallel_end_order' => 1,
            'active' => true,
        ]);

        Orders::query()->create([
            'order_id' => 'ORD-9001',
            'order_sequence' => 9001,
            'client_id' => 9001,
            'client_name' => 'Cliente 9001',
            'order_notes' => null,
            'vhsys_order_notes' => 'Observacao externa',
            'order_date' => now(),
            'order_status' => 'in_progress',
        ]);

        $product = Products::query()->create([
            'order_id' => 'ORD-9001',
            'product_description' => 'Produto teste',
            'product_quantity' => '4.0000',
            'product_image_url' => 'https://cdn.test/produto.jpg',
            'product_notes' => null,
            'product_status' => 'in_progress',
            'current_stage_id' => $stageOne->id,
            'stage_queue_id' => $queue->id,
            'product_barcode' => 9090909090,
            'external_item_id' => 9001001,
            'external_product_id' => 9001002,
        ]);

        Stage_log::query()->create([
            'product_id' => $product->id,
            'stage_id' => $stageOne->id,
        ]);

        $operator = User::factory()->create([
            'role' => 'operator',
            'status' => true,
            'barcode' => 12345678,
        ]);

        $operator->stages()->attach($stageOne->id, ['active' => true]);
        $operator->stages()->attach($stageTwo->id, ['active' => true]);

        Sanctum::actingAs($operator);

        $stageOneResponse = $this->getJson('/api/v1/production/dashboard?stage_id='.$stageOne->id);
        $stageTwoResponse = $this->getJson('/api/v1/production/dashboard?stage_id='.$stageTwo->id);

        $stageOneResponse->assertOk()
            ->assertJsonPath('items.0.id', $product->id)
            ->assertJsonPath('items.0.status', 'in_progress')
            ->assertJsonPath('items.0.product_quantity', '4.0000')
            ->assertJsonPath('items.0.product_image_url', 'https://cdn.test/produto.jpg')
            ->assertJsonPath('items.0.vhsys_order_notes', 'Observacao externa');

        $stageTwoResponse->assertOk()
            ->assertJsonPath('items.0.id', $product->id)
            ->assertJsonPath('items.0.status', 'pending');
    }
}
