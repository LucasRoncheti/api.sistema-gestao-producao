<?php

namespace Tests\Feature;

use App\Models\Collaborator;
use App\Models\CollaboratorSession;
use App\Models\Orders;
use App\Models\ProductionItemQueue;
use App\Models\Products;
use App\Models\QueueParallelStage;
use App\Models\Stage;
use App\Models\Stage_log;
use App\Models\StageQueue;
use App\Models\StageQueueStage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProductionCompletionChecklistTest extends TestCase
{
    use RefreshDatabase;

    public function test_operator_cannot_return_the_first_main_stage_of_a_parallel_queue(): void
    {
        [$operator, $mainStage, $parallelStage, $product, $sessionToken] = $this->parallelQueueScenario();
        $operator->stages()->attach($mainStage->id, ['active' => true]);
        $operator->stages()->attach($parallelStage->id, ['active' => true]);
        Sanctum::actingAs($operator);

        $this->withHeader('X-Collaborator-Session', $sessionToken)
            ->postJson('/api/v1/production/products/return-previous', [
                'product_id' => $product->id,
                'stage_id' => $mainStage->id,
                'reason' => 'Ajuste necessário',
            ])
            ->assertStatus(409)
            ->assertJsonPath('message', 'Não é possível retornar esta operação porque ela está no início da fila. Se precisar interromper o trabalho, pause a operação.');

        $this->assertDatabaseCount('product_stage_returns', 0);
        $this->assertSame($mainStage->id, $product->fresh()->current_stage_id);
    }

    public function test_operator_cannot_return_the_first_parallel_stage_of_a_parallel_queue(): void
    {
        [$operator, $mainStage, $parallelStage, $product, $sessionToken] = $this->parallelQueueScenario();
        $operator->stages()->attach($mainStage->id, ['active' => true]);
        $operator->stages()->attach($parallelStage->id, ['active' => true]);
        Sanctum::actingAs($operator);

        $this->withHeader('X-Collaborator-Session', $sessionToken)
            ->postJson('/api/v1/production/products/return-previous', [
                'product_id' => $product->id,
                'stage_id' => $parallelStage->id,
                'reason' => 'Ajuste necessário',
            ])
            ->assertStatus(409)
            ->assertJsonPath('message', 'Não é possível retornar esta operação porque ela está no início da fila. Se precisar interromper o trabalho, pause a operação.');

        $this->assertDatabaseCount('product_stage_returns', 0);
        $this->assertSame($mainStage->id, $product->fresh()->current_stage_id);
    }

    public function test_return_from_main_stage_skips_parallel_stage_and_reappears_on_previous_main_stage(): void
    {
        [$operator, $woodworkStage, $parallelStage, $upholsteryStage, $product, $sessionToken, $queueItem] = $this->returnFlowScenario();
        $operator->stages()->attach([$woodworkStage->id, $parallelStage->id, $upholsteryStage->id], ['active' => true]);
        Sanctum::actingAs($operator);

        Stage_log::create([
            'product_id' => $product->id,
            'production_item_queue_id' => $queueItem->id,
            'stage_id' => $woodworkStage->id,
            'user_id' => $operator->id,
            'started_at' => now()->subMinutes(30),
            'stopped_at' => now()->subMinutes(20),
        ]);
        $parallelLog = Stage_log::create([
            'product_id' => $product->id,
            'production_item_queue_id' => $queueItem->id,
            'stage_id' => $parallelStage->id,
            'user_id' => $operator->id,
            'started_at' => now()->subMinutes(15),
        ]);

        $this->withHeader('X-Collaborator-Session', $sessionToken)
            ->postJson('/api/v1/production/products/return-previous', [
                'product_id' => $product->id,
                'production_item_queue_id' => $queueItem->id,
                'stage_id' => $upholsteryStage->id,
                'reason' => 'Defeito identificado',
            ])
            ->assertOk()
            ->assertJsonPath('data.currentStageId', $woodworkStage->id);

        $this->assertDatabaseHas('product_stage_returns', [
            'product_id' => $product->id,
            'from_stage_id' => $upholsteryStage->id,
            'to_stage_id' => $woodworkStage->id,
        ]);
        $this->assertDatabaseHas('logs', [
            'event_key' => 'task_returned',
            'user_id' => $operator->id,
            'stage_id' => $upholsteryStage->id,
            'order_number' => 'RETURN-MAIN-1',
            'product_item_id' => $product->id,
            'product_name' => 'Produto para retorno',
        ]);
        $this->assertDatabaseMissing('stages_logs', [
            'product_id' => $product->id,
            'production_item_queue_id' => $queueItem->id,
            'stage_id' => $woodworkStage->id,
        ]);
        $this->assertNull($parallelLog->fresh()->stopped_at);
        $this->assertSame($woodworkStage->id, $product->fresh()->current_stage_id);
        $this->assertSame($woodworkStage->id, $queueItem->fresh()->current_stage_id);

        $this->getJson('/api/v1/production/dashboard?stage_id='.$woodworkStage->id)
            ->assertOk()
            ->assertJsonPath('items.0.id', $product->id)
            ->assertJsonPath('items.0.status', 'pending');

        $this->getJson('/api/v1/production/dashboard?stage_id='.$parallelStage->id)
            ->assertOk()
            ->assertJsonPath('items.0.id', $product->id)
            ->assertJsonPath('items.0.status', 'in_progress');
    }

    public function test_return_from_later_parallel_stage_uses_main_stage_before_parallel_window(): void
    {
        [$operator, $firstMainStage, $secondMainStage, $parallelStage, $product, $sessionToken, $queueItem] = $this->laterParallelReturnScenario();
        $operator->stages()->attach([$firstMainStage->id, $secondMainStage->id, $parallelStage->id], ['active' => true]);
        Sanctum::actingAs($operator);

        $this->withHeader('X-Collaborator-Session', $sessionToken)
            ->postJson('/api/v1/production/products/return-previous', [
                'product_id' => $product->id,
                'production_item_queue_id' => $queueItem->id,
                'stage_id' => $parallelStage->id,
                'reason' => 'Reiniciar fluxo principal',
            ])
            ->assertOk()
            ->assertJsonPath('data.currentStageId', $firstMainStage->id);

        $this->assertDatabaseHas('product_stage_returns', [
            'product_id' => $product->id,
            'from_stage_id' => $parallelStage->id,
            'to_stage_id' => $firstMainStage->id,
        ]);
        $this->assertSame($firstMainStage->id, $queueItem->fresh()->current_stage_id);
    }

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
        $collaborator = Collaborator::create([
            'name' => 'Maria Costura',
            'function' => 'Costureiro',
            'pattern_hash' => Hash::make('1258'),
            'active' => true,
        ]);
        $sessionToken = 'checklist-collaborator-session-token';
        CollaboratorSession::create([
            'collaborator_id' => $collaborator->id,
            'user_id' => $operator->id,
            'token_hash' => hash('sha256', $sessionToken),
            'expires_at' => now()->addMinutes(5),
        ]);
        $this->withHeader('X-Collaborator-Session', $sessionToken);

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
            'collaborator_id' => $collaborator->id,
            'collaborator_name' => 'Maria Costura',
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

        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
        $this->getJson("/api/v1/admin/stage-logs/{$stageLog->id}/checklist")
            ->assertOk()
            ->assertJsonPath('data.collaborator.id', $collaborator->id)
            ->assertJsonPath('data.collaborator.name', 'Maria Costura')
            ->assertJsonPath('data.operator.id', $operator->id);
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

    private function parallelQueueScenario(): array
    {
        $mainStage = Stage::create([
            'stage_key' => 'main_stage',
            'stage_name' => 'Etapa principal',
        ]);
        $parallelStage = Stage::create([
            'stage_key' => 'parallel_stage',
            'stage_name' => 'Etapa paralela',
        ]);
        $queue = StageQueue::create([
            'queue_name' => 'Fila paralela',
            'active' => true,
        ]);
        StageQueueStage::create([
            'stage_queue_id' => $queue->id,
            'stage_id' => $mainStage->id,
            'stage_order' => 1,
            'active' => true,
        ]);
        StageQueueStage::create([
            'stage_queue_id' => $queue->id,
            'stage_id' => $parallelStage->id,
            'stage_order' => 2,
            'active' => true,
        ]);
        QueueParallelStage::create([
            'stage_queue_id' => $queue->id,
            'stage_id' => $parallelStage->id,
            'parallel_start_order' => 1,
            'parallel_end_order' => 1,
            'active' => true,
        ]);
        $operator = User::factory()->create([
            'role' => 'operator',
            'status' => true,
        ]);
        $order = Orders::create([
            'order_id' => 'RETURN-PARALLEL-1',
            'client_id' => 1,
            'order_sequence' => '3001',
            'client_name' => 'Cliente',
            'order_date' => now(),
            'order_status' => 'in_progress',
        ]);
        $product = Products::create([
            'order_id' => $order->order_id,
            'product_description' => 'Produto paralelo',
            'product_status' => 'in_progress',
            'current_stage_id' => $mainStage->id,
            'stage_queue_id' => $queue->id,
            'external_item_id' => 993001,
            'external_product_id' => 993002,
        ]);
        $collaborator = Collaborator::create([
            'name' => 'Maria Produção',
            'function' => 'Operadora',
            'pattern_hash' => Hash::make('1234'),
            'active' => true,
        ]);
        $sessionToken = 'return-parallel-collaborator-session-token';
        CollaboratorSession::create([
            'collaborator_id' => $collaborator->id,
            'user_id' => $operator->id,
            'token_hash' => hash('sha256', $sessionToken),
            'expires_at' => now()->addMinutes(5),
        ]);

        return [$operator, $mainStage, $parallelStage, $product, $sessionToken];
    }

    private function returnFlowScenario(): array
    {
        $woodworkStage = Stage::create(['stage_key' => 'woodwork', 'stage_name' => 'Marcenaria']);
        $parallelStage = Stage::create(['stage_key' => 'sewing', 'stage_name' => 'Costura']);
        $upholsteryStage = Stage::create(['stage_key' => 'upholstery', 'stage_name' => 'Espumaria']);
        $queue = StageQueue::create(['queue_name' => 'Fila padrão', 'active' => true]);

        foreach ([[$woodworkStage, 1], [$parallelStage, 2], [$upholsteryStage, 3]] as [$stage, $order]) {
            StageQueueStage::create([
                'stage_queue_id' => $queue->id,
                'stage_id' => $stage->id,
                'stage_order' => $order,
                'active' => true,
            ]);
        }
        QueueParallelStage::create([
            'stage_queue_id' => $queue->id,
            'stage_id' => $parallelStage->id,
            'parallel_start_order' => 1,
            'parallel_end_order' => 3,
            'active' => true,
        ]);

        [$operator, $product, $sessionToken] = $this->returnActorAndProduct($queue, $upholsteryStage, 'RETURN-MAIN-1', 994001);
        $queueItem = ProductionItemQueue::create([
            'product_id' => $product->id,
            'stage_queue_id' => $queue->id,
            'current_stage_id' => $upholsteryStage->id,
            'position' => 1,
            'status' => 'in_progress',
        ]);

        return [$operator, $woodworkStage, $parallelStage, $upholsteryStage, $product, $sessionToken, $queueItem];
    }

    private function laterParallelReturnScenario(): array
    {
        $firstMainStage = Stage::create(['stage_key' => 'main_one', 'stage_name' => 'Principal 1']);
        $secondMainStage = Stage::create(['stage_key' => 'main_two', 'stage_name' => 'Principal 2']);
        $parallelStage = Stage::create(['stage_key' => 'parallel_later', 'stage_name' => 'Paralela posterior']);
        $queue = StageQueue::create(['queue_name' => 'Fila paralela posterior', 'active' => true]);

        foreach ([[$firstMainStage, 1], [$secondMainStage, 2], [$parallelStage, 3]] as [$stage, $order]) {
            StageQueueStage::create([
                'stage_queue_id' => $queue->id,
                'stage_id' => $stage->id,
                'stage_order' => $order,
                'active' => true,
            ]);
        }
        QueueParallelStage::create([
            'stage_queue_id' => $queue->id,
            'stage_id' => $parallelStage->id,
            'parallel_start_order' => 2,
            'parallel_end_order' => 3,
            'active' => true,
        ]);

        [$operator, $product, $sessionToken] = $this->returnActorAndProduct($queue, $secondMainStage, 'RETURN-PARALLEL-2', 995001);
        $queueItem = ProductionItemQueue::create([
            'product_id' => $product->id,
            'stage_queue_id' => $queue->id,
            'current_stage_id' => $secondMainStage->id,
            'position' => 1,
            'status' => 'pending',
        ]);

        return [$operator, $firstMainStage, $secondMainStage, $parallelStage, $product, $sessionToken, $queueItem];
    }

    private function returnActorAndProduct(StageQueue $queue, Stage $currentStage, string $orderId, int $externalId): array
    {
        $operator = User::factory()->create(['role' => 'operator', 'status' => true]);
        Orders::create([
            'order_id' => $orderId,
            'client_id' => $externalId,
            'order_sequence' => (string) $externalId,
            'client_name' => 'Cliente',
            'order_date' => now(),
            'order_status' => 'in_progress',
        ]);
        $product = Products::create([
            'order_id' => $orderId,
            'product_description' => 'Produto para retorno',
            'product_status' => 'in_progress',
            'current_stage_id' => $currentStage->id,
            'stage_queue_id' => $queue->id,
            'external_item_id' => $externalId,
            'external_product_id' => $externalId + 1,
        ]);
        $collaborator = Collaborator::create([
            'name' => 'Operador do retorno',
            'function' => 'Operador',
            'pattern_hash' => Hash::make('1234'),
            'active' => true,
        ]);
        $sessionToken = 'return-session-'.$externalId;
        CollaboratorSession::create([
            'collaborator_id' => $collaborator->id,
            'user_id' => $operator->id,
            'token_hash' => hash('sha256', $sessionToken),
            'expires_at' => now()->addMinutes(5),
        ]);

        return [$operator, $product, $sessionToken];
    }
}
