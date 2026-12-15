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

    public function test_history_includes_completed_orders_without_packaging_stage_and_preserves_all_products(): void
    {
        $stage = Stage::query()->create(['stage_key' => 'finishing', 'stage_name' => 'Finalização', 'active' => true]);
        $queue = StageQueue::query()->create(['queue_name' => 'Principal', 'active' => true]);
        $product = $this->createProduct('9001', '2931', 'Ana Silva', 'Cadeira reclinável', $stage->id, $queue->id);
        $product->update(['product_status' => 'done']);
        $this->createProductForExistingOrder('9001', 'Bancada de apoio', $stage->id, $queue->id);
        Orders::query()->where('order_id', '9001')->update(['order_status' => 'done']);

        $this->getJson('/api/v1/electron/labels/history?product=Cadeira')
            ->assertOk()->assertJsonPath('success', true)->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.status_pedido', 'done')->assertJsonCount(2, 'data.0.produtos')
            ->assertJsonPath('data.0.produtos.1.produto', 'Bancada de apoio');
    }

    public function test_history_filters_by_customer_order_reference_and_product_with_combined_filters(): void
    {
        $stage = Stage::query()->create(['stage_key' => 'finishing', 'stage_name' => 'Finalização', 'active' => true]);
        $queue = StageQueue::query()->create(['queue_name' => 'Principal', 'active' => true]);
        $this->createProduct('9001', '2931', 'Ana Silva', 'Cadeira reclinável', $stage->id, $queue->id);
        $this->createProduct('PROD-000001', '1', 'Maria Souza', 'Bancada de apoio', $stage->id, $queue->id);

        foreach (['client=Ana', 'order=%232931', 'order=9001', 'product=Cadeira', 'client=Ana&order=2931&product=Cadeira'] as $query) {
            $this->getJson('/api/v1/electron/labels/history?'.$query)
                ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.cliente', 'Ana Silva');
        }
        $this->getJson('/api/v1/electron/labels/history?order=PROD-000001')
            ->assertOk()->assertJsonPath('data.0.numero_pedido', 'PROD-000001');
        $this->getJson('/api/v1/electron/labels/history?client=Ana&product=Bancada')
            ->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('meta.total', 0);
        $this->getJson('/api/v1/electron/labels/history?client='.urlencode("' OR 1=1 --"))
            ->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_history_is_paginated_in_order_date_order_and_validates_filters(): void
    {
        $stage = Stage::query()->create(['stage_key' => 'finishing', 'stage_name' => 'Finalização', 'active' => true]);
        $queue = StageQueue::query()->create(['queue_name' => 'Principal', 'active' => true]);
        for ($index = 1; $index <= 21; $index++) {
            $this->createProduct((string) (9000 + $index), (string) $index, 'Cliente', 'Cadeira', $stage->id, $queue->id);
        }
        $this->getJson('/api/v1/electron/labels/history')
            ->assertOk()->assertJsonCount(20, 'data')->assertJsonPath('meta.total', 21)
            ->assertJsonPath('meta.last_page', 2)->assertJsonPath('data.0.numero_pedido', '#21');
        $this->getJson('/api/v1/electron/labels/history?page=2')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.numero_pedido', '#1');
        $this->getJson('/api/v1/electron/labels/history?page=0')->assertUnprocessable();
        $this->getJson('/api/v1/electron/labels/history?client[]=Ana')->assertUnprocessable();
    }

    public function test_history_printing_registers_events_for_completed_orders_without_changing_production(): void
    {
        $stage = Stage::query()->create(['stage_key' => 'finishing', 'stage_name' => 'Finalização', 'active' => true]);
        $queue = StageQueue::query()->create(['queue_name' => 'Principal', 'active' => true]);
        $product = $this->createProduct('9001', '2931', 'Ana', 'Cadeira', $stage->id, $queue->id);
        $secondProduct = $this->createProductForExistingOrder('9001', 'Bancada', $stage->id, $queue->id);
        $product->update(['product_status' => 'done']);
        $order = Orders::query()->where('order_id', '9001')->firstOrFail();
        $order->update(['order_status' => 'done']);

        $this->postJson("/api/v1/electron/labels/history/{$order->id}/mark-printed", ['printer_name' => 'Teste'])
            ->assertOk()->assertJsonPath('data.impresso', true);
        $this->postJson("/api/v1/electron/labels/history/{$order->id}/reprint", ['printer_name' => 'Teste'])
            ->assertOk()->assertJsonPath('data.reimpressoes', 1);
        $this->assertDatabaseCount('label_print_events', 4);
        foreach ([$product, $secondProduct] as $item) {
            $this->assertDatabaseHas('label_print_events', ['product_id' => $item->id, 'event_type' => 'reimpressao', 'origin' => 'electron', 'printer_name' => 'Teste']);
        }
        $this->getJson('/api/v1/electron/labels/history')->assertJsonPath('data.0.impresso', true)->assertJsonPath('data.0.reimpressoes', 1);
        $this->assertSame('done', $product->fresh()->product_status);
        $this->assertSame('done', $order->fresh()->order_status);
        $this->postJson('/api/v1/electron/labels/history/999999/mark-printed')->assertNotFound();
        $this->postJson("/api/v1/electron/print-queue/labels/{$order->id}/mark-printed?fromHistory=1")->assertNotFound();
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
