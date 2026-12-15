<?php

namespace Tests\Feature;

use App\Models\ProdutoVhsys;
use App\Models\Supply;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class StockFavoritesTest extends TestCase
{
    use RefreshDatabase;

    public function test_favorites_are_isolated_by_user(): void
    {
        $supply = Supply::query()->create(['name' => 'MDF', 'unit_measure' => 'M2', 'current_stock' => 5, 'minimum_stock' => 1, 'status' => 'active']);
        $product = ProdutoVhsys::query()->create(['id_vhsys' => 8001, 'nome' => 'Cadeira', 'unidade' => 'UN', 'dados_json' => [], 'stock_type' => 'product']);
        $first = User::factory()->create(['role' => 'admin', 'status' => true]);
        $second = User::factory()->create(['role' => 'admin', 'status' => true]);
        Sanctum::actingAs($first);
        $this->postJson('/api/v1/stock/favorites/toggle', ['item_type' => 'supply', 'item_id' => $supply->id])->assertOk()->assertJsonPath('data.favorite', true);
        $this->postJson('/api/v1/stock/favorites/toggle', ['item_type' => 'product', 'item_id' => $product->id])->assertOk()->assertJsonPath('data.favorite', true);
        $this->getJson('/api/v1/stock/favorites')->assertJsonPath('data.supply_ids.0', $supply->id);
        $this->getJson('/api/v1/stock/supplies')->assertJsonPath('data.0.is_favorite', 1);
        $this->getJson('/api/v1/produtos-vhsys')->assertJsonPath('data.0.is_favorite', 1);
        Sanctum::actingAs($second);
        $this->getJson('/api/v1/stock/favorites')->assertJsonCount(0, 'data.supply_ids');
        $this->getJson('/api/v1/stock/supplies')->assertJsonPath('data.0.is_favorite', 0);
        $this->getJson('/api/v1/produtos-vhsys')->assertJsonPath('data.0.is_favorite', 0);
    }

    public function test_admin_can_archive_and_restore_local_product_and_operator_cannot(): void
    {
        $product = ProdutoVhsys::query()->create(['id_vhsys' => 9001, 'nome' => 'Produto teste', 'unidade' => 'UN', 'dados_json' => [], 'stock_type' => 'product']);
        Sanctum::actingAs(User::factory()->create(['role' => 'operator', 'status' => true]));
        $this->deleteJson("/api/v1/produtos-vhsys/{$product->id}")->assertForbidden();
        $this->getJson('/api/v1/stock/trash?type=product')->assertForbidden();
        Sanctum::actingAs(User::factory()->create(['role' => 'admin', 'status' => true]));
        $this->deleteJson("/api/v1/produtos-vhsys/{$product->id}")->assertOk();
        $this->assertSoftDeleted('produtos_vhsys', ['id' => $product->id]);
        $this->getJson('/api/v1/produtos-vhsys')->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/stock/trash?type=product')->assertOk()->assertJsonPath('data.0.id', $product->id);
        $this->postJson("/api/v1/stock/trash/product/{$product->id}/restore")->assertOk();
        $this->assertNotSoftDeleted('produtos_vhsys', ['id' => $product->id]);
    }

    public function test_admin_can_archive_and_restore_supply(): void
    {
        $supply = Supply::query()->create(['name' => 'MDF', 'unit_measure' => 'M2', 'current_stock' => 5, 'minimum_stock' => 1, 'status' => 'active']);
        Sanctum::actingAs(User::factory()->create(['role' => 'admin', 'status' => true]));

        $this->deleteJson("/api/v1/stock/supplies/{$supply->id}")->assertOk();
        $this->assertSoftDeleted('supplies', ['id' => $supply->id]);
        $this->getJson('/api/v1/stock/supplies')->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/stock/trash?type=supply')->assertOk()->assertJsonPath('data.0.id', $supply->id);
        $this->postJson("/api/v1/stock/trash/supply/{$supply->id}/restore")->assertOk();
        $this->assertNotSoftDeleted('supplies', ['id' => $supply->id]);
    }
}
