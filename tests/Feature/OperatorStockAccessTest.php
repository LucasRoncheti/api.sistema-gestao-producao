<?php

namespace Tests\Feature;

use App\Models\ProdutoVhsys;
use App\Models\Stage;
use App\Models\StockReservation;
use App\Models\StockSetting;
use App\Models\Supply;
use App\Models\SupplyComposition;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OperatorStockAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_operator_needs_a_responsible_stage_to_consult_or_change_stock(): void
    {
        $stage = Stage::query()->create([
            'stage_key' => 'marcenaria',
            'stage_name' => 'Marcenaria',
            'active' => true,
        ]);
        StockSetting::query()->create(['responsible_stage_id' => $stage->id]);

        $operator = User::factory()->create(['role' => 'operator', 'status' => true]);
        $supply = Supply::query()->create([
            'name' => 'Cola',
            'unit_measure' => 'L',
            'current_stock' => 5,
            'minimum_stock' => 1,
            'status' => 'active',
        ]);

        Sanctum::actingAs($operator);

        $this->getJson('/api/v1/stock/supplies')
            ->assertForbidden();
        $this->getJson('/api/v1/stock/access')
            ->assertOk()
            ->assertJsonPath('data.can_manage', false)
            ->assertJsonPath('data.responsible_stage.stage_name', 'Marcenaria');
        $this->postJson('/api/v1/stock/movements', [
            'item_type' => 'supply',
            'item_id' => $supply->id,
            'movement_type' => 'entry',
            'quantity' => 2,
        ])->assertForbidden();
        $this->postJson('/api/v1/stock/stock-product-orders')->assertForbidden();

        $operator->stages()->attach($stage->id, ['active' => true]);

        $this->getJson('/api/v1/stock/supplies')
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Cola');
        $this->getJson('/api/v1/stock/access')
            ->assertOk()
            ->assertJsonPath('data.can_manage', true);
        $this->postJson('/api/v1/stock/movements', [
            'item_type' => 'supply',
            'item_id' => $supply->id,
            'movement_type' => 'entry',
            'quantity' => 2,
        ])->assertCreated()
            ->assertJsonPath('data.new_stock', '7.0000');

        $this->postJson("/api/v1/stock/supplies/{$supply->id}/entries", [
            'quantity' => 1,
            'received_at' => now()->toDateString(),
            'unit_cost' => 999,
        ])->assertCreated()
            ->assertJsonPath('data.supply.current_stock', '8.0000')
            ->assertJsonPath('data.entry.unit_cost', null)
            ->assertJsonPath('data.entry.total_cost', null);

        $archivable = Supply::query()->create(['name' => 'Descartável', 'unit_measure' => 'UN', 'current_stock' => 0, 'minimum_stock' => 0, 'status' => 'active']);
        $this->deleteJson("/api/v1/stock/supplies/{$archivable->id}")->assertOk();
        $this->assertSoftDeleted('supplies', ['id' => $archivable->id]);
        $this->getJson('/api/v1/stock/trash?type=supply')->assertOk()->assertJsonPath('data.0.id', $archivable->id);
        $this->postJson("/api/v1/stock/trash/supply/{$archivable->id}/restore")->assertOk();
        $this->assertNotSoftDeleted('supplies', ['id' => $archivable->id]);

        $archivedProduct = ProdutoVhsys::query()->create([
            'id_vhsys' => 1234,
            'nome' => 'Produto arquivado',
            'dados_json' => [],
            'stock_type' => 'product',
        ]);
        $archivedProduct->delete();
        $this->getJson('/api/v1/stock/trash?type=product')->assertForbidden();
        $this->postJson("/api/v1/stock/trash/product/{$archivedProduct->id}/restore")->assertForbidden();
    }

    public function test_only_admin_can_choose_multiple_responsible_stages(): void
    {
        $woodworking = Stage::query()->create([
            'stage_key' => 'marcenaria',
            'stage_name' => 'Marcenaria',
            'active' => true,
        ]);
        $upholstery = Stage::query()->create([
            'stage_key' => 'estofaria',
            'stage_name' => 'Estofaria',
            'active' => true,
        ]);

        Sanctum::actingAs(User::factory()->create(['role' => 'operator', 'status' => true]));
        $this->putJson('/api/v1/stock/access', [
            'responsible_stage_ids' => [$woodworking->id],
        ])->assertForbidden();

        Sanctum::actingAs(User::factory()->create(['role' => 'admin', 'status' => true]));
        $this->putJson('/api/v1/stock/access', [
            'responsible_stage_ids' => [$woodworking->id, $upholstery->id],
        ])->assertOk()
            ->assertJsonCount(2, 'data.responsible_stages')
            ->assertJsonPath('data.responsible_stages.0.stage_name', 'Estofaria')
            ->assertJsonPath('data.responsible_stages.1.stage_name', 'Marcenaria')
            ->assertJsonPath('data.can_manage', true);

        $operator = User::factory()->create(['role' => 'operator', 'status' => true]);
        $operator->stages()->attach($upholstery->id, ['active' => true]);
        Sanctum::actingAs($operator);

        $this->getJson('/api/v1/stock/access')
            ->assertOk()
            ->assertJsonPath('data.can_manage', true)
            ->assertJsonCount(2, 'data.responsible_stages');
    }

    public function test_m2_supply_can_be_moved_by_sheet_quantity(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'admin', 'status' => true]));
        $supply = Supply::query()->create([
            'name' => 'MDF 15 mm',
            'unit_measure' => 'M2',
            'sheet_height_cm' => 200,
            'sheet_width_cm' => 100,
            'physical_type' => 'roll',
            'current_stock' => 8.56,
            'minimum_stock' => 0,
            'status' => 'active',
        ]);
        $variation = $supply->variations()->where('is_default', true)->firstOrFail();
        StockReservation::query()->create([
            'supply_id' => $supply->id,
            'supply_variation_id' => $variation->id,
            'quantity' => 1.5,
            'status' => 'active',
            'reserved_at' => now(),
        ]);

        $itemsResponse = $this->getJson('/api/v1/stock/items?type=supply&search=MDF')
            ->assertOk()
            ->assertJsonPath('data.0.sheet_height_cm', '200.00')
            ->assertJsonPath('data.0.sheet_width_cm', '100.00')
            ->assertJsonPath('data.0.physical_type', 'roll')
            ->assertJsonPath('data.0.variations.0.reserved_stock', 1.5);
        $this->assertEqualsWithDelta(7.06, (float) $itemsResponse->json('data.0.variations.0.available_stock'), 0.0001);

        $this->postJson('/api/v1/stock/movements', [
            'item_type' => 'supply',
            'item_id' => $supply->id,
            'movement_type' => 'entry',
            'quantity' => 10,
            'unit_quantity' => 5,
        ])->assertCreated()
            ->assertJsonPath('data.quantity', '10.0000')
            ->assertJsonPath('data.new_stock', '18.5600');
    }

    public function test_manual_entry_can_consume_registered_components(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'admin', 'status' => true]));
        $output = Supply::query()->create(['name' => 'Tampa', 'unit_measure' => 'UN', 'current_stock' => 0, 'minimum_stock' => 0, 'status' => 'active']);
        $component = Supply::query()->create(['name' => 'Couro', 'unit_measure' => 'M2', 'current_stock' => 5, 'minimum_stock' => 0, 'status' => 'active']);
        SupplyComposition::query()->create([
            'output_supply_id' => $output->id,
            'component_supply_id' => $component->id,
            'quantity_per_unit' => 0.5,
        ]);

        $this->postJson('/api/v1/stock/movements', [
            'item_type' => 'supply',
            'item_id' => $output->id,
            'variation_id' => $output->variations()->where('is_default', true)->value('id'),
            'movement_type' => 'entry',
            'quantity' => 4,
            'consume_components' => true,
        ])->assertCreated()
            ->assertJsonPath('data.movement_type', 'entry')
            ->assertJsonPath('data.new_stock', '4.0000');

        $this->assertSame(3.0, (float) $component->fresh()->current_stock);
        $this->assertDatabaseHas('stock_movements', ['item_id' => $component->id, 'movement_type' => 'manufacturing_input', 'quantity' => 2]);
    }
}
