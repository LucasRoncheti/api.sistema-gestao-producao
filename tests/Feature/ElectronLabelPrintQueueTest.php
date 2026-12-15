<?php

namespace Tests\Feature;

use App\Models\Orders;
use App\Models\ProductionItemQueue;
use App\Models\Products;
use App\Models\Stage;
use App\Models\StageQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ElectronLabelPrintQueueTest extends TestCase
{
    use RefreshDatabase;

    public function test_returns_controlled_response_when_packaging_stage_does_not_exist(): void
    {
        $this->getJson('/api/v1/electron/print-queue/labels')
            ->assertOk()
            ->assertJson([
                'success' => false,
                'message' => 'Etapa de embalagem nao encontrada no fluxo de producao.',
                'data' => [],
            ]);
    }

    public function test_returns_empty_success_when_packaging_has_no_items(): void
    {
        Stage::query()->create([
            'stage_key' => 'packaging',
            'stage_name' => 'Embalagem',
            'active' => true,
        ]);

        $this->getJson('/api/v1/electron/print-queue/labels')
            ->assertOk()
            ->assertJson([
                'success' => true,
                'message' => 'Nenhum item na fila de impressao.',
                'data' => [],
            ]);
    }

    public function test_returns_orders_with_any_item_in_packaging_stage_and_all_order_items(): void
    {
        $packaging = Stage::query()->create([
            'stage_key' => 'packaging',
            'stage_name' => 'Embalagem',
            'active' => true,
        ]);

        $previous = Stage::query()->create([
            'stage_key' => 'finishing',
            'stage_name' => 'Finalizacao',
            'active' => true,
        ]);

        $queue = StageQueue::query()->create([
            'queue_name' => 'Fluxo principal',
            'queue_notes' => null,
            'active' => true,
        ]);

        $included = $this->createProduct('48961206', '2931', 'Cliente A', 'Produto na embalagem', $packaging->id, $queue->id);
        $sameOrderPreviousStage = $this->createProductForExistingOrder('48961206', 'Produto do mesmo pedido em etapa anterior', $previous->id, $queue->id);
        $excluded = $this->createProduct('48961207', '2932', 'Cliente B', 'Produto em etapa anterior', $previous->id, $queue->id);
        $includedOrder = Orders::query()->where('order_id', '48961206')->firstOrFail();

        ProductionItemQueue::query()->create([
            'product_id' => $included->id,
            'stage_queue_id' => $queue->id,
            'current_stage_id' => $packaging->id,
            'position' => 1,
            'status' => 'pending',
        ]);

        ProductionItemQueue::query()->create([
            'product_id' => $sameOrderPreviousStage->id,
            'stage_queue_id' => $queue->id,
            'current_stage_id' => $previous->id,
            'position' => 1,
            'status' => 'pending',
        ]);

        ProductionItemQueue::query()->create([
            'product_id' => $excluded->id,
            'stage_queue_id' => $queue->id,
            'current_stage_id' => $previous->id,
            'position' => 1,
            'status' => 'pending',
        ]);

        $response = $this->getJson('/api/v1/electron/print-queue/labels');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('message', 'Fila de impressao carregada com sucesso.')
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.item_id', $includedOrder->id)
            ->assertJsonPath('data.0.pedido_id', $includedOrder->id)
            ->assertJsonPath('data.0.numero_pedido', '#2931')
            ->assertJsonPath('data.0.nota_fiscal', '')
            ->assertJsonPath('data.0.transportadora', '')
            ->assertJsonPath('data.0.cliente', 'Cliente A')
            ->assertJsonPath('data.0.endereco', '')
            ->assertJsonPath('data.0.cidade', '')
            ->assertJsonPath('data.0.produtos.0.produto', 'Produto na embalagem')
            ->assertJsonPath('data.0.produtos.1.produto', 'Produto do mesmo pedido em etapa anterior')
            ->assertJsonPath('data.0.quantidade_itens', 2)
            ->assertJsonPath('data.0.etapa_atual', 'Embalagem')
            ->assertJsonPath('data.0.impresso', false)
            ->assertJsonPath('data.0.reimpressoes', 0);
    }

    public function test_returns_optional_address_and_city_fields_when_available(): void
    {
        foreach (['client_address', 'client_city', 'client_state'] as $column) {
            if (! Schema::hasColumn('orders', $column)) {
                Schema::table('orders', fn ($table) => $table->string($column)->nullable());
            }
        }

        $packaging = Stage::query()->create([
            'stage_key' => 'packaging',
            'stage_name' => 'Embalagem',
            'active' => true,
        ]);

        $queue = StageQueue::query()->create([
            'queue_name' => 'Fluxo principal',
            'queue_notes' => null,
            'active' => true,
        ]);

        $product = $this->createProduct('48961206', '2931', 'Cliente A', 'Produto na embalagem', $packaging->id, $queue->id);
        $order = Orders::query()->where('order_id', '48961206')->firstOrFail();

        Orders::query()
            ->where('order_id', '48961206')
            ->update([
                'client_address' => 'Rua Central, 123',
                'client_city' => 'Sao Paulo',
                'client_state' => 'SP',
            ]);

        ProductionItemQueue::query()->create([
            'product_id' => $product->id,
            'stage_queue_id' => $queue->id,
            'current_stage_id' => $packaging->id,
            'position' => 1,
            'status' => 'pending',
        ]);

        $this->getJson('/api/v1/electron/print-queue/labels')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.0.endereco', 'Rua Central, 123')
            ->assertJsonPath('data.0.cidade', 'Sao Paulo - SP')
            ->assertJsonPath('data.0.notaFiscal', '')
            ->assertJsonPath('data.0.logo_url', config('app.url').'/logo/logo.png');
    }

    public function test_can_mark_label_as_printed_and_register_reprint(): void
    {
        $packaging = Stage::query()->create([
            'stage_key' => 'packaging',
            'stage_name' => 'Embalagem',
            'active' => true,
        ]);

        $queue = StageQueue::query()->create([
            'queue_name' => 'Fluxo principal',
            'queue_notes' => null,
            'active' => true,
        ]);

        $product = $this->createProduct('48961206', '2931', 'Cliente A', 'Produto na embalagem', $packaging->id, $queue->id);
        $order = Orders::query()->where('order_id', '48961206')->firstOrFail();

        ProductionItemQueue::query()->create([
            'product_id' => $product->id,
            'stage_queue_id' => $queue->id,
            'current_stage_id' => $packaging->id,
            'position' => 1,
            'status' => 'pending',
        ]);

        $this->postJson("/api/v1/electron/print-queue/labels/{$order->id}/mark-printed", [
            'printer_name' => 'L42Pro Full',
        ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.item_id', $order->id)
            ->assertJsonPath('data.impresso', true);

        $this->getJson('/api/v1/electron/print-queue/labels')
            ->assertOk()
            ->assertJsonPath('data.0.impresso', true)
            ->assertJsonPath('data.0.reimpressoes', 0);

        $this->postJson("/api/v1/electron/print-queue/labels/{$order->id}/reprint", [
            'printer_name' => 'L42Pro Full',
        ])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.item_id', $order->id)
            ->assertJsonPath('data.impresso', true)
            ->assertJsonPath('data.reimpressoes', 1);

        $this->getJson('/api/v1/electron/print-queue/labels')
            ->assertOk()
            ->assertJsonPath('data.0.impresso', true)
            ->assertJsonPath('data.0.reimpressoes', 1);

        $this->assertDatabaseHas('label_print_events', [
            'product_id' => $product->id,
            'event_type' => 'impressao',
            'origin' => 'electron',
            'printer_name' => 'L42Pro Full',
        ]);

        $this->assertDatabaseHas('label_print_events', [
            'product_id' => $product->id,
            'event_type' => 'reimpressao',
            'origin' => 'electron',
            'printer_name' => 'L42Pro Full',
        ]);
    }

    public function test_cannot_mark_printed_when_item_is_not_in_packaging(): void
    {
        $stage = Stage::query()->create([
            'stage_key' => 'finishing',
            'stage_name' => 'Finalizacao',
            'active' => true,
        ]);

        $packaging = Stage::query()->create([
            'stage_key' => 'packaging',
            'stage_name' => 'Embalagem',
            'active' => true,
        ]);

        $queue = StageQueue::query()->create([
            'queue_name' => 'Fluxo principal',
            'queue_notes' => null,
            'active' => true,
        ]);

        $product = $this->createProduct('48961206', '2931', 'Cliente A', 'Produto fora da embalagem', $stage->id, $queue->id);

        ProductionItemQueue::query()->create([
            'product_id' => $product->id,
            'stage_queue_id' => $queue->id,
            'current_stage_id' => $stage->id,
            'position' => 1,
            'status' => 'pending',
        ]);

        $this->postJson("/api/v1/electron/print-queue/labels/{$product->id}/mark-printed")
            ->assertNotFound()
            ->assertJsonPath('success', false);

        $this->assertDatabaseCount('label_print_events', 0);
        $this->assertTrue($packaging->exists);
    }

    private function createProduct(string $orderCode, string $orderSequence, string $clientName, string $productDescription, int $stageId, int $queueId): Products
    {
        Orders::query()->create([
            'order_id' => $orderCode,
            'client_id' => random_int(1000, 9999),
            'order_sequence' => $orderSequence,
            'client_name' => $clientName,
            'order_notes' => null,
            'order_date' => now(),
            'order_status' => 'in_progress',
        ]);

        return Products::query()->create([
            'order_id' => $orderCode,
            'product_description' => $productDescription,
            'product_notes' => '',
            'product_status' => 'pending',
            'current_stage_id' => $stageId,
            'stage_queue_id' => $queueId,
            'product_barcode' => random_int(1000000000, 9999999999),
            'external_item_id' => random_int(100000, 999999),
            'external_product_id' => random_int(100000, 999999),
        ]);
    }

    private function createProductForExistingOrder(string $orderCode, string $productDescription, int $stageId, int $queueId): Products
    {
        return Products::query()->create([
            'order_id' => $orderCode,
            'product_description' => $productDescription,
            'product_notes' => '',
            'product_status' => 'pending',
            'current_stage_id' => $stageId,
            'stage_queue_id' => $queueId,
            'product_barcode' => random_int(1000000000, 9999999999),
            'external_item_id' => random_int(100000, 999999),
            'external_product_id' => random_int(100000, 999999),
        ]);
    }
}
