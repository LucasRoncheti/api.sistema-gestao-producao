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
            'https://external.test/pedidos/ORD-101/produtos' => Http::response([
                'data' => [
                    [
                        'id_ped_produto' => 5001,
                        'id_produto' => 8001,
                        'desc_produto' => 'Produto atualizado',
                        'current_stage_id' => $stage->id,
                        'stage_queue_id' => $queue->id,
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
        ]);
    }
}

