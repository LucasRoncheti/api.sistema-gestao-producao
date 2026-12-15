<?php

namespace Tests\Feature;

use App\Models\Orders;
use App\Models\Products;
use App\Models\ProdutoVhsys;
use App\Models\Stage;
use App\Models\Stage_log;
use App\Models\StageQueue;
use App\Models\StageQueueStage;
use App\Models\Supply;
use App\Models\User;
use App\Services\FactoryPanel\FactoryPanelService;
use App\Services\Stock\ProductionStockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class LocalCustomerOrderTest extends TestCase
{
    use RefreshDatabase;

    private function catalog(int $clientStatus = 200): array
    {
        config(['services.external.api_url' => 'https://external.test', 'services.external.access_token' => 'test', 'services.external.secret_token' => 'test']);
        Sanctum::actingAs(User::factory()->create(['role' => 'admin', 'status' => true]));
        $stage = Stage::query()->create(['stage_key' => 'cut', 'stage_name' => 'Corte', 'active' => true]);
        $queue = StageQueue::query()->create(['queue_name' => 'Fila', 'active' => true]);
        StageQueueStage::query()->create(['stage_queue_id' => $queue->id, 'stage_id' => $stage->id, 'stage_order' => 1, 'active' => true]);
        $catalog = ProdutoVhsys::query()->create(['id_vhsys' => 7001, 'nome' => 'Poltrona local', 'ativo' => true, 'stock_type' => 'product', 'dados_json' => []]);
        $variation = $catalog->variations()->firstOrFail();
        $supply = Supply::query()->create(['name' => 'Couro', 'unit_measure' => 'M', 'current_stock' => 10, 'status' => 'active']);
        $variation->compositions()->create(['product_id' => $catalog->id, 'supply_id' => $supply->id, 'supply_variation_id' => $supply->variations()->value('id'), 'quantity' => 0.5]);
        Http::preventStrayRequests();
        Http::fake(['https://external.test/clientes/42' => Http::response(['data' => ['id_cliente' => 42, 'razao_cliente' => 'Cliente real', 'endereco_cliente' => 'Rua A', 'numero_cliente' => '10', 'cidade_cliente' => 'Curitiba', 'uf_cliente' => 'PR']], $clientStatus)]);

        return [[
            'request_key' => (string) Str::uuid(), 'client_id' => 42, 'order_date' => '2026-10-13', 'order_notes' => 'Pedido local', 'carrier_name' => 'Transportadora', 'order_total' => 120.50,
            'items' => [['catalog_product_id' => $catalog->id, 'product_variation_id' => $variation->id, 'quantity' => 3, 'stage_queue_id' => $queue->id, 'notes' => 'Acabamento local']],
        ], $catalog, $variation, $supply];
    }

    public function test_creates_local_order_only_fetching_customer_and_uses_existing_production_flow(): void
    {
        [$data, $catalog, $variation, $supply] = $this->catalog();
        $data['client_name'] = 'Nome forjado';
        $this->postJson('/api/v1/orders/local', $data)->assertCreated()->assertJsonPath('data.order_id', 'PROD-000001');
        $order = Orders::query()->where('order_id', 'PROD-000001')->firstOrFail();
        $item = $order->products()->firstOrFail();
        $this->assertSame('Cliente real', $order->client_name);
        $this->assertSame('pending', $order->order_status);
        $this->assertNull($item->external_item_id);
        $this->assertSame('Poltrona local / Padrão', $item->product_description);
        $this->assertDatabaseHas('production_item_queues', ['product_id' => $item->id, 'stage_queue_id' => $data['items'][0]['stage_queue_id'], 'status' => 'pending']);
        $this->assertDatabaseCount('stock_reservations', 0);
        Http::assertSentCount(1);
        $this->getJson('/api/v1/orders')->assertOk()->assertJsonPath('data.0.order_source', 'local')->assertJsonMissingPath('data.0.local_request_key');
        $this->patchJson('/api/v1/orders/PROD-000001/start-production', [])->assertOk();
        $this->getJson('/api/v1/labels/production')->assertOk()->assertJsonPath('data.0.order_reference', 'PROD-000001');
        $this->assertSame('PROD-000001', app(FactoryPanelService::class)->orders()->first()['numero']);
        Http::assertSentCount(1);
        $this->assertDatabaseHas('stock_reservations', ['production_product_id' => $item->id, 'quantity' => 1.5, 'status' => 'active']);
        $operator = User::factory()->create(['role' => 'operator', 'status' => true]);
        $queueItem = $item->productionQueues()->firstOrFail();
        $operator->stages()->attach($item->current_stage_id, ['active' => true]);
        Stage_log::query()->create(['product_id' => $item->id, 'production_item_queue_id' => $queueItem->id, 'stage_id' => $item->current_stage_id, 'user_id' => $operator->id, 'started_at' => now()->subMinute()]);
        Sanctum::actingAs($operator);
        $this->postJson('/api/v1/production/products/stop', ['product_id' => $item->id, 'production_item_queue_id' => $queueItem->id, 'stage_id' => $item->current_stage_id])->assertOk();
        $this->assertDatabaseHas('products', ['id' => $item->id, 'product_status' => 'done']);
        $this->assertSame(8.5, (float) $supply->fresh()->current_stock);
        $this->assertDatabaseHas('stock_movements', ['production_product_id' => $item->id, 'quantity' => 1.5]);
    }

    public function test_retries_do_not_duplicate_order_and_local_sequence_is_independent(): void
    {
        [$data] = $this->catalog();
        Orders::query()->create(['order_id' => '999', 'order_sequence' => '999', 'client_id' => 42, 'client_name' => 'Externo', 'order_date' => now(), 'order_status' => 'pending']);
        $this->postJson('/api/v1/orders/local', $data)->assertCreated()->assertJsonPath('data.order_id', 'PROD-000001');
        $this->postJson('/api/v1/orders/local', $data)->assertCreated()->assertJsonPath('data.order_id', 'PROD-000001');
        $data['request_key'] = (string) Str::uuid();
        $this->postJson('/api/v1/orders/local', $data)->assertCreated()->assertJsonPath('data.order_id', 'PROD-000002');
        $this->assertSame(2, Products::query()->whereNull('external_item_id')->count());
        $this->assertDatabaseHas('orders', ['order_id' => '999', 'order_sequence' => '999']);
    }

    public function test_stock_order_supports_multiple_items_pending_or_immediate_without_client_lookup(): void
    {
        [$data, $catalog, $variation, $supply] = $this->catalog();
        unset($data['client_id']);
        $data['order_kind'] = 'stock';
        $data['items'][] = [...$data['items'][0], 'quantity' => 2];
        $this->postJson('/api/v1/orders/local', $data)->assertCreated()->assertJsonPath('data.order_id', 'EST-000001');
        $this->assertDatabaseHas('orders', ['order_id' => 'EST-000001', 'order_type' => 'stock', 'order_status' => 'pending']);
        $this->assertDatabaseCount('stock_reservations', 0);
        $data['request_key'] = (string) Str::uuid();
        $data['immediate'] = true;
        $this->postJson('/api/v1/orders/local', $data)->assertCreated()->assertJsonPath('data.order_id', 'EST-000002');
        $this->assertDatabaseHas('orders', ['order_id' => 'EST-000002', 'order_status' => 'in_progress']);
        $this->assertDatabaseCount('stock_reservations', 2);
        Http::assertNothingSent();
        foreach (Orders::query()->where('order_id', 'EST-000002')->firstOrFail()->products as $item) {
            app(ProductionStockService::class)->consumeForCompletedProduct($item, auth()->user());
            app(ProductionStockService::class)->consumeForCompletedProduct($item, auth()->user());
        }
        $this->assertSame(5.0, (float) $variation->fresh()->current_stock);
        $this->assertSame(7.5, (float) $supply->fresh()->current_stock);
        $pendingItems = Orders::query()->where('order_id', 'EST-000001')->firstOrFail()->products;
        $allocations = $pendingItems->map(fn ($item) => ['product_id' => $item->id, 'allocations' => [['product_variation_id' => $variation->id, 'quantity' => (int) $item->product_quantity]]])->all();
        $this->patchJson('/api/v1/orders/EST-000001/start-production', ['variation_allocations' => $allocations])->assertOk();
        $this->assertDatabaseCount('stock_reservations', 4);
    }

    public function test_refurbishment_only_reserves_chosen_materials_and_supports_labor_only(): void
    {
        [$data, $catalog, $variation, $supply] = $this->catalog();
        $glue = Supply::query()->create(['name' => 'Cola', 'unit_measure' => 'L', 'current_stock' => 20, 'status' => 'active']);
        $variation->compositions()->create(['product_id' => $catalog->id, 'supply_id' => $glue->id, 'supply_variation_id' => $glue->variations()->value('id'), 'quantity' => 2]);
        $data['order_kind'] = 'refurbishment';
        $data['items'][0]['is_refurbishment'] = true;
        $data['items'][0]['refurbishment_supply_variation_ids'] = [$supply->variations()->value('id')];
        $this->postJson('/api/v1/orders/local', $data)->assertCreated();
        $this->patchJson('/api/v1/orders/PROD-000001/start-production', [])->assertOk();
        $this->assertDatabaseCount('stock_reservations', 1);
        $this->assertDatabaseHas('stock_reservations', ['supply_id' => $supply->id, 'quantity' => 1.5]);
        $this->assertDatabaseMissing('stock_reservations', ['supply_id' => $glue->id]);
        $this->assertDatabaseHas('products', ['is_refurbishment' => true]);
        $this->assertTrue(app(FactoryPanelService::class)->items()->first()['is_refurbishment']);
        $this->assertTrue(app(FactoryPanelService::class)->orders()->first()['items'][0]['is_refurbishment']);
        $item = Orders::query()->where('order_id', 'PROD-000001')->firstOrFail()->products()->firstOrFail();
        app(ProductionStockService::class)->consumeForCompletedProduct($item, auth()->user());
        $this->assertSame(8.5, (float) $supply->fresh()->current_stock);
        $this->assertSame(20.0, (float) $glue->fresh()->current_stock);
        $data['request_key'] = (string) Str::uuid();
        $data['items'][0]['refurbishment_supply_variation_ids'] = [];
        $this->postJson('/api/v1/orders/local', $data)->assertCreated()->assertJsonPath('data.order_id', 'PROD-000002');
        $this->patchJson('/api/v1/orders/PROD-000002/start-production', [])->assertOk();
        $this->assertDatabaseCount('stock_reservations', 1);
    }

    public function test_external_order_can_be_marked_as_refurbishment_at_start_and_invalid_component_is_rejected(): void
    {
        [$data, $catalog, $variation, $supply] = $this->catalog();
        $order = Orders::query()->create(['order_id' => '600', 'order_sequence' => '600', 'client_id' => 42, 'client_name' => 'Externo', 'order_date' => now(), 'order_status' => 'pending']);
        $item = $order->products()->create(['external_item_id' => 600, 'external_product_id' => $catalog->id_vhsys, 'product_description' => 'Pedido VHSYS', 'product_quantity' => 3, 'stage_queue_id' => $data['items'][0]['stage_queue_id'], 'product_status' => 'pending']);
        $payload = ['variation_allocations' => [['product_id' => $item->id, 'allocations' => [['product_variation_id' => $variation->id, 'quantity' => 3]]]], 'refurbishment_items' => [['product_id' => $item->id, 'is_refurbishment' => true, 'selections' => [['product_variation_id' => $variation->id, 'supply_variation_ids' => [999999]]]]]];
        $this->patchJson('/api/v1/orders/600/start-production', $payload)->assertUnprocessable();
        $this->assertDatabaseCount('stock_reservations', 0);
        $this->assertDatabaseCount('production_product_variations', 0);
        $payload['refurbishment_items'][0]['selections'][0]['supply_variation_ids'] = [$supply->variations()->value('id')];
        $this->patchJson('/api/v1/orders/600/start-production', $payload)->assertOk();
        $this->assertDatabaseHas('products', ['id' => $item->id, 'is_refurbishment' => true]);
        $this->assertDatabaseHas('stock_reservations', ['production_product_id' => $item->id, 'quantity' => 1.5]);
        $reservation = $item->stockReservations()->firstOrFail();
        $this->patchJson('/api/v1/orders/600/start-production', $payload)->assertOk();
        $this->assertSame($reservation->production_product_variation_id, $reservation->fresh()->production_product_variation_id);
        $payload['refurbishment_items'][0]['selections'][0]['supply_variation_ids'] = [];
        $this->patchJson('/api/v1/orders/600/start-production', $payload)->assertUnprocessable();
    }

    public function test_migration_rollback_preserves_existing_local_orders(): void
    {
        [$data] = $this->catalog();
        $this->postJson('/api/v1/orders/local', $data)->assertCreated();
        $migration = require database_path('migrations/2026_10_13_120000_support_local_customer_orders.php');
        try {
            $migration->down();
            $this->fail('O rollback deveria ser bloqueado para preservar os pedidos locais.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('rollback', $exception->getMessage());
        }
        $this->assertDatabaseHas('orders', ['order_id' => 'PROD-000001', 'order_source' => 'local']);
        $this->assertDatabaseHas('local_order_sequences', ['name' => 'customer', 'value' => 1]);
    }

    public function test_invalid_variation_rolls_back_every_item_and_sequence(): void
    {
        [$data] = $this->catalog();
        $data['items'][] = [...$data['items'][0], 'product_variation_id' => 99999];
        $this->postJson('/api/v1/orders/local', $data)->assertUnprocessable();
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('products', 0);
        $this->assertSame(0, (int) DB::table('local_order_sequences')->value('value'));
    }

    public function test_local_order_is_never_refreshed_from_vhsys(): void
    {
        [$data] = $this->catalog();
        $this->postJson('/api/v1/orders/local', $data)->assertCreated();
        foreach (['refresh-vhsys', 'refresh-vhsys/preview', 'refresh-vhsys/add-items'] as $path) {
            $this->postJson('/api/v1/orders/PROD-000001/'.$path, ['external_item_ids' => [1]])->assertUnprocessable();
        }
        Http::assertSentCount(1);
    }

    public function test_client_failure_and_operator_access_cannot_create_order(): void
    {
        [$data] = $this->catalog(503);
        $this->postJson('/api/v1/orders/local', $data)->assertStatus(502);
        $this->assertDatabaseCount('orders', 0);
        Sanctum::actingAs(User::factory()->create(['role' => 'operator', 'status' => true]));
        $this->postJson('/api/v1/orders/local', $data)->assertForbidden();
        $this->getJson('/api/v1/orders/vhsys-clients?search=Cliente')->assertForbidden();
    }

    public function test_search_clients_normalizes_documented_nested_response(): void
    {
        $this->catalog();
        Http::fake(['https://external.test/clientes*' => Http::response(['data' => [['cliente: ' => [['id_cliente' => 42, 'razao_cliente' => 'Cliente real', 'cnpj_cliente' => '123']]]]], 200)]);
        $this->getJson('/api/v1/orders/vhsys-clients?search=Cliente')->assertOk()->assertJsonPath('data.0.name', 'Cliente real')->assertJsonPath('data.0.id', 42);
        Http::assertSent(fn ($request) => $request['razao_cliente'] === 'Cliente' && $request['limit'] === 20);
    }

    public function test_sync_after_local_order_preserves_remote_ids_and_local_data(): void
    {
        [$data] = $this->catalog();
        $this->postJson('/api/v1/orders/local', $data)->assertCreated();
        $local = Products::query()->firstOrFail();
        Http::fake([
            'https://external.test/pedidos/1/produtos' => Http::response(['data' => [['id_ped_produto' => 1, 'id_produto' => 7001, 'desc_produto' => 'Produto externo', 'qtde_produto' => '2']]], 200),
            'https://external.test/pedidos/1' => Http::response(['data' => ['id_ped' => 1, 'id_pedido' => 1, 'id_cliente' => 42, 'nome_cliente' => 'Externo', 'data_cad_pedido' => '2026-10-13 10:00:00']], 200),
            'https://external.test/produtos/7001' => Http::response(['data' => ['id_produto' => 7001]], 200),
            'https://external.test/pedidos*' => Http::response(['data' => [['id_ped' => 1, 'id_pedido' => 1, 'id_cliente' => 42, 'nome_cliente' => 'Externo', 'data_cad_pedido' => '2026-10-13 10:00:00', 'status_pedido' => 'Em Andamento']]], 200),
        ]);
        $this->postJson('/api/v1/orders/sync-vhsys')->assertOk();
        $this->assertDatabaseHas('orders', ['order_id' => '1', 'order_sequence' => '1', 'client_name' => 'Externo']);
        $this->assertDatabaseHas('products', ['order_id' => '1', 'external_item_id' => 1]);
        $this->assertDatabaseHas('orders', ['order_id' => 'PROD-000001', 'client_name' => 'Cliente real']);
        $this->assertDatabaseHas('products', ['id' => $local->id, 'order_id' => 'PROD-000001', 'external_item_id' => null, 'product_description' => 'Poltrona local / Padrão']);
        $data['request_key'] = (string) Str::uuid();
        $this->postJson('/api/v1/orders/local', $data)->assertCreated()->assertJsonPath('data.order_id', 'PROD-000002');
    }
}
