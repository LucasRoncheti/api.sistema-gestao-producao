<?php

namespace Tests\Feature;

use App\Models\ProdutoVhsys;
use App\Models\User;
use App\Services\Vhsys\VhsysClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\TestCase;

class ProdutoVhsysEditImageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Sanctum::actingAs(User::factory()->create(['role' => 'admin', 'status' => true]));
    }

    public function test_edit_accepts_zero_external_ids_as_absent_without_sending_them_to_vhsys(): void
    {
        $product = $this->product(['dados_json' => ['fornecedor_produto_id' => 0, 'id_categoria' => 0]]);
        $this->mock(VhsysClient::class, function ($mock) {
            $mock->shouldReceive('atualizarProduto')->twice()->with(777, Mockery::on(fn ($payload) => $payload['desc_produto'] === 'Nome atualizado'
                && ! array_key_exists('fornecedor_produto_id', $payload)
                && ! array_key_exists('id_categoria', $payload)
            ))->andReturn(['id_produto' => 777, 'desc_produto' => 'Nome atualizado', 'status_produto' => 'Ativo']);
        });

        foreach ([0, '0'] as $value) {
            $this->putJson("/api/v1/produtos-vhsys/{$product->id}", [
                'desc_produto' => 'Nome atualizado', 'status_produto' => 'Ativo',
                'fornecedor_produto_id' => $value, 'id_categoria' => $value,
            ])->assertOk()->assertJsonPath('data.nome', 'Nome atualizado');
        }
    }

    public function test_edit_rejects_negative_or_fractional_supplier_ids_with_a_readable_message(): void
    {
        $product = $this->product();
        $this->mock(VhsysClient::class, fn ($mock) => $mock->shouldNotReceive('atualizarProduto'));
        $this->putJson("/api/v1/produtos-vhsys/{$product->id}", [
            'desc_produto' => 'Nome atualizado', 'status_produto' => 'Ativo', 'fornecedor_produto_id' => -1,
        ])->assertUnprocessable()->assertJsonPath('errors.fornecedor_produto_id.0', 'O ID do fornecedor deve ser positivo ou ficar vazio.');
        $this->putJson("/api/v1/produtos-vhsys/{$product->id}", [
            'desc_produto' => 'Nome atualizado', 'status_produto' => 'Ativo', 'fornecedor_produto_id' => 1.5,
        ])->assertUnprocessable()->assertJsonPath('errors.fornecedor_produto_id.0', 'Informe um ID de fornecedor inteiro.');
    }

    public function test_upload_stores_a_local_image_without_changing_synced_data_or_calling_vhsys(): void
    {
        $product = $this->product(['dados_json' => ['foto_produto' => 'https://example.test/vhsys.jpg']]);
        $this->mock(VhsysClient::class, fn ($mock) => $mock->shouldNotReceive('atualizarProduto'));
        $this->post("/api/v1/produtos-vhsys/{$product->id}/image", ['image' => $this->image()])
            ->assertOk()->assertJsonPath('data.nome', 'Produto sincronizado')
            ->assertJsonPath('data.dados_json.foto_produto', 'https://example.test/vhsys.jpg')
            ->assertJsonMissingPath('data.thumbnail_path');

        $product->refresh();
        Storage::disk('public')->assertExists($product->thumbnail_path);
        $this->assertSame(Storage::disk('public')->url($product->thumbnail_path), $product->thumbnail_url);
        $this->assertSame('10.0000', $product->estoque_informado);
    }

    public function test_replacement_deletes_only_the_previous_local_image_and_removal_restores_vhsys_fallback(): void
    {
        Storage::disk('public')->put('stock/products/old.png', 'old');
        $product = $this->product(['thumbnail_path' => 'stock/products/old.png', 'dados_json' => ['foto_produto' => 'https://example.test/vhsys.jpg']]);
        $this->post("/api/v1/produtos-vhsys/{$product->id}/image", ['image' => $this->image()])->assertOk();
        $path = $product->fresh()->thumbnail_path;
        Storage::disk('public')->assertMissing('stock/products/old.png');
        Storage::disk('public')->assertExists($path);
        $this->deleteJson("/api/v1/produtos-vhsys/{$product->id}/image")->assertOk()
            ->assertJsonPath('data.thumbnail_url', null)
            ->assertJsonPath('data.dados_json.foto_produto', 'https://example.test/vhsys.jpg');
        Storage::disk('public')->assertMissing($path);
    }

    public function test_sync_and_remote_edit_preserve_the_local_image(): void
    {
        $product = $this->product(['thumbnail_path' => 'stock/products/local.png']);
        Storage::disk('public')->put($product->thumbnail_path, 'local');
        $remote = ['id_produto' => 777, 'desc_produto' => 'Novo nome', 'status_produto' => 'Ativo', 'foto_produto' => 'https://example.test/new.jpg'];
        $this->mock(VhsysClient::class, function ($mock) use ($remote) {
            $mock->shouldReceive('buscarProduto')->once()->with(777)->andReturn($remote);
            $mock->shouldReceive('atualizarProduto')->once()->with(777, Mockery::on(fn ($payload) => $payload['fornecedor_produto_id'] === 123))->andReturn($remote);
        });
        $url = Storage::disk('public')->url($product->thumbnail_path);
        $this->postJson("/api/v1/produtos-vhsys/{$product->id}/sincronizar")->assertOk()->assertJsonPath('data.thumbnail_url', $url);
        $this->putJson("/api/v1/produtos-vhsys/{$product->id}", [
            'desc_produto' => 'Novo nome', 'status_produto' => 'Ativo', 'fornecedor_produto_id' => 123,
        ])->assertOk()->assertJsonPath('data.thumbnail_url', $url);
        Storage::disk('public')->assertExists('stock/products/local.png');
    }

    public function test_invalid_upload_or_converted_product_preserves_files_and_data(): void
    {
        $product = $this->product(['thumbnail_path' => 'stock/products/original.png']);
        Storage::disk('public')->put($product->thumbnail_path, 'original');
        $this->post("/api/v1/produtos-vhsys/{$product->id}/image", ['image' => UploadedFile::fake()->create('arquivo.txt', 1, 'text/plain')], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors('image');
        $product->update(['stock_type' => 'supply']);
        $this->post("/api/v1/produtos-vhsys/{$product->id}/image", ['image' => $this->image()], ['Accept' => 'application/json'])->assertUnprocessable();
        $this->assertSame('stock/products/original.png', $product->fresh()->thumbnail_path);
        $this->assertSame(['stock/products/original.png'], Storage::disk('public')->allFiles('stock/products'));
    }

    public function test_operator_cannot_upload_or_remove_product_images(): void
    {
        $product = $this->product();
        Sanctum::actingAs(User::factory()->create(['role' => 'operator', 'status' => true]));
        $this->post("/api/v1/produtos-vhsys/{$product->id}/image", ['image' => $this->image()], ['Accept' => 'application/json'])->assertForbidden();
        $this->deleteJson("/api/v1/produtos-vhsys/{$product->id}/image")->assertForbidden();
        $this->assertNull($product->fresh()->thumbnail_path);
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_large_image_is_rejected_without_replacing_existing_file(): void
    {
        $product = $this->product(['thumbnail_path' => 'stock/products/original.png']);
        Storage::disk('public')->put($product->thumbnail_path, 'original');
        $smallImage = $this->image();
        $contents = file_get_contents($smallImage->getRealPath()).str_repeat(' ', 4 * 1024 * 1024);
        $this->post("/api/v1/produtos-vhsys/{$product->id}/image", [
            'image' => UploadedFile::fake()->createWithContent('grande.png', $contents),
        ], ['Accept' => 'application/json'])->assertUnprocessable()
            ->assertJsonPath('errors.image.0', 'A imagem deve ter no máximo 4 MB.');
        $this->assertSame('stock/products/original.png', $product->fresh()->thumbnail_path);
        Storage::disk('public')->assertExists('stock/products/original.png');
    }

    public function test_remote_failure_does_not_confirm_an_edit_locally(): void
    {
        $product = $this->product(['thumbnail_path' => 'stock/products/local.png']);
        $this->mock(VhsysClient::class, fn ($mock) => $mock->shouldReceive('atualizarProduto')->once()->andThrow(new \RuntimeException('Falha remota')));
        $this->putJson("/api/v1/produtos-vhsys/{$product->id}", [
            'desc_produto' => 'Novo nome', 'status_produto' => 'Ativo', 'fornecedor_produto_id' => 0,
        ])->assertStatus(502);
        $this->assertSame('Produto sincronizado', $product->fresh()->nome);
        $this->assertSame('stock/products/local.png', $product->fresh()->thumbnail_path);
    }

    public function test_image_migration_is_reversible_and_preserves_synced_products(): void
    {
        $product = $this->product();
        $migration = require database_path('migrations/2026_10_01_140000_add_thumbnail_path_to_produtos_vhsys.php');
        $migration->down();
        $this->assertFalse(Schema::hasColumn('produtos_vhsys', 'thumbnail_path'));
        $this->assertDatabaseHas('produtos_vhsys', ['id' => $product->id, 'id_vhsys' => 777, 'nome' => 'Produto sincronizado']);
        $migration->up();
        $this->assertTrue(Schema::hasColumn('produtos_vhsys', 'thumbnail_path'));
        $this->assertNull($product->fresh()->thumbnail_path);
    }

    public function test_clone_copies_local_image_without_sharing_the_source_file(): void
    {
        $product = $this->product(['thumbnail_path' => 'stock/products/source.png']);
        Storage::disk('public')->put($product->thumbnail_path, 'source image');
        $this->mock(VhsysClient::class, fn ($mock) => $mock->shouldReceive('criarProduto')->once()->andReturn([
            'id_produto' => 778, 'desc_produto' => 'Produto copiado', 'status_produto' => 'Ativo',
        ]));
        $this->postJson("/api/v1/produtos-vhsys/{$product->id}/clone", ['name' => 'Produto copiado'])->assertSuccessful();
        $clone = ProdutoVhsys::query()->where('id_vhsys', 778)->firstOrFail();
        $this->assertNotSame($product->thumbnail_path, $clone->thumbnail_path);
        $this->assertSame('source image', Storage::disk('public')->get($clone->thumbnail_path));
        $this->deleteJson("/api/v1/produtos-vhsys/{$clone->id}/image")->assertOk();
        Storage::disk('public')->assertExists($product->thumbnail_path);
        Storage::disk('public')->assertMissing($clone->thumbnail_path);
    }

    private function product(array $attributes = []): ProdutoVhsys
    {
        return ProdutoVhsys::query()->create($attributes + [
            'id_vhsys' => 777, 'nome' => 'Produto sincronizado', 'ativo' => true,
            'estoque_informado' => 10, 'stock_type' => 'product', 'dados_json' => [],
        ]);
    }

    private function image(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('imagem.png', base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=', true
        ));
    }
}
