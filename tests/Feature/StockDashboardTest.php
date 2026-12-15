<?php

namespace Tests\Feature;

use App\Models\ProdutoVhsys;
use App\Models\Stage;
use App\Models\StockMovement;
use App\Models\StockSetting;
use App\Models\Supply;
use App\Models\SupplyCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class StockDashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_operator_accesses_stock_dashboard_without_financial_values(): void
    {
        $stage = Stage::query()->create(['stage_key' => 'view-stock', 'stage_name' => 'Consulta', 'active' => true]);
        $operator = User::factory()->create(['role' => 'operator', 'status' => true]);
        $operator->stages()->attach($stage->id, ['active' => true]);
        StockSetting::current()->responsibleStages()->sync([
            $stage->id => ['permission' => StockSetting::PERMISSION_VIEW, 'can_view' => true],
        ]);
        Sanctum::actingAs($operator);

        $this->product(100, 'Cadeira', 2, 100, 250, 'Cadeiras');

        $this->getJson('/api/v1/stock/dashboard')
            ->assertOk()
            ->assertJsonPath('data.total_products', 1)
            ->assertJsonMissingPath('data.product_inventory_cost_value')
            ->assertJsonMissingPath('data.product_inventory_sale_value')
            ->assertJsonMissingPath('data.products_without_cost')
            ->assertJsonMissingPath('data.critical_products.0.cost_price')
            ->assertJsonMissingPath('data.critical_products.0.sale_price');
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
            ->assertJsonCount(2, 'data.attention_supplies')
            ->assertJsonPath('data.attention_supplies.0.id', $out->id)
            ->assertJsonPath('data.attention_supplies.1.id', $low->id)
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

        $this->getJson("/api/v1/stock/supplies?supply_id={$low->id}")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $low->id);
    }

    public function test_attention_list_contains_every_critical_supply_while_priority_list_stays_summarized(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'admin', 'status' => true]));

        foreach (range(1, 10) as $index) {
            $this->supply(null, "Insumo crítico {$index}", 0, 5);
        }

        $this->getJson('/api/v1/stock/dashboard')
            ->assertOk()
            ->assertJsonCount(8, 'data.critical_supplies')
            ->assertJsonCount(10, 'data.attention_supplies')
            ->assertJsonPath('data.stock_health.out', 10);
    }

    public function test_supply_indicators_are_calculated_per_active_variation(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'status' => true]);
        Sanctum::actingAs($admin);

        $category = SupplyCategory::query()->create([
            'name' => 'Couros',
            'status' => 'active',
        ]);
        $supply = $this->supply($category->id, 'Couro', 100, 10);
        $black = $supply->variations()->where('is_default', true)->firstOrFail();
        $black->update(['name' => 'Preto', 'current_stock' => 100, 'minimum_stock' => 10]);
        $pink = $supply->variations()->create([
            'name' => 'Rosa',
            'unit_measure' => 'M2',
            'current_stock' => 0,
            'minimum_stock' => 5,
            'status' => 'active',
        ]);
        $supply->variations()->create([
            'name' => 'Inativa',
            'unit_measure' => 'M2',
            'current_stock' => 0,
            'minimum_stock' => 5,
            'status' => 'inactive',
        ]);

        foreach (range(1, 2) as $index) {
            $movement = StockMovement::query()->create([
                'item_type' => 'supply',
                'item_id' => $supply->id,
                'supply_variation_id' => $pink->id,
                'movement_type' => 'exit',
                'quantity' => 1,
                'previous_stock' => $index,
                'new_stock' => 0,
                'user_id' => $admin->id,
            ]);
            $movement->forceFill(['created_at' => now(), 'updated_at' => now()])->save();
        }

        $this->getJson('/api/v1/stock/dashboard')
            ->assertOk()
            ->assertJsonPath('data.total_supplies', 1)
            ->assertJsonPath('data.total_supply_variations', 3)
            ->assertJsonPath('data.active_supply_variations', 2)
            ->assertJsonPath('data.inactive_supply_variations', 1)
            ->assertJsonPath('data.stock_health.ok', 1)
            ->assertJsonPath('data.stock_health.low', 0)
            ->assertJsonPath('data.stock_health.out', 1)
            ->assertJsonPath('data.category_distribution.0.total', 3)
            ->assertJsonPath('data.category_distribution.0.critical', 1)
            ->assertJsonPath('data.critical_supplies.0.supply_id', $supply->id)
            ->assertJsonPath('data.critical_supplies.0.variation_id', $pink->id)
            ->assertJsonPath('data.critical_supplies.0.name', 'Couro')
            ->assertJsonPath('data.critical_supplies.0.variation_name', 'Rosa')
            ->assertJsonPath('data.most_moved_supplies.0.variation_id', $pink->id)
            ->assertJsonPath('data.most_moved_supplies.0.variation_name', 'Rosa')
            ->assertJsonPath('data.latest_movements.0.variation_name', 'Rosa');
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
