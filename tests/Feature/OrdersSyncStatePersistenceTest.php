<?php

namespace Tests\Feature;

use App\Models\Orders;
use App\Models\Products;
use App\Models\Stage;
use App\Models\StageQueue;
use App\Models\StageQueueStage;
use App\Models\User;
use App\Models\VhsysOrderSyncCandidate;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OrdersSyncStatePersistenceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
    }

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
                        'status_pedido' => 'Em Andamento',
                    ],
                ],
            ], 200),
            'https://external.test/produtos/*' => Http::response(['data' => []], 200),
        ]);

        $response = $this->postJson('/api/v1/orders/sync-vhsys');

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
                        [
                            'foto_thumb' => 'https://cdn.test/produto-8001-thumb.jpg',
                            'foto_grande' => 'https://cdn.test/produto-8001.jpg',
                        ],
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
                        'status_pedido' => 'Em Andamento',
                    ],
                ],
            ], 200),
        ]);

        $response = $this->postJson('/api/v1/orders/sync-vhsys');

        $response->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('new_orders', 1);

        $this->assertDatabaseHas('products', [
            'external_item_id' => 5001,
            'product_status' => 'in_progress',
            'product_quantity' => '3.0000',
            'product_image_url' => 'https://cdn.test/produto-8001-thumb.jpg',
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
                        'status_pedido' => ' Em   Andamento ',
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

        $response = $this->postJson('/api/v1/orders/sync-vhsys');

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

    public function test_general_sync_imports_only_em_andamento_status(): void
    {
        Config::set('services.external.api_url', 'https://external.test');
        [$stage, $queue] = $this->createInitialFlow();

        Http::fake([
            'https://external.test/pedidos?*' => Http::response(['data' => [
                ['id_ped' => 'ORD-601', 'id_pedido' => 601, 'id_cliente' => 1, 'nome_cliente' => 'Aceito', 'data_cad_pedido' => now()->format('Y-m-d H:i:s'), 'status_pedido' => '  EM   ANDAMENTO '],
                ['id_ped' => 'ORD-602', 'id_pedido' => 602, 'id_cliente' => 2, 'nome_cliente' => 'Ignorado', 'data_cad_pedido' => now()->format('Y-m-d H:i:s'), 'status_pedido' => 'Concluido'],
                ['id_ped' => 'ORD-603', 'id_pedido' => 603, 'id_cliente' => 3, 'nome_cliente' => 'Sem status', 'data_cad_pedido' => now()->format('Y-m-d H:i:s')],
            ]], 200),
            'https://external.test/pedidos/ORD-601' => Http::response(['data' => ['obs_pedido' => 'ok']], 200),
            'https://external.test/pedidos/ORD-601/produtos' => Http::response(['data' => [[
                'id_ped_produto' => 9601, 'id_produto' => 9701, 'desc_produto' => 'Produto', 'qtde_produto' => 1,
                'current_stage_id' => $stage->id, 'stage_queue_id' => $queue->id,
            ]]], 200),
            'https://external.test/produtos/*' => Http::response(['data' => []], 200),
        ]);

        $this->postJson('/api/v1/orders/sync-vhsys')->assertOk()
            ->assertJsonPath('total_from_api', 3)
            ->assertJsonPath('ignored_by_status', 2)
            ->assertJsonPath('saved_or_updated', 1);

        $this->assertDatabaseHas('orders', ['order_id' => 'ORD-601']);
        $this->assertDatabaseMissing('orders', ['order_id' => 'ORD-602']);
        $this->assertDatabaseMissing('orders', ['order_id' => 'ORD-603']);
    }

    public function test_general_sync_imports_missing_old_and_new_orders_across_vhsys_pages(): void
    {
        Config::set('services.external.api_url', 'https://external.test');
        [$stage, $queue] = $this->createInitialFlow();

        Orders::query()->create([
            'order_id' => 'ORD-900',
            'order_sequence' => 900,
            'client_id' => 9,
            'client_name' => 'Já importado',
            'order_date' => now(),
            'order_status' => 'pending',
        ]);

        Http::fake(function ($request) use ($stage, $queue) {
            $url = $request->url();

            if (str_ends_with($url, '/pedidos/ORD-500/produtos') || str_ends_with($url, '/pedidos/ORD-901/produtos')) {
                return Http::response(['data' => [[
                    'id_ped_produto' => str_contains($url, 'ORD-500') ? 5001 : 9011,
                    'id_produto' => str_contains($url, 'ORD-500') ? 5501 : 9901,
                    'desc_produto' => 'Produto',
                    'qtde_produto' => 1,
                    'current_stage_id' => $stage->id,
                    'stage_queue_id' => $queue->id,
                ]]], 200);
            }

            if (preg_match('#/pedidos/(ORD-500|ORD-901)$#', $url)) {
                return Http::response(['data' => []], 200);
            }

            if (str_contains($url, '/produtos/')) {
                return Http::response(['data' => []], 200);
            }

            $offset = (int) ($request->data()['offset'] ?? 0);
            if ($offset === 0) {
                return Http::response([
                    'paging' => ['total_count' => 3, 'offset' => 0, 'limit' => 250],
                    'data' => [
                        ['id_ped' => 'ORD-901', 'id_pedido' => 901, 'id_cliente' => 901, 'nome_cliente' => 'Novo', 'data_cad_pedido' => now()->format('Y-m-d H:i:s'), 'status_pedido' => 'Em Andamento'],
                        ['id_ped' => 'ORD-900', 'id_pedido' => 900, 'id_cliente' => 900, 'nome_cliente' => 'Existente', 'data_cad_pedido' => now()->format('Y-m-d H:i:s'), 'status_pedido' => 'Em Andamento'],
                    ],
                ], 200);
            }

            return Http::response([
                'paging' => ['total_count' => 3, 'offset' => 2, 'limit' => 250],
                'data' => [
                    ['id_ped' => 'ORD-500', 'id_pedido' => 500, 'id_cliente' => 500, 'nome_cliente' => 'Antigo ausente', 'data_cad_pedido' => now()->format('Y-m-d H:i:s'), 'status_pedido' => 'Em Andamento'],
                ],
            ], 200);
        });

        $this->postJson('/api/v1/orders/sync-vhsys')
            ->assertOk()
            ->assertJsonPath('total_from_api', 3)
            ->assertJsonPath('new_orders', 2)
            ->assertJsonPath('saved_or_updated', 2);

        $this->assertDatabaseHas('orders', ['order_id' => 'ORD-500', 'order_sequence' => 500]);
        $this->assertDatabaseHas('orders', ['order_id' => 'ORD-901', 'order_sequence' => 901]);
        $this->assertSame(1, Orders::query()->where('order_id', 'ORD-900')->count());
    }

    public function test_general_sync_promotes_queued_order_when_status_changes_to_em_andamento(): void
    {
        Config::set('services.external.api_url', 'https://external.test');
        [$stage, $queue] = $this->createInitialFlow();
        $listCalls = 0;

        Http::fake(function ($request) use ($stage, $queue, &$listCalls) {
            $url = $request->url();

            if (str_ends_with($url, '/pedidos/ORD-400/produtos')) {
                return Http::response(['data' => [[
                    'id_ped_produto' => 4001, 'id_produto' => 4401, 'desc_produto' => 'Produto liberado', 'qtde_produto' => 1,
                    'current_stage_id' => $stage->id, 'stage_queue_id' => $queue->id,
                ]]], 200);
            }

            if (str_ends_with($url, '/pedidos/ORD-400')) {
                return Http::response(['data' => [
                    'id_ped' => 'ORD-400', 'id_pedido' => 400, 'id_cliente' => 4, 'nome_cliente' => 'Cliente atualizado',
                    'data_cad_pedido' => now()->format('Y-m-d H:i:s'), 'status_pedido' => 'Em Andamento',
                ]], 200);
            }

            if (str_contains($url, '/produtos/')) {
                return Http::response(['data' => []], 200);
            }

            $listCalls++;

            return Http::response([
                'paging' => ['total_count' => $listCalls === 1 ? 1 : 0],
                'data' => $listCalls === 1 ? [[
                    'id_ped' => 'ORD-400', 'id_pedido' => 400, 'id_cliente' => 4, 'nome_cliente' => 'Cliente antigo',
                    'data_cad_pedido' => now()->format('Y-m-d H:i:s'), 'status_pedido' => 'Em Aberto',
                ]] : [],
            ], 200);
        });

        $this->postJson('/api/v1/orders/sync-vhsys')
            ->assertOk()
            ->assertJsonPath('full_scan', true)
            ->assertJsonPath('queue_pending', 1)
            ->assertJsonPath('saved_or_updated', 0);

        $this->assertDatabaseMissing('orders', ['order_id' => 'ORD-400']);
        $this->assertDatabaseHas('vhsys_order_sync_candidates', ['external_order_id' => 'ORD-400']);

        $this->postJson('/api/v1/orders/sync-vhsys')
            ->assertOk()
            ->assertJsonPath('full_scan', false)
            ->assertJsonPath('queue_checked', 1)
            ->assertJsonPath('queue_promoted', 1)
            ->assertJsonPath('queue_pending', 0)
            ->assertJsonPath('saved_or_updated', 1);

        $this->assertDatabaseHas('orders', ['order_id' => 'ORD-400', 'client_name' => 'Cliente atualizado']);
        $this->assertDatabaseMissing('vhsys_order_sync_candidates', ['external_order_id' => 'ORD-400']);
        $this->assertSame(0, VhsysOrderSyncCandidate::query()->count());
    }

    public function test_individual_refresh_updates_adds_and_marks_removed_without_resetting_production(): void
    {
        Config::set('services.external.api_url', 'https://external.test');
        [$stage, $queue] = $this->createInitialFlow();
        Orders::query()->create([
            'order_id' => 'ORD-700', 'order_sequence' => 700, 'client_id' => 7, 'client_name' => 'Antigo',
            'order_date' => now(), 'order_status' => 'in_progress',
        ]);
        Products::query()->create([
            'order_id' => 'ORD-700', 'product_description' => 'Em producao', 'product_quantity' => 2,
            'product_status' => 'in_progress', 'current_stage_id' => $stage->id, 'stage_queue_id' => $queue->id,
            'product_barcode' => 9801, 'external_item_id' => 9801,
        ]);
        Products::query()->create([
            'order_id' => 'ORD-700', 'product_description' => 'Removido', 'product_quantity' => 1,
            'product_status' => 'done', 'current_stage_id' => $stage->id, 'stage_queue_id' => $queue->id,
            'product_barcode' => 9802, 'external_item_id' => 9802,
        ]);
        foreach ([9801, 9804] as $historicalId) {
            (new Products)->forceFill([
                'order_id' => 'ORD-700', 'product_description' => 'Item histórico', 'product_quantity' => 5,
                'product_status' => 'done', 'product_barcode' => 10000 + $historicalId,
                'original_external_item_id' => $historicalId,
            ])->save();
        }

        Http::fake([
            'https://external.test/pedidos/ORD-700' => Http::response(['data' => [
                'id_cliente' => 8, 'nome_cliente' => 'Cliente novo', 'cidade_cliente' => 'Curitiba',
                'nome_transportadora' => 'Transportes X', 'numero_nota_fiscal' => 'NF-10',
                'data_cad_pedido' => now()->format('Y-m-d H:i:s'), 'status_pedido' => 'Em Andamento',
                'valor_total_pedido' => '1.234,56', 'obs_pedido' => 'Nova observacao',
            ]], 200),
            'https://external.test/pedidos/ORD-700/produtos' => Http::response(['data' => [
                ['id_ped_produto' => 9801, 'id_produto' => 9901, 'desc_produto' => 'Descricao atualizada', 'qtde_produto' => 3],
                ['id_ped_produto' => 9803, 'id_produto' => 9903, 'desc_produto' => 'Produto novo', 'qtde_produto' => 4],
                ['id_ped_produto' => 9804, 'id_produto' => 9904, 'desc_produto' => 'Item histórico no VHSYS', 'qtde_produto' => 2],
            ]], 200),
            'https://external.test/produtos/*' => Http::response(['data' => []], 200),
        ]);

        $this->postJson('/api/v1/orders/ORD-700/refresh-vhsys')->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.added.0', 9803)
            ->assertJsonPath('data.removed.0', 9802);

        $this->assertDatabaseHas('orders', ['order_id' => 'ORD-700', 'client_name' => 'Cliente novo', 'client_city' => 'Curitiba', 'order_status' => 'in_progress', 'order_total' => '1234.56']);
        $this->assertDatabaseHas('products', ['external_item_id' => 9801, 'product_description' => 'Descricao atualizada', 'product_quantity' => '3.0000', 'product_status' => 'in_progress', 'current_stage_id' => $stage->id]);
        $this->assertDatabaseHas('products', ['external_item_id' => 9802, 'product_status' => 'done', 'is_removed' => true]);
        $this->assertDatabaseHas('products', ['external_item_id' => 9803, 'product_status' => 'pending']);
        foreach ([9801, 9804] as $historicalId) {
            $this->assertDatabaseHas('products', [
                'external_item_id' => null, 'original_external_item_id' => $historicalId,
                'product_description' => 'Item histórico', 'product_quantity' => 5,
                'product_status' => 'done', 'is_removed' => false,
            ]);
        }
        $this->assertDatabaseMissing('products', ['external_item_id' => 9804]);
    }

    public function test_individual_refresh_rolls_back_on_started_quantity_reduction(): void
    {
        Config::set('services.external.api_url', 'https://external.test');
        [$stage, $queue] = $this->createInitialFlow();
        Orders::query()->create(['order_id' => 'ORD-701', 'order_sequence' => 701, 'client_id' => 7, 'client_name' => 'Original', 'order_date' => now(), 'order_status' => 'in_progress']);
        Products::query()->create(['order_id' => 'ORD-701', 'product_description' => 'Iniciado', 'product_quantity' => 5, 'product_status' => 'in_progress', 'current_stage_id' => $stage->id, 'stage_queue_id' => $queue->id, 'product_barcode' => 9811, 'external_item_id' => 9811]);
        Http::fake([
            'https://external.test/pedidos/ORD-701' => Http::response(['data' => ['id_cliente' => 8, 'nome_cliente' => 'Nao deve salvar', 'data_cad_pedido' => now()->format('Y-m-d H:i:s')]], 200),
            'https://external.test/pedidos/ORD-701/produtos' => Http::response(['data' => [['id_ped_produto' => 9811, 'desc_produto' => 'Alterado', 'qtde_produto' => 2]]], 200),
        ]);

        $this->postJson('/api/v1/orders/ORD-701/refresh-vhsys')->assertStatus(409)
            ->assertJsonPath('status', 'conflict')
            ->assertJsonPath('data.conflicts.0.external_item_id', 9811);
        $this->assertDatabaseHas('orders', ['order_id' => 'ORD-701', 'client_name' => 'Original']);
        $this->assertDatabaseHas('products', ['external_item_id' => 9811, 'product_quantity' => '5.0000', 'product_description' => 'Iniciado']);
    }

    private function createInitialFlow(): array
    {
        $stage = Stage::query()->create(['stage_key' => 'initial', 'stage_name' => 'Inicial', 'active' => true]);
        $queue = StageQueue::query()->create(['queue_name' => 'Fila', 'active' => true]);
        StageQueueStage::query()->create(['stage_queue_id' => $queue->id, 'stage_id' => $stage->id, 'stage_order' => 1, 'active' => true]);

        return [$stage, $queue];
    }
}
