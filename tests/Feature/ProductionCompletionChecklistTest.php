<?php

namespace Tests\Feature;

use App\Models\Orders;
use App\Models\Products;
use App\Models\Stage;
use App\Models\Stage_log;
use App\Models\StageQueue;
use App\Models\StageQueueStage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProductionCompletionChecklistTest extends TestCase
{
    use RefreshDatabase;

    public function test_operator_must_answer_every_checklist_item_before_finishing(): void
    {
        [$operator, $stage, $product, $stageLog] = $this->productionScenario();
        $firstItem = $stage->checklistItems()->create([
            'description' => 'Medidas conferidas?',
            'position' => 1,
        ]);
        $secondItem = $stage->checklistItems()->create([
            'description' => 'Acabamento conferido?',
            'position' => 2,
        ]);
        Sanctum::actingAs($operator);

        $this->postJson('/api/v1/production/products/stop', [
            'product_id' => $product->id,
            'stage_id' => $stage->id,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('completion_checklist');

        $this->postJson('/api/v1/production/products/stop', [
            'product_id' => $product->id,
            'stage_id' => $stage->id,
            'completion_checklist' => [
                ['item_id' => $firstItem->id, 'answer' => true],
            ],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('completion_checklist');

        $this->assertNull($stageLog->fresh()->stopped_at);
        $this->assertDatabaseCount('stage_checklist_submissions', 0);

        $this->postJson('/api/v1/production/products/stop', [
            'product_id' => $product->id,
            'stage_id' => $stage->id,
            'completion_checklist' => [
                ['item_id' => $firstItem->id, 'answer' => true],
                ['item_id' => $secondItem->id, 'answer' => false],
            ],
            'checklist_observations' => 'Necessário revisar o acabamento.',
        ])->assertOk();

        $this->assertNotNull($stageLog->fresh()->stopped_at);
        $this->assertDatabaseHas('stage_checklist_submissions', [
            'stage_log_id' => $stageLog->id,
            'product_id' => $product->id,
            'stage_id' => $stage->id,
            'user_id' => $operator->id,
            'observations' => 'Necessário revisar o acabamento.',
        ]);
        $this->assertDatabaseHas('stage_checklist_responses', [
            'checklist_item_id' => $firstItem->id,
            'description_snapshot' => 'Medidas conferidas?',
            'answer' => true,
        ]);
        $this->assertDatabaseHas('stage_checklist_responses', [
            'checklist_item_id' => $secondItem->id,
            'description_snapshot' => 'Acabamento conferido?',
            'answer' => false,
        ]);
    }

    private function productionScenario(): array
    {
        $stage = Stage::create([
            'stage_key' => 'quality',
            'stage_name' => 'Qualidade',
        ]);
        $queue = StageQueue::create([
            'queue_name' => 'Fila padrão',
            'active' => true,
        ]);
        StageQueueStage::create([
            'stage_queue_id' => $queue->id,
            'stage_id' => $stage->id,
            'stage_order' => 1,
            'active' => true,
        ]);
        $operator = User::factory()->create([
            'role' => 'operator',
            'status' => true,
        ]);
        $operator->stages()->attach($stage->id, ['active' => true]);
        $order = Orders::create([
            'order_id' => 'CHECKLIST-1',
            'client_id' => 1,
            'order_sequence' => '1001',
            'client_name' => 'Cliente',
            'order_date' => now(),
            'order_status' => 'in_progress',
        ]);
        $product = Products::create([
            'order_id' => $order->order_id,
            'product_description' => 'Mesa MDF',
            'product_status' => 'in_progress',
            'current_stage_id' => $stage->id,
            'stage_queue_id' => $queue->id,
            'external_item_id' => 991001,
            'external_product_id' => 991002,
        ]);
        $stageLog = Stage_log::create([
            'product_id' => $product->id,
            'stage_id' => $stage->id,
            'user_id' => $operator->id,
            'started_at' => now()->subMinutes(10),
        ]);

        return [$operator, $stage, $product, $stageLog];
    }
}
