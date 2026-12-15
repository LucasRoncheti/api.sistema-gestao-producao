<?php

namespace Tests\Feature;

use App\Models\ProdutoVhsys;
use App\Models\Stage;
use App\Models\StockSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProdutosVhsysSyncTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Sanctum::actingAs(User::factory()->create(['role' => 'admin', 'status' => true]));
    }

    public function test_operator_product_listing_does_not_expose_prices(): void
    {
        $stage = Stage::query()->create(['stage_key' => 'consulta', 'stage_name' => 'Consulta', 'active' => true]);
        StockSetting::current()->responsibleStages()->sync([
            $stage->id => ['permission' => StockSetting::PERMISSION_VIEW, 'can_view' => true],
        ]);
        $operator = User::factory()->create(['role' => 'operator', 'status' => true]);
        $operator->stages()->attach($stage->id, ['active' => true]);
        Sanctum::actingAs($operator);
        ProdutoVhsys::query()->create([
            'id_vhsys' => 999,
            'nome' => 'Produto sem preço para operador',
            'preco_venda' => 250,
            'preco_custo' => 100,
            'dados_json' => ['preco_produto' => 250, 'nested' => ['valor_custo_produto' => 100]],
            'stock_type' => 'product',
        ]);

        $this->getJson('/api/v1/produtos-vhsys')
            ->assertOk()
            ->assertJsonMissingPath('data.0.preco_venda')
            ->assertJsonMissingPath('data.0.preco_custo')
            ->assertJsonMissingPath('data.0.dados_json.preco_produto')
            ->assertJsonMissingPath('data.0.dados_json.nested.valor_custo_produto');

        Sanctum::actingAs(User::factory()->create(['role' => 'admin', 'status' => true]));
        $this->getJson('/api/v1/produtos-vhsys')
            ->assertOk()
            ->assertJsonPath('data.0.preco_venda', '250.0000')
            ->assertJsonPath('data.0.preco_custo', '100.0000');
    }

    public function test_stock_operator_can_only_view_summary_and_control_product_stock(): void
    {
        $stage = Stage::query()->create(['stage_key' => 'estoque', 'stage_name' => 'Estoque', 'active' => true]);
        StockSetting::query()->create(['responsible_stage_id' => $stage->id]);
        $operator = User::factory()->create(['role' => 'operator', 'status' => true]);
        $operator->stages()->attach($stage->id, ['active' => true]);
        Sanctum::actingAs($operator);
        $product = ProdutoVhsys::query()->create([
            'id_vhsys' => 991,
            'codigo' => 'COD-991',
            'nome' => 'Cadeira operador',
            'descricao' => 'Conferir embalagem antes da saída.',
            'preco_venda' => 999,
            'preco_custo' => 500,
            'estoque_informado' => 2,
            'dados_json' => ['marca_produto' => 'Restrita'],
            'stock_type' => 'product',
        ]);

        $response = $this->getJson('/api/v1/produtos-vhsys')->assertOk();
        $this->assertSame([
            'id',
            'id_vhsys',
            'nome',
            'descricao',
            'estoque_informado',
            'ativo',
            'thumbnail_url',
            'manufacturing_quantity',
            'variations',
        ], array_keys($response->json('data.0')));
        $response
            ->assertJsonPath('data.0.nome', 'Cadeira operador')
            ->assertJsonPath('data.0.descricao', 'Conferir embalagem antes da saída.')
            ->assertJsonMissingPath('data.0.thumbnail_path')
            ->assertJsonMissingPath('data.0.codigo')
            ->assertJsonMissingPath('data.0.dados_json')
            ->assertJsonMissingPath('data.0.preco_venda');

        $this->postJson('/api/v1/produtos-vhsys', [
            'desc_produto' => 'Cadeira operador',
            'unidade_produto' => 'UN',
            'status_produto' => 'Ativo',
        ])->assertForbidden();
        $this->getJson("/api/v1/produtos-vhsys/{$product->id}")->assertForbidden();
        $this->putJson("/api/v1/produtos-vhsys/{$product->id}", [])->assertForbidden();
        $this->deleteJson("/api/v1/produtos-vhsys/{$product->id}")->assertForbidden();
        $this->postJson('/api/v1/produtos-vhsys/sincronizar')->assertForbidden();

        $variation = $product->variations()->where('is_default', true)->firstOrFail();
        $this->postJson('/api/v1/stock/movements', [
            'item_type' => 'product',
            'item_id' => $product->id,
            'variation_id' => $variation->id,
            'movement_type' => 'entry',
            'quantity' => 3,
        ])->assertCreated()
            ->assertJsonPath('data.new_stock', '5.0000')
            ->assertJsonPath('data.item_code', null);
    }

    public function test_sincronizacao_atualiza_produto_arquivado_sem_restaura_lo(): void
    {
        Config::set('services.external.api_url', 'https://vhsys.test');
        Config::set('services.external.access_token', 'token');
        Config::set('services.external.secret_token', 'secret');
        $product = ProdutoVhsys::query()->create(['id_vhsys' => 77, 'nome' => 'Nome antigo', 'dados_json' => [], 'stock_type' => 'product']);
        $product->delete();

        Http::fake(['https://vhsys.test/produtos*' => Http::response(['data' => [[
            'id_produto' => 77,
            'desc_produto' => 'Nome atualizado',
        ]]], 200)]);

        $this->postJson('/api/v1/produtos-vhsys/sincronizar')
            ->assertOk()
            ->assertJsonPath('data.atualizados', 1);

        $archived = ProdutoVhsys::onlyTrashed()->findOrFail($product->id);
        $this->assertSame('Nome atualizado', $archived->nome);
        $this->assertNotNull($archived->deleted_at);
    }

    public function test_sincronizar_produtos_vhsys_insere_e_atualiza_produtos(): void
    {
        Config::set('services.external.api_url', 'https://vhsys.test');
        Config::set('services.external.access_token', 'token');
        Config::set('services.external.secret_token', 'secret');

        ProdutoVhsys::query()->create([
            'id_vhsys' => 10,
            'codigo' => 'OLD',
            'nome' => 'Nome antigo',
            'dados_json' => ['id_produto' => 10],
            'sincronizado_em' => now()->subDay(),
        ]);

        Http::fake([
            'https://vhsys.test/produtos*' => Http::response([
                'data' => [
                    [
                        'id_produto' => 10,
                        'cod_produto' => 'COD-10',
                        'desc_produto' => 'Produto atualizado',
                        'preco_produto' => '1.234,56',
                        'estoque_produto' => '12.500000',
                        'valor_custo_produto' => '456.780000',
                        'marca_produto' => 'Marca A',
                    ],
                    [
                        'id_produto' => 20,
                        'cod_produto' => 'COD-20',
                        'desc_produto' => 'Produto novo',
                        'unidade' => 'UN',
                        'estoque_produto' => '7',
                    ],
                    [
                        'id_registro' => 30,
                        'cod_produto' => '',
                        'desc_produto' => 'Produto sem codigo',
                        'status_produto' => 'Ativo',
                        'obs_produto' => 'Observacao VHSYS',
                    ],
                ],
            ], 200),
        ]);

        $response = $this->postJson('/api/v1/produtos-vhsys/sincronizar');

        $response->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.inseridos', 2)
            ->assertJsonPath('data.atualizados', 1);

        $this->assertDatabaseHas('produtos_vhsys', [
            'id_vhsys' => 10,
            'codigo' => 'COD-10',
            'nome' => 'Produto atualizado',
            'preco_venda' => 1234.56,
            'preco_custo' => 456.78,
            'estoque_informado' => 12.5,
            'marca' => 'Marca A',
        ]);

        $this->assertDatabaseHas('produtos_vhsys', [
            'id_vhsys' => 20,
            'codigo' => 'COD-20',
            'nome' => 'Produto novo',
            'unidade' => 'UN',
            'estoque_informado' => 7,
        ]);

        $this->assertDatabaseHas('produtos_vhsys', [
            'id_vhsys' => 30,
            'codigo' => null,
            'nome' => 'Produto sem codigo',
            'descricao' => 'Observacao VHSYS',
            'ativo' => true,
        ]);

        $this->assertNotNull(ProdutoVhsys::query()->where('id_vhsys', 20)->value('sincronizado_em'));
        $this->assertSame('Produto novo', ProdutoVhsys::query()->where('id_vhsys', 20)->first()->dados_json['desc_produto']);
    }

    public function test_sincronizar_produtos_vhsys_inclui_variacoes_aninhadas(): void
    {
        Config::set('services.external.api_url', 'https://vhsys.test');
        Config::set('services.external.access_token', 'token');
        Config::set('services.external.secret_token', 'secret');

        Http::fake([
            'https://vhsys.test/produtos*' => Http::response([
                'data' => [
                    [
                        'id_produto' => 100,
                        'cod_produto' => 'PAI-100',
                        'desc_produto' => 'Produto variado',
                        'estoque_produto' => '0',
                        'variacoes' => [
                            [
                                'id_produto' => 101,
                                'cod_produto' => 'VAR-101',
                                'desc_produto' => 'Produto variado - Azul',
                                'estoque_produto' => '3',
                            ],
                            [
                                'id_registro' => 102,
                                'cod_produto' => 'VAR-102',
                                'desc_produto' => 'Produto variado - Preto',
                                'estoque_produto' => '4',
                            ],
                        ],
                    ],
                ],
            ], 200),
        ]);

        $response = $this->postJson('/api/v1/produtos-vhsys/sincronizar');

        $response->assertOk()
            ->assertJsonPath('data.total_vhsys', 3)
            ->assertJsonPath('data.inseridos', 3)
            ->assertJsonPath('data.ignorados', 0);

        $this->assertDatabaseHas('produtos_vhsys', [
            'id_vhsys' => 101,
            'codigo' => 'VAR-101',
            'nome' => 'Produto variado - Azul',
            'estoque_informado' => 3,
        ]);

        $this->assertDatabaseHas('produtos_vhsys', [
            'id_vhsys' => 102,
            'codigo' => 'VAR-102',
            'nome' => 'Produto variado - Preto',
            'estoque_informado' => 4,
        ]);
    }

    public function test_sincronizar_produtos_vhsys_percorre_paginas_por_offset(): void
    {
        Config::set('services.external.api_url', 'https://vhsys.test');
        Config::set('services.external.access_token', 'token');
        Config::set('services.external.secret_token', 'secret');
        Config::set('services.external.partner_token', 'partner');

        Http::fake(function ($request) {
            parse_str(parse_url($request->url(), PHP_URL_QUERY) ?: '', $query);

            $offset = (int) ($query['offset'] ?? 0);
            $limit = (int) ($query['limit'] ?? 250);
            $total = 501;
            $start = $offset + 1;
            $end = min($offset + $limit, $total);
            $items = [];

            for ($id = $start; $id <= $end; $id++) {
                $items[] = [
                    'id_produto' => $id,
                    'cod_produto' => 'COD-'.$id,
                    'desc_produto' => 'Produto '.$id,
                    'estoque_produto' => (string) $id,
                ];
            }

            return Http::response([
                'paging' => [
                    'total_count' => $total,
                    'total' => count($items),
                    'offset' => $offset,
                    'limit' => $limit,
                ],
                'data' => $items,
            ], 200);
        });

        $response = $this->postJson('/api/v1/produtos-vhsys/sincronizar');

        $response->assertOk()
            ->assertJsonPath('data.total_vhsys', 501)
            ->assertJsonPath('data.inseridos', 501);

        $this->assertSame(501, ProdutoVhsys::query()->count());
        $this->assertDatabaseHas('produtos_vhsys', [
            'id_vhsys' => 501,
            'codigo' => 'COD-501',
            'estoque_informado' => 501,
        ]);

        Http::assertSentCount(3);
        Http::assertSent(fn ($request) => str_contains($request->url(), 'offset=0'));
        Http::assertSent(fn ($request) => str_contains($request->url(), 'offset=250'));
        Http::assertSent(fn ($request) => str_contains($request->url(), 'offset=500'));
        Http::assertSent(fn ($request) => $request->hasHeader('partner-token', 'partner'));
    }

    public function test_sincronizar_produtos_vhsys_usa_total_geral_e_offset_pelo_retorno_real(): void
    {
        Config::set('services.external.api_url', 'https://vhsys.test');
        Config::set('services.external.access_token', 'token');
        Config::set('services.external.secret_token', 'secret');

        Http::fake(function ($request) {
            parse_str(parse_url($request->url(), PHP_URL_QUERY) ?: '', $query);

            $offset = (int) ($query['offset'] ?? 0);
            $total = 120;
            $pageSize = min(50, $total - $offset);
            $items = [];

            for ($index = 1; $index <= $pageSize; $index++) {
                $id = $offset + $index;
                $items[] = [
                    'id_produto' => $id,
                    'cod_produto' => 'COD-'.$id,
                    'desc_produto' => 'Produto '.$id,
                    'estoque_produto' => (string) $id,
                ];
            }

            return Http::response([
                'code' => 200,
                'status' => 'success',
                'paging' => [
                    'total_count' => $pageSize,
                    'total' => $total,
                    'offset' => $offset,
                    'limit' => 0,
                    'limit_max' => 250,
                ],
                'data' => $items,
            ], 200);
        });

        $response = $this->postJson('/api/v1/produtos-vhsys/sincronizar');

        $response->assertOk()
            ->assertJsonPath('data.total_vhsys', 120)
            ->assertJsonPath('data.inseridos', 120);

        $this->assertSame(120, ProdutoVhsys::query()->count());
        Http::assertSentCount(3);
        Http::assertSent(fn ($request) => str_contains($request->url(), 'offset=0'));
        Http::assertSent(fn ($request) => str_contains($request->url(), 'offset=50'));
        Http::assertSent(fn ($request) => str_contains($request->url(), 'offset=100'));
    }

    public function test_listar_produtos_vhsys_busca_por_id_vhsys_e_retorna_estoque(): void
    {
        ProdutoVhsys::query()->create([
            'id_vhsys' => 37757468,
            'codigo' => '497',
            'nome' => 'Aces Div Ponteira',
            'estoque_informado' => 12.5,
            'dados_json' => ['id_produto' => 37757468],
            'sincronizado_em' => now(),
        ]);

        ProdutoVhsys::query()->create([
            'id_vhsys' => 20,
            'codigo' => 'COD-20',
            'nome' => 'Outro produto',
            'dados_json' => ['id_produto' => 20],
            'sincronizado_em' => now(),
        ]);

        $response = $this->getJson('/api/v1/produtos-vhsys?search=37757468');

        $response->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id_vhsys', 37757468)
            ->assertJsonPath('data.0.estoque_informado', '12.5000');
    }
}
