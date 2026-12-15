<?php

namespace Tests\Feature;

use App\Models\Orders;
use App\Models\Products;
use App\Models\Stage;
use App\Models\StageQueue;
use App\Models\StageQueueStage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class OrdersSyncStatePersistenceTest extends TestCase
{
    use RefreshDatabase;

    public function test_sync_does_not_reset_existing_order_status_when_no_new_orders_exist(): void
    {
        Config::set('services.external.api_url', 'https://external.test');
        Config::set('services.external.access_token', 'token');
        Config::set('services.external.secret_token', 'secret');

        Orders::query()->create([
            'order_id' => 'ORD-300',
            'order_sequence' => 300,
            'client_id' => 300,
            'client_name' => 'Cliente 300',
            'order_notes' => null,
            'order_date' => now(),
            'order_status' => 'in_progress',
        ]);

        Http::fake([
            'https://external.test/pedidos*' => Http::response([
                'data' => [
                    [
                        'id_ped' => 'ORD-300',
                        'id_pedido' => 300,
                        'id_cliente' => 300,
                        'nome_cliente' => 'Cliente 300',
                        'data_cad_pedido' => now()->format('Y-m-d H:i:s'),
                    ],
                ],
            ], 200),
            'https://external.test/produtos/*' => Http::response(['data' => []], 200),
        ]);

        $response = $this->getJson('/api/v1/get-api-orders');

        $response->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('new_orders', 0);

        $this->assertDatabaseHas('orders', [
            'order_id' => 'ORD-300',
            'order_status' => 'in_progress',
        ]);
    }

    public function test_sync_preserves_existing_product_status_when_external_item_already_exists(): void
    {
        Config::set('services.external.api_url', 'https://external.test');
        Config::set('services.external.access_token', 'token');
        Config::set('services.external.secret_token', 'secret');

        $stage = Stage::query()->create([
            'stage_key' => 'production',
            'stage_name' => 'Produção',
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
            'order_id' => 'ORD-100',
            'order_sequence' => 100,
            'client_id' => 100,
            'client_name' => 'Cliente 100',
            'order_notes' => null,
            'order_date' => now(),
            'order_status' => 'in_progress',
        ]);

        Products::query()->create([
            'order_id' => 'ORD-100',
            'product_description' => 'Produto antigo',
            'product_notes' => null,
            'product_status' => 'in_progress',
            'current_stage_id' => $stage->id,
            'stage_queue_id' => $queue->id,
            'product_barcode' => 9000000001,
            'external_item_id' => 5001,
            'external_product_id' => 7001,
        ]);

        Http::fake([
            'https://external.test/pedidos/ORD-101/produtos' => Http::response([
                'data' => [
                    [
                        'id_ped_produto' => 5001,
                        'id_produto' => 8001,
                        'desc_produto' => 'Produto atualizado',
                        'qtde_produto' => '3.0000',
                        'current_stage_id' => $stage->id,
                        'stage_queue_id' => $queue->id,
                    ],
                ],
            ], 200),
            'https://external.test/produtos/8001' => Http::response([
                'data' => [
                    'imagens' => [
                        ['url' => 'https://cdn.test/produto-8001.jpg'],
                    ],
                ],
            ], 200),
            'https://external.test/pedidos*' => Http::response([
                'data' => [
                    [
                        'id_ped' => 'ORD-101',
                        'id_pedido' => 101,
                        'id_cliente' => 101,
                        'nome_cliente' => 'Cliente 101',
                        'data_cad_pedido' => now()->format('Y-m-d H:i:s'),
                    ],
                ],
            ], 200),
        ]);

        $response = $this->getJson('/api/v1/get-api-orders');

        $response->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('new_orders', 1);

        $this->assertDatabaseHas('products', [
            'external_item_id' => 5001,
            'product_status' => 'in_progress',
            'product_quantity' => '3.0000',
            'product_image_url' => 'https://cdn.test/produto-8001.jpg',
        ]);
    }

    public function test_sync_saves_vhsys_order_notes_separately_from_internal_notes(): void
    {
        Config::set('services.external.api_url', 'https://external.test');
        Config::set('services.external.access_token', 'token');
        Config::set('services.external.secret_token', 'secret');

        $stage = Stage::query()->create([
            'stage_key' => 'production',
            'stage_name' => 'ProduÃ§Ã£o',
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

        Http::fake([
            'https://external.test/pedidos?*' => Http::response([
                'data' => [
                    [
                        'id_ped' => 'ORD-201',
                        'id_pedido' => 201,
                        'id_cliente' => 201,
                        'nome_cliente' => 'Cliente 201',
                        'data_cad_pedido' => now()->format('Y-m-d H:i:s'),
                    ],
                ],
            ], 200),
            'https://external.test/pedidos/ORD-201' => Http::response([
                'data' => [
                    'obs_pedido' => 'Observacao da VHSYS',
                ],
            ], 200),
            'https://external.test/pedidos/ORD-201/produtos' => Http::response([
                'data' => [
                    [
                        'id_ped_produto' => 6201,
                        'id_produto' => 8201,
                        'desc_produto' => 'Produto com foto',
                        'qtde_produto' => '2.5000',
                    ],
                ],
            ], 200),
            'https://external.test/produtos/8201' => Http::response([
                'data' => [
                    'imagens' => [
                        ['url' => 'https://cdn.test/produto-8201.jpg'],
                    ],
                ],
            ], 200),
        ]);

        $response = $this->getJson('/api/v1/get-api-orders');

        $response->assertOk()
            ->assertJsonPath('status', 'success');

        $this->assertDatabaseHas('orders', [
            'order_id' => 'ORD-201',
            'order_notes' => null,
            'vhsys_order_notes' => 'Observacao da VHSYS',
        ]);

        $this->assertDatabaseHas('products', [
            'external_item_id' => 6201,
            'product_quantity' => '2.5000',
            'product_image_url' => 'https://cdn.test/produto-8201.jpg',
        ]);
    }

    public function test_preview_vhsys_order_update_returns_only_new_items(): void
    {
        Config::set('services.external.api_url', 'https://external.test');
        Config::set('services.external.access_token', 'token');
        Config::set('services.external.secret_token', 'secret');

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
            'order_id' => 'ORD-500',
            'order_sequence' => 500,
            'client_id' => 500,
            'client_name' => 'Cliente 500',
            'order_notes' => null,
            'order_date' => now(),
            'order_status' => 'in_progress',
        ]);

        Products::query()->create([
            'order_id' => 'ORD-500',
            'product_description' => 'Produto existente',
            'product_status' => 'in_progress',
            'current_stage_id' => $stage->id,
            'stage_queue_id' => $queue->id,
            'product_barcode' => 9100000001,
            'external_item_id' => 9101,
            'external_product_id' => 9201,
        ]);

        Http::fake([
            'https://external.test/pedidos/ORD-500' => Http::response([
                'data' => [
                    'obs_pedido' => 'Observacao atualizada no VHSYS',
                ],
            ], 200),
            'https://external.test/pedidos/ORD-500/produtos' => Http::response([
                'data' => [
                    [
                        'id_ped_produto' => 9101,
                        'id_produto' => 9201,
                        'desc_produto' => 'Produto existente alterado no VHSYS',
                        'qtde_produto' => '1.0000',
                    ],
                    [
                        'id_ped_produto' => 9102,
                        'id_produto' => 9202,
                        'desc_produto' => 'Produto novo',
                        'qtde_produto' => '2.0000',
                    ],
                ],
            ], 200),
            'https://external.test/produtos/*' => Http::response(['data' => []], 200),
        ]);

        $response = $this->postJson('/api/v1/orders/ORD-500/refresh-vhsys/preview');

        $response->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.new_items_count', 1)
            ->assertJsonPath('data.new_items.0.external_item_id', 9102)
            ->assertJsonPath('data.vhsys_order_notes', 'Observacao atualizada no VHSYS');

        $this->assertDatabaseHas('products', [
            'external_item_id' => 9101,
            'product_description' => 'Produto existente',
            'product_status' => 'in_progress',
        ]);

        $this->assertDatabaseHas('orders', [
            'order_id' => 'ORD-500',
            'vhsys_order_notes' => 'Observacao atualizada no VHSYS',
        ]);
    }

    public function test_add_vhsys_new_items_creates_only_missing_items_inside_existing_order(): void
    {
        Config::set('services.external.api_url', 'https://external.test');
        Config::set('services.external.access_token', 'token');
        Config::set('services.external.secret_token', 'secret');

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
            'order_id' => 'ORD-501',
            'order_sequence' => 501,
            'client_id' => 501,
            'client_name' => 'Cliente 501',
            'order_notes' => null,
            'order_date' => now(),
            'order_status' => 'in_progress',
        ]);

        Products::query()->create([
            'order_id' => 'ORD-501',
            'product_description' => 'Produto em producao',
            'product_status' => 'in_progress',
            'current_stage_id' => $stage->id,
            'stage_queue_id' => $queue->id,
            'product_barcode' => 9300000001,
            'external_item_id' => 9301,
            'external_product_id' => 9401,
        ]);

        Http::fake([
            'https://external.test/pedidos/ORD-501' => Http::response([
                'data' => [
                    'obs_pedido' => 'Observacao confirmada no VHSYS',
                ],
            ], 200),
            'https://external.test/pedidos/ORD-501/produtos' => Http::response([
                'data' => [
                    [
                        'id_ped_produto' => 9301,
                        'id_produto' => 9401,
                        'desc_produto' => 'Produto em producao alterado',
                        'qtde_produto' => '1.0000',
                    ],
                    [
                        'id_ped_produto' => 9302,
                        'id_produto' => 9402,
                        'desc_produto' => 'Produto novo confirmado',
                        'qtde_produto' => '4.0000',
                    ],
                ],
            ], 200),
            'https://external.test/produtos/*' => Http::response(['data' => []], 200),
        ]);

        $response = $this->postJson('/api/v1/orders/ORD-501/refresh-vhsys/add-items', [
            'external_item_ids' => [9301, 9302],
        ]);

        $response->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.added_items_count', 1)
            ->assertJsonPath('data.added_items.0.external_item_id', 9302)
            ->assertJsonPath('data.skipped_existing_external_item_ids.0', 9301)
            ->assertJsonPath('data.vhsys_order_notes', 'Observacao confirmada no VHSYS');

        $this->assertDatabaseHas('products', [
            'external_item_id' => 9301,
            'product_description' => 'Produto em producao',
            'product_status' => 'in_progress',
        ]);

        $this->assertDatabaseHas('products', [
            'external_item_id' => 9302,
            'product_description' => 'Produto novo confirmado',
            'product_status' => 'pending',
            'current_stage_id' => $stage->id,
            'stage_queue_id' => $queue->id,
        ]);

        $this->assertDatabaseHas('orders', [
            'order_id' => 'ORD-501',
            'vhsys_order_notes' => 'Observacao confirmada no VHSYS',
        ]);

        $secondResponse = $this->postJson('/api/v1/orders/ORD-501/refresh-vhsys/add-items', [
            'external_item_ids' => [9302],
        ]);

        $secondResponse->assertOk()
            ->assertJsonPath('data.added_items_count', 0)
            ->assertJsonPath('data.skipped_existing_external_item_ids.0', 9302);

        $this->assertSame(1, Products::query()->where('external_item_id', 9302)->count());
    }
}
