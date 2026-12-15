<?php

namespace Tests\Feature;

use App\Models\Orders;
use App\Models\Products;
use App\Models\ProductionItemQueue;
use App\Models\Stage;
use App\Models\StageQueue;
use App\Models\StageQueueStage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class FactoryPanelTest extends TestCase
{
    use RefreshDatabase;

    public function test_panel_user_can_list_in_progress_orders_sorted_by_priority(): void
    {
        $panelUser = User::query()->create([
            'name' => 'Painel Fabrica',
            'login' => 'painel@linea.test',
            'password' => Hash::make('secret'),
            'barcode' => 987654321,
            'role' => 'painel',
            'status' => true,
        ]);

        Sanctum::actingAs($panelUser);

        $stage = Stage::query()->create([
            'stage_key' => 'corte',
            'stage_name' => 'Corte',
            'active' => true,
        ]);

        $stageTwo = Stage::query()->create([
            'stage_key' => 'costura',
            'stage_name' => 'Costura',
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

        StageQueueStage::query()->create([
            'stage_queue_id' => $queue->id,
            'stage_id' => $stageTwo->id,
            'stage_order' => 2,
            'active' => true,
        ]);

        $this->createPanelOrder('ORD-1', 1001, 'Cliente normal', null, $stage->id, $queue->id);
        $this->createPanelOrder('ORD-2', 1002, 'Cliente prioridade', 1, $stage->id, $queue->id);
        $this->createPanelOrder('ORD-4', 1004, 'Cliente prioridade media', 2, $stage->id, $queue->id);
        $this->createPanelProduct('ORD-2', 2002, 'Cadeira Bella', $stageTwo->id, $queue->id, 'in_progress', 'in_progress', 2);
        $this->createPanelProduct('ORD-2', 3002, 'Sofa Paris', $stageTwo->id, $queue->id, 'done', 'done', 1);
        $this->createPanelOrder('ORD-3', 1003, 'Cliente finalizado', 2, $stage->id, $queue->id, 'done');

        $this->getJson('/api/v1/factory-panel/orders')
            ->assertOk()
            ->assertJsonPath('orders.0.numero', '#1002')
            ->assertJsonPath('orders.0.prioridade', 1)
            ->assertJsonPath('orders.0.items.0.nome', 'Produto teste')
            ->assertJsonPath('orders.0.items.0.setor_atual', 'Corte')
            ->assertJsonPath('orders.0.items.0.status', 'aguardando')
            ->assertJsonPath('orders.0.items.1.nome', 'Cadeira Bella')
            ->assertJsonPath('orders.0.items.1.setor_atual', 'Costura')
            ->assertJsonPath('orders.0.items.1.status', 'produzindo')
            ->assertJsonPath('orders.0.items.2.nome', 'Sofa Paris')
            ->assertJsonPath('orders.0.items.2.status', 'pronto')
            ->assertJsonPath('orders.1.numero', '#1004')
            ->assertJsonPath('orders.1.prioridade', 2)
            ->assertJsonPath('orders.2.numero', '#1001')
            ->assertJsonMissing(['numero' => '#1003']);

        $this->getJson('/api/v1/factory-panel/items')
            ->assertOk()
            ->assertJsonPath('items.0.pedido_numero', '#1002')
            ->assertJsonPath('items.0.nome', 'Produto teste')
            ->assertJsonPath('items.0.etapa_atual_display', 'Corte')
            ->assertJsonPath('items.0.prioridade_display', 'Prioridade 1')
            ->assertJsonPath('items.0.status', 'aguardando')
            ->assertJsonPath('items.1.pedido_numero', '#1002')
            ->assertJsonPath('items.1.nome', 'Cadeira Bella')
            ->assertJsonPath('items.1.etapa_atual_display', 'Costura')
            ->assertJsonPath('items.1.status', 'produzindo')
            ->assertJsonPath('items.2.pedido_numero', '#1002')
            ->assertJsonPath('items.2.nome', 'Sofa Paris')
            ->assertJsonPath('items.2.status', 'pronto')
            ->assertJsonPath('items.3.pedido_numero', '#1004')
            ->assertJsonPath('items.3.prioridade_display', 'Prioridade 2')
            ->assertJsonPath('items.4.pedido_numero', '#1001')
            ->assertJsonPath('items.4.prioridade_display', 'Normal')
            ->assertJsonMissing(['pedido_numero' => '#1003']);
    }

    public function test_operator_cannot_access_factory_panel(): void
    {
        $operator = User::query()->create([
            'name' => 'Operador',
            'login' => 'operador@linea.test',
            'password' => Hash::make('secret'),
            'barcode' => 123456789,
            'role' => 'operator',
            'status' => true,
        ]);

        Sanctum::actingAs($operator);

        $this->getJson('/api/v1/factory-panel/orders')
            ->assertForbidden();

        $this->getJson('/api/v1/factory-panel/items')
            ->assertForbidden();
    }

    private function createPanelOrder(
        string $orderId,
        int $sequence,
        string $client,
        ?int $priority,
        int $stageId,
        int $queueId,
        string $productStatus = 'pending'
    ): void {
        Orders::query()->create([
            'order_id' => $orderId,
            'order_sequence' => $sequence,
            'client_id' => $sequence,
            'client_name' => $client,
            'order_notes' => null,
            'order_date' => now()->subHours($sequence % 10),
            'order_status' => $productStatus === 'done' ? 'done' : 'in_progress',
            'production_priority' => $priority,
        ]);

        $this->createPanelProduct($orderId, $sequence, 'Produto teste', $stageId, $queueId, $productStatus, $productStatus === 'done' ? 'done' : 'pending');
    }

    private function createPanelProduct(
        string $orderId,
        int $sequence,
        string $description,
        int $stageId,
        int $queueId,
        string $productStatus = 'pending',
        string $queueStatus = 'pending',
        int|float|null $quantity = null,
    ): void {
        $product = Products::query()->create([
            'order_id' => $orderId,
            'product_description' => $description,
            'product_quantity' => $quantity,
            'product_status' => $productStatus,
            'current_stage_id' => $stageId,
            'stage_queue_id' => $queueId,
            'product_barcode' => $sequence * 10,
            'external_item_id' => $sequence * 100,
            'external_product_id' => $sequence * 1000,
        ]);

        ProductionItemQueue::query()->create([
            'product_id' => $product->id,
            'stage_queue_id' => $queueId,
            'current_stage_id' => $stageId,
            'position' => 1,
            'status' => $queueStatus,
            'created_at' => now()->subMinutes($sequence % 30),
            'updated_at' => now()->subMinutes($sequence % 30),
        ]);
    }
}
