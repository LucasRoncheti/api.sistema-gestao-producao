<?php

namespace Tests\Feature;

use App\Models\ProdutoVhsys;
use App\Models\StockMovement;
use App\Models\Supply;
use App\Models\SupplyCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class StockDashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_operator_cannot_access_admin_stock_dashboard(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'operator', 'status' => true]));

        $this->getJson('/api/v1/stock/dashboard')->assertForbidden();
    }

    public function test_admin_receives_stock_health_trends_categories_and_priorities(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'status' => true]);
        Sanctum::actingAs($admin);

        $category = SupplyCategory::query()->create([
            'name' => 'Madeiras',
            'status' => 'active',
        ]);
        $healthy = $this->supply($category->id, 'MDF', 20, 5);
        $low = $this->supply($category->id, 'Cola', 2, 3);
        $out = $this->supply(null, 'Parafuso', 0, 10);

        $this->movement($healthy, 'entry', now()->subDay(), $admin);
        $this->movement($low, 'exit', now(), $admin);
        $this->movement($low, 'correction', now(), $admin);
        $this->product(101, 'Cadeira', 10, 100, 250, 'Cadeiras');
        $criticalProduct = $this->product(102, 'Poltrona', 2, 200, 500, 'Poltronas');
        $this->product(103, 'Banco', 0, 0, 150, 'Bancos');
        $this->productMovement($criticalProduct, now(), $admin);
        $this->productMovement($criticalProduct, now(), $admin);

        $response = $this->getJson('/api/v1/stock/dashboard');

        $response->assertOk()
            ->assertJsonPath('data.total_supplies', 3)
            ->assertJsonPath('data.active_supplies', 3)
            ->assertJsonPath('data.stock_health.ok', 1)
            ->assertJsonPath('data.stock_health.low', 1)
            ->assertJsonPath('data.stock_health.out', 1)
            ->assertJsonPath('data.movements_last_30_days', 3)
            ->assertJsonCount(14, 'data.movement_trend')
            ->assertJsonPath('data.category_distribution.0.name', 'Madeiras')
            ->assertJsonPath('data.category_distribution.0.total', 2)
            ->assertJsonPath('data.category_distribution.0.critical', 1)
            ->assertJsonPath('data.critical_supplies.0.name', 'Parafuso')
            ->assertJsonPath('data.most_moved_supplies.0.name', 'Cola')
            ->assertJsonPath('data.most_moved_supplies.0.movements_count', 2)
            ->assertJsonPath('data.latest_movements.0.user_name', $admin->name);
        $response
            ->assertJsonPath('data.total_products', 3)
            ->assertJsonPath('data.product_health.ok', 1)
            ->assertJsonPath('data.product_health.low', 1)
            ->assertJsonPath('data.product_health.out', 1)
            ->assertJsonPath('data.product_inventory_cost_value', 1400)
            ->assertJsonPath('data.product_inventory_sale_value', 3500)
            ->assertJsonPath('data.products_without_cost', 1)
            ->assertJsonPath('data.critical_products.0.name', 'Banco')
            ->assertJsonPath('data.most_moved_products.0.name', 'Poltrona')
            ->assertJsonPath('data.most_moved_products.0.movements_count', 2);
    }

    private function supply(?int $categoryId, string $name, float $stock, float $minimum): Supply
    {
        return Supply::query()->create([
            'category_id' => $categoryId,
            'name' => $name,
            'unit_measure' => 'UN',
            'current_stock' => $stock,
            'minimum_stock' => $minimum,
            'status' => 'active',
        ]);
    }

    private function movement(Supply $supply, string $type, $createdAt, User $user): void
    {
        $movement = StockMovement::query()->create([
            'item_type' => 'supply',
            'item_id' => $supply->id,
            'movement_type' => $type,
            'quantity' => 1,
            'previous_stock' => 1,
            'new_stock' => $supply->current_stock,
            'user_id' => $user->id,
        ]);
        $movement->forceFill(['created_at' => $createdAt, 'updated_at' => $createdAt])->save();
    }

    private function product(int $externalId, string $name, float $stock, float $cost, float $sale, string $category): ProdutoVhsys
    {
        return ProdutoVhsys::query()->create([
            'id_vhsys' => $externalId,
            'codigo' => "PROD-{$externalId}",
            'nome' => $name,
            'preco_custo' => $cost,
            'preco_venda' => $sale,
            'unidade' => 'UN',
            'estoque_informado' => $stock,
            'categoria' => $category,
            'ativo' => true,
            'sincronizado_em' => now(),
            'dados_json' => [],
        ]);
    }

    private function productMovement(ProdutoVhsys $product, $createdAt, User $user): void
    {
        $movement = StockMovement::query()->create([
            'item_type' => 'product',
            'item_id' => $product->id,
            'movement_type' => 'exit',
            'quantity' => 1,
            'previous_stock' => 3,
            'new_stock' => $product->estoque_informado,
            'user_id' => $user->id,
        ]);
        $movement->forceFill(['created_at' => $createdAt, 'updated_at' => $createdAt])->save();
    }
}
