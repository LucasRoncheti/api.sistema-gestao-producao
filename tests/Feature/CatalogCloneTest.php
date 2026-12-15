<?php

namespace Tests\Feature;

use App\Models\ProductSupplyComposition;
use App\Models\ProdutoVhsys;
use App\Models\Supply;
use App\Models\SupplyComposition;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CatalogCloneTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_copies_supply_with_variations_and_compositions_without_copying_stock(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'admin', 'status' => true]));
        Storage::fake('public');
        Storage::disk('public')->put('supplies/capa.jpg', 'imagem da capa');
        Storage::disk('public')->put('stock/supply-variations/rosa.jpg', 'imagem rosa');
        $component = Supply::query()->create([
            'name' => 'Courvin', 'unit_measure' => 'M', 'current_stock' => 50,
            'minimum_stock' => 5, 'status' => 'active',
        ]);
        $source = Supply::query()->create([
            'name' => 'Capa', 'unit_measure' => 'UN', 'current_stock' => 8,
            'minimum_stock' => 2, 'status' => 'active', 'thumbnail_path' => 'supplies/capa.jpg',
        ]);
        $pink = $source->variations()->where('is_default', true)->firstOrFail();
        $pink->update([
            'name' => 'Rosa', 'current_stock' => 5,
            'thumbnail_path' => 'stock/supply-variations/rosa.jpg',
            'attributes' => [['name' => 'Cor', 'value' => 'Rosa']],
        ]);
        $black = $source->variations()->create([
            'name' => 'Preta', 'unit_measure' => 'UN', 'current_stock' => 3,
            'minimum_stock' => 1, 'status' => 'active', 'is_default' => false,
        ]);
        $componentVariation = $component->variations()->firstOrFail();
        SupplyComposition::query()->create([
            'output_supply_id' => $source->id,
            'output_supply_variation_id' => $pink->id,
            'component_supply_id' => $component->id,
            'component_supply_variation_id' => $componentVariation->id,
            'quantity_per_unit' => 1.25,
        ]);
        SupplyComposition::query()->create([
            'output_supply_id' => $source->id,
            'output_supply_variation_id' => $black->id,
            'component_supply_id' => $component->id,
            'component_supply_variation_id' => $componentVariation->id,
            'quantity_per_unit' => 1.5,
        ]);

        $response = $this->postJson("/api/v1/stock/supplies/{$source->id}/clone", ['name' => 'Capa Premium'])
            ->assertCreated()
            ->assertJsonPath('data.name', 'Capa Premium')
            ->assertJsonPath('data.current_stock', '0.0000');

        $clone = Supply::query()->findOrFail($response->json('data.id'));
        $this->assertCount(2, $clone->variations);
        $this->assertSame(0.0, (float) $clone->variations->sum('current_stock'));
        $this->assertSame(['Preta', 'Rosa'], $clone->variations->pluck('name')->sort()->values()->all());
        $this->assertNotSame($source->thumbnail_path, $clone->thumbnail_path);
        Storage::disk('public')->assertExists($clone->thumbnail_path);
        $clonedPink = $clone->variations->firstWhere('name', 'Rosa');
        $this->assertNotSame($pink->thumbnail_path, $clonedPink?->thumbnail_path);
        Storage::disk('public')->assertExists($clonedPink?->thumbnail_path);
        $this->assertDatabaseHas('supply_compositions', [
            'output_supply_id' => $clone->id,
            'component_supply_id' => $component->id,
            'component_supply_variation_id' => $componentVariation->id,
            'quantity_per_unit' => 1.25,
        ]);
        $this->assertDatabaseHas('supply_compositions', [
            'output_supply_id' => $clone->id,
            'component_supply_id' => $component->id,
            'quantity_per_unit' => 1.5,
        ]);
        $this->assertDatabaseCount('stock_movements', 0);

        $this->postJson("/api/v1/stock/supplies/{$source->id}/clone", ['name' => 'capa premium'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('name');
    }

    public function test_admin_copies_product_in_vhsys_with_variations_and_compositions_without_copying_stock(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'admin', 'status' => true]));
        Config::set('services.external.api_url', 'https://vhsys.test');
        Config::set('services.external.access_token', 'token');
        Config::set('services.external.secret_token', 'secret');
        Http::fake(['https://vhsys.test/produtos' => Http::response(['data' => [[
            'id_produto' => 200,
            'desc_produto' => 'Cadeira Premium',
            'unidade_produto' => 'UN',
            'estoque_produto' => 0,
            'status_produto' => 'Ativo',
        ]]], 201)]);

        $component = Supply::query()->create([
            'name' => 'Espuma', 'unit_measure' => 'UN', 'current_stock' => 20,
            'minimum_stock' => 2, 'status' => 'active',
        ]);
        $componentVariation = $component->variations()->firstOrFail();
        $source = ProdutoVhsys::query()->create([
            'id_vhsys' => 100, 'nome' => 'Cadeira', 'unidade' => 'UN',
            'estoque_informado' => 7, 'ativo' => true, 'dados_json' => [],
            'stock_type' => 'product',
        ]);
        $default = $source->variations()->where('is_default', true)->firstOrFail();
        $default->update(['name' => 'Rosa', 'current_stock' => 4]);
        $black = $source->variations()->create([
            'name' => 'Preta', 'current_stock' => 3, 'status' => 'active', 'is_default' => false,
        ]);
        foreach ([[$default, 1.2], [$black, 1.5]] as [$variation, $quantity]) {
            ProductSupplyComposition::query()->create([
                'product_id' => $source->id,
                'product_variation_id' => $variation->id,
                'supply_id' => $component->id,
                'supply_variation_id' => $componentVariation->id,
                'quantity' => $quantity,
            ]);
        }

        $response = $this->postJson("/api/v1/produtos-vhsys/{$source->id}/clone", ['name' => 'Cadeira Premium'])
            ->assertCreated()
            ->assertJsonPath('data.nome', 'Cadeira Premium')
            ->assertJsonPath('data.estoque_informado', '0.0000');

        $clone = ProdutoVhsys::query()->where('id_vhsys', 200)->firstOrFail();
        $this->assertCount(2, $clone->variations);
        $this->assertSame(0.0, (float) $clone->variations->sum('current_stock'));
        $this->assertDatabaseHas('product_supply_compositions', [
            'product_id' => $clone->id,
            'supply_id' => $component->id,
            'supply_variation_id' => $componentVariation->id,
            'quantity' => 1.2,
        ]);
        $this->assertDatabaseHas('product_supply_compositions', [
            'product_id' => $clone->id,
            'supply_id' => $component->id,
            'quantity' => 1.5,
        ]);
        Http::assertSent(fn (Request $request) => $request->url() === 'https://vhsys.test/produtos'
            && $request['desc_produto'] === 'Cadeira Premium'
            && $request['estoque_produto'] === 0
            && ! isset($request['cod_produto']));

        $this->postJson("/api/v1/produtos-vhsys/{$source->id}/clone", ['name' => 'cadeira premium'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('name');
        Http::assertSentCount(1);
    }

    public function test_operator_cannot_copy_product_or_supply_without_management_permission(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'operator', 'status' => true]));
        Http::fake();
        $supply = Supply::query()->create([
            'name' => 'Tecido', 'unit_measure' => 'M', 'current_stock' => 0,
            'minimum_stock' => 0, 'status' => 'active',
        ]);
        $product = ProdutoVhsys::query()->create([
            'id_vhsys' => 300, 'nome' => 'Poltrona', 'ativo' => true,
            'dados_json' => [], 'stock_type' => 'product',
        ]);

        $this->postJson("/api/v1/stock/supplies/{$supply->id}/clone", ['name' => 'Tecido novo'])
            ->assertForbidden();
        $this->postJson("/api/v1/produtos-vhsys/{$product->id}/clone", ['name' => 'Poltrona nova'])
            ->assertForbidden();
        Http::assertNothingSent();
    }
}
