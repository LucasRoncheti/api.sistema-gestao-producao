<?php

namespace Tests\Feature;

use App\Models\ProdutoVhsys;
use App\Models\SupplyCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProductToSupplyAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    public function test_operator_cannot_convert_product_to_supply(): void
    {
        $operator = User::factory()->create(['role' => 'operator', 'status' => true]);
        $product = $this->createProduct();
        $category = SupplyCategory::query()->create([
            'name' => 'Ferragens',
            'status' => 'active',
        ]);

        Sanctum::actingAs($operator);

        $this->postJson("/api/v1/produtos-vhsys/{$product->id}/convert-to-supply", [
            'category_id' => $category->id,
            'unit_measure' => 'UN',
            'current_stock' => 10,
            'minimum_stock' => 2,
        ])->assertForbidden();

        $this->assertDatabaseCount('supplies', 0);
        $this->assertDatabaseHas('produtos_vhsys', [
            'id' => $product->id,
            'stock_type' => 'product',
        ]);
    }

    public function test_admin_can_convert_product_to_supply(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'status' => true]);
        $product = $this->createProduct();
        $category = SupplyCategory::query()->create([
            'name' => 'Ferragens',
            'status' => 'active',
        ]);

        Sanctum::actingAs($admin);

        $this->postJson("/api/v1/produtos-vhsys/{$product->id}/convert-to-supply", [
            'category_id' => $category->id,
            'unit_measure' => 'UN',
            'current_stock' => 10,
            'minimum_stock' => 2,
        ])->assertCreated()
            ->assertJsonPath('data.name', 'Parafuso');

        $this->assertDatabaseHas('supplies', [
            'name' => 'Parafuso',
            'category_id' => $category->id,
        ]);
        $this->assertDatabaseHas('produtos_vhsys', [
            'id' => $product->id,
            'stock_type' => 'supply',
        ]);
    }

    private function createProduct(): ProdutoVhsys
    {
        return ProdutoVhsys::query()->create([
            'id_vhsys' => 1001,
            'codigo' => 'PAR-001',
            'nome' => 'Parafuso',
            'unidade' => 'UN',
            'estoque_informado' => 10,
            'dados_json' => ['id_produto' => 1001],
            'stock_type' => 'product',
        ]);
    }
}
