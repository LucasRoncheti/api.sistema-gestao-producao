<?php

namespace Tests\Feature;

use App\Models\Orders;
use App\Models\OperatorGeneralPause;
use App\Models\Products;
use App\Models\QueueParallelStage;
use App\Models\Stage;
use App\Models\StageLogPause;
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
            ->assertJsonPath('items.0.stage_id', $stageOne->id)
            ->assertJsonPath('items.0.status', 'in_progress')
            ->assertJsonPath('items.0.product_quantity', '4.0000')
            ->assertJsonPath('items.0.product_image_url', 'https://cdn.test/produto.jpg')
            ->assertJsonPath('items.0.vhsys_order_notes', 'Observacao externa');

        $stageTwoResponse->assertOk()
            ->assertJsonPath('items.0.id', $product->id)
            ->assertJsonPath('items.0.stage_id', $stageTwo->id)
            ->assertJsonPath('items.0.status', 'pending');
    }

    public function test_management_dashboard_counts_only_item_specific_pauses(): void
    {
        $stage = Stage::query()->create([
            'stage_key' => 'production',
            'stage_name' => 'Producao',
            'active' => true,
        ]);

        $queue = StageQueue::query()->create([
            'queue_name' => 'Fila principal',
            'queue_notes' => null,
            'active' => true,
        ]);

        StageQueueStage::query()->create([
            'stage_queue_id' => $queue->id,
            'stage_id' => $stage->id,
            'stage_order' => 1,
            'active' => true,
        ]);

        Orders::query()->create([
            'order_id' => 'ORD-9100',
            'order_sequence' => 9100,
            'client_id' => 9100,
            'client_name' => 'Cliente 9100',
            'order_notes' => null,
            'order_date' => now(),
            'order_status' => 'in_progress',
        ]);

        $product = Products::query()->create([
            'order_id' => 'ORD-9100',
            'product_description' => 'Produto pausado',
            'product_status' => 'in_progress',
            'current_stage_id' => $stage->id,
            'stage_queue_id' => $queue->id,
            'product_barcode' => 9100910091,
            'external_item_id' => 9100101,
            'external_product_id' => 9100102,
        ]);

        $operator = User::factory()->create([
            'role' => 'admin',
            'status' => true,
        ]);

        $stageLog = Stage_log::query()->create([
            'product_id' => $product->id,
            'stage_id' => $stage->id,
            'user_id' => $operator->id,
            'started_at' => now()->subHours(2),
        ]);

        StageLogPause::query()->create([
            'stage_log_id' => $stageLog->id,
            'user_id' => $operator->id,
            'pause_scope' => 'product',
            'pause_type' => 'other',
            'reason' => 'Outro',
            'paused_at' => now()->subMinutes(90),
            'resumed_at' => now()->subMinutes(65),
        ]);

        $generalPause = OperatorGeneralPause::query()->create([
            'user_id' => $operator->id,
            'pause_type' => 'other',
            'reason' => 'Outro pausa geral',
            'started_at' => now()->subMinutes(60),
            'ended_at' => now()->subMinutes(15),
        ]);

        StageLogPause::query()->create([
            'stage_log_id' => $stageLog->id,
            'user_id' => $operator->id,
            'operator_general_pause_id' => $generalPause->id,
            'pause_scope' => 'general',
            'pause_type' => 'other',
            'reason' => 'Outro pausa geral',
            'paused_at' => now()->subMinutes(60),
            'resumed_at' => now()->subMinutes(15),
        ]);

        Sanctum::actingAs($operator);

        $response = $this->getJson('/api/v1/dashboard/production?days=7&pipeline_product_limit=5');

        $response->assertOk()
            ->assertJsonPath('pipeline.0.products.0.timing.paused_seconds', 1500)
            ->assertJsonPath('pipeline.0.products.0.pauses.0.reason', 'Outro')
            ->assertJsonPath('tabs.pedidos_em_producao.0.order_sequence', 9100)
            ->assertJsonPath('tabs.pedidos_em_producao.0.product_name', 'Produto pausado')
            ->assertJsonPath('tabs.pedidos_em_producao.0.stage_name', 'Producao')
            ->assertJsonPath('tabs.produtos_em_producao.0.status', 'in_progress')
            ->assertJsonPath('tabs.status_em_andamento.0.product_id', $product->id);
    }

    public function test_management_dashboard_average_production_time_uses_finished_products_and_item_pauses(): void
    {
        $stage = Stage::query()->create([
            'stage_key' => 'production',
            'stage_name' => 'Producao',
            'active' => true,
        ]);

        $queue = StageQueue::query()->create([
            'queue_name' => 'Fila principal',
            'queue_notes' => null,
            'active' => true,
        ]);

        StageQueueStage::query()->create([
            'stage_queue_id' => $queue->id,
            'stage_id' => $stage->id,
            'stage_order' => 1,
            'active' => true,
        ]);

        $operator = User::factory()->create([
            'role' => 'admin',
            'status' => true,
        ]);

        Orders::query()->create([
            'order_id' => 'ORD-9200',
            'order_sequence' => 9200,
            'client_id' => 9200,
            'client_name' => 'Cliente 9200',
            'order_notes' => null,
            'order_date' => now(),
            'order_status' => 'done',
        ]);

        $fastProduct = Products::query()->create([
            'order_id' => 'ORD-9200',
            'product_description' => 'Produto rapido',
            'product_status' => 'done',
            'current_stage_id' => $stage->id,
            'stage_queue_id' => $queue->id,
            'product_barcode' => 9200920092,
            'external_item_id' => 9200101,
            'external_product_id' => 9200102,
            'updated_at' => now()->subDays(20),
        ]);

        $slowProduct = Products::query()->create([
            'order_id' => 'ORD-9200',
            'product_description' => 'Produto lento',
            'product_status' => 'done',
            'current_stage_id' => $stage->id,
            'stage_queue_id' => $queue->id,
            'product_barcode' => 9200920093,
            'external_item_id' => 9200103,
            'external_product_id' => 9200104,
            'updated_at' => now(),
        ]);

        $sameExternalProduct = Products::query()->create([
            'order_id' => 'ORD-9200',
            'product_description' => 'Produto rapido revisado',
            'product_status' => 'done',
            'current_stage_id' => $stage->id,
            'stage_queue_id' => $queue->id,
            'product_barcode' => 9200920096,
            'external_item_id' => 9200109,
            'external_product_id' => 9200102,
            'updated_at' => now(),
        ]);

        $inProgressProduct = Products::query()->create([
            'order_id' => 'ORD-9200',
            'product_description' => 'Produto em andamento',
            'product_status' => 'in_progress',
            'current_stage_id' => $stage->id,
            'stage_queue_id' => $queue->id,
            'product_barcode' => 9200920094,
            'external_item_id' => 9200105,
            'external_product_id' => 9200106,
            'updated_at' => now(),
        ]);

        $oldFinishedProduct = Products::query()->create([
            'order_id' => 'ORD-9200',
            'product_description' => 'Produto antigo',
            'product_status' => 'done',
            'current_stage_id' => $stage->id,
            'stage_queue_id' => $queue->id,
            'product_barcode' => 9200920095,
            'external_item_id' => 9200107,
            'external_product_id' => 9200108,
            'updated_at' => now(),
        ]);

        $fastLog = Stage_log::query()->create([
            'product_id' => $fastProduct->id,
            'stage_id' => $stage->id,
            'started_at' => now()->subMinutes(100),
            'stopped_at' => now()->subMinutes(70),
        ]);

        StageLogPause::query()->create([
            'stage_log_id' => $fastLog->id,
            'user_id' => $operator->id,
            'pause_scope' => 'product',
            'pause_type' => 'other',
            'reason' => 'Faltou peca',
            'paused_at' => now()->subMinutes(90),
            'resumed_at' => now()->subMinutes(80),
        ]);

        $generalPause = OperatorGeneralPause::query()->create([
            'user_id' => $operator->id,
            'pause_type' => 'meal',
            'reason' => 'Refeicao',
            'started_at' => now()->subMinutes(35),
            'ended_at' => now()->subMinutes(20),
        ]);

        StageLogPause::query()->create([
            'stage_log_id' => $fastLog->id,
            'user_id' => $operator->id,
            'operator_general_pause_id' => $generalPause->id,
            'pause_scope' => 'general',
            'pause_type' => 'meal',
            'reason' => 'Refeicao',
            'paused_at' => now()->subMinutes(35),
            'resumed_at' => now()->subMinutes(20),
        ]);

        Stage_log::query()->create([
            'product_id' => $fastProduct->id,
            'stage_id' => $stage->id,
            'started_at' => now()->subMinutes(20),
            'stopped_at' => now()->subMinutes(10),
        ]);

        Stage_log::query()->create([
            'product_id' => $fastProduct->id,
            'stage_id' => $stage->id,
            'started_at' => now()->subMinutes(5),
            'stopped_at' => now()->subMinutes(6),
        ]);

        Stage_log::query()->create([
            'product_id' => $slowProduct->id,
            'stage_id' => $stage->id,
            'started_at' => now()->subMinutes(130),
            'stopped_at' => now()->subMinutes(10),
        ]);

        Stage_log::query()->create([
            'product_id' => $sameExternalProduct->id,
            'stage_id' => $stage->id,
            'started_at' => now()->subDays(20)->subMinutes(60),
            'stopped_at' => now()->subDays(20),
        ]);

        Stage_log::query()->create([
            'product_id' => $inProgressProduct->id,
            'stage_id' => $stage->id,
            'started_at' => now()->subMinutes(300),
            'stopped_at' => now(),
        ]);

        Stage_log::query()->create([
            'product_id' => $oldFinishedProduct->id,
            'stage_id' => $stage->id,
            'started_at' => now()->subDays(20)->subMinutes(90),
            'stopped_at' => now()->subDays(20),
        ]);

        Sanctum::actingAs($operator);

        $response = $this->getJson('/api/v1/dashboard/production?days=7');

        $response->assertOk()
            ->assertJsonPath('charts.average_production_time_by_product.0.product_name', 'Produto rapido')
            ->assertJsonPath('charts.average_production_time_by_product.0.external_product_id', 9200102)
            ->assertJsonPath('charts.average_production_time_by_product.0.average_seconds', 2700)
            ->assertJsonPath('charts.average_production_time_by_product.0.average_lead_time_seconds', 4500)
            ->assertJsonPath('charts.average_production_time_by_product.0.finished_count', 2)
            ->assertJsonPath('charts.average_production_time_by_product.0.period_finished_count', 1)
            ->assertJsonPath('charts.average_production_time_by_product.0.total_finished_count', 2)
            ->assertJsonPath('charts.average_production_time_by_product.0.minimum_reliable_sample_size', 3)
            ->assertJsonPath('charts.average_production_time_by_product.0.sample_size_status', 'low')
            ->assertJsonPath('charts.average_production_time_by_product.0.invalid_logs_count', 1)
            ->assertJsonPath('charts.average_production_time_by_product.0.validation_status', 'warning')
            ->assertJsonPath('charts.average_production_time_by_product.1.product_name', 'Produto lento')
            ->assertJsonPath('charts.average_production_time_by_product.1.average_lead_time_seconds', 7200)
            ->assertJsonPath('charts.average_production_time_by_product.1.sample_size_label', 'Amostra baixa')
            ->assertJsonCount(2, 'charts.average_production_time_by_product')
            ->assertJsonMissingPath('charts.average_production_time_by_product.2');
    }

    public function test_management_dashboard_average_production_time_filters_outliers_when_sample_is_reliable(): void
    {
        $stage = Stage::query()->create([
            'stage_key' => 'production',
            'stage_name' => 'Producao',
            'active' => true,
        ]);

        $queue = StageQueue::query()->create([
            'queue_name' => 'Fila principal',
            'queue_notes' => null,
            'active' => true,
        ]);

        StageQueueStage::query()->create([
            'stage_queue_id' => $queue->id,
            'stage_id' => $stage->id,
            'stage_order' => 1,
            'active' => true,
        ]);

        $operator = User::factory()->create([
            'role' => 'admin',
            'status' => true,
        ]);

        Orders::query()->create([
            'order_id' => 'ORD-9300',
            'order_sequence' => 9300,
            'client_id' => 9300,
            'client_name' => 'Cliente 9300',
            'order_notes' => null,
            'order_date' => now(),
            'order_status' => 'done',
        ]);

        foreach ([30, 30, 30, 30, 480] as $index => $minutes) {
            $product = Products::query()->create([
                'order_id' => 'ORD-9300',
                'product_description' => 'Produto padrao '.$index,
                'product_status' => 'done',
                'current_stage_id' => $stage->id,
                'stage_queue_id' => $queue->id,
                'product_barcode' => 9300930000 + $index,
                'external_item_id' => 9300100 + $index,
                'external_product_id' => 9300200,
                'updated_at' => now(),
            ]);

            Stage_log::query()->create([
                'product_id' => $product->id,
                'stage_id' => $stage->id,
                'started_at' => now()->subMinutes($minutes + $index + 1),
                'stopped_at' => now()->subMinutes($index + 1),
            ]);
        }

        Sanctum::actingAs($operator);

        $response = $this->getJson('/api/v1/dashboard/production?days=7');

        $response->assertOk()
            ->assertJsonPath('charts.average_production_time_by_product.0.external_product_id', 9300200)
            ->assertJsonPath('charts.average_production_time_by_product.0.average_seconds', 1800)
            ->assertJsonPath('charts.average_production_time_by_product.0.raw_average_seconds', 7200)
            ->assertJsonPath('charts.average_production_time_by_product.0.outliers_removed_count', 1)
            ->assertJsonPath('charts.average_production_time_by_product.0.outlier_filter_applied', true)
            ->assertJsonPath('charts.average_production_time_by_product.0.outlier_filter_method', 'iqr')
            ->assertJsonPath('charts.average_production_time_by_product.0.finished_count', 5)
            ->assertJsonPath('charts.average_production_time_by_product.0.total_finished_count', 5)
            ->assertJsonPath('charts.average_production_time_by_product.0.sample_size_status', 'ok')
            ->assertJsonMissingPath('charts.average_production_time_by_product.1');
    }

    public function test_management_dashboard_average_production_time_recovers_legacy_database_timezone_started_at(): void
    {
        $stage = Stage::query()->create([
            'stage_key' => 'production',
            'stage_name' => 'Producao',
            'active' => true,
        ]);

        $queue = StageQueue::query()->create([
            'queue_name' => 'Fila principal',
            'queue_notes' => null,
            'active' => true,
        ]);

        StageQueueStage::query()->create([
            'stage_queue_id' => $queue->id,
            'stage_id' => $stage->id,
            'stage_order' => 1,
            'active' => true,
        ]);

        $operator = User::factory()->create([
            'role' => 'admin',
            'status' => true,
        ]);

        Orders::query()->create([
            'order_id' => 'ORD-9400',
            'order_sequence' => 9400,
            'client_id' => 9400,
            'client_name' => 'Cliente 9400',
            'order_notes' => null,
            'order_date' => now(),
            'order_status' => 'done',
        ]);

        $product = Products::query()->create([
            'order_id' => 'ORD-9400',
            'product_description' => 'Produto legado',
            'product_status' => 'done',
            'current_stage_id' => $stage->id,
            'stage_queue_id' => $queue->id,
            'product_barcode' => 9400940000,
            'external_item_id' => 9400100,
            'external_product_id' => 9400200,
            'updated_at' => now(),
        ]);

        $createdAt = now()->subMinutes(40);
        $legacyLog = Stage_log::query()->create([
            'product_id' => $product->id,
            'stage_id' => $stage->id,
            'started_at' => $createdAt->copy()->addHours(3),
            'stopped_at' => $createdAt->copy()->addMinutes(30),
        ]);
        $legacyLog->forceFill([
            'created_at' => $createdAt,
            'updated_at' => $createdAt->copy()->addMinutes(30),
        ])->save();

        Sanctum::actingAs($operator);

        $response = $this->getJson('/api/v1/dashboard/production?days=7');

        $response->assertOk()
            ->assertJsonPath('charts.average_production_time_by_product.0.external_product_id', 9400200)
            ->assertJsonPath('charts.average_production_time_by_product.0.average_seconds', 1800)
            ->assertJsonPath('charts.average_production_time_by_product.0.average_lead_time_seconds', 1800)
            ->assertJsonPath('charts.average_production_time_by_product.0.invalid_logs_count', 0)
            ->assertJsonMissingPath('charts.average_production_time_by_product.1');
    }
}
