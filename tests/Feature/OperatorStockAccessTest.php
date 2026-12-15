<?php

namespace Tests\Feature;

use App\Models\Stage;
use App\Models\StockSetting;
use App\Models\Supply;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OperatorStockAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_operator_can_consult_stock_but_only_responsible_stage_can_change_it(): void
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
            ->assertOk()
            ->assertJsonPath('data.0.name', 'Cola');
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

        $operator->stages()->attach($stage->id, ['active' => true]);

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

        $this->getJson('/api/v1/stock/items?type=supply&search=MDF')
            ->assertOk()
            ->assertJsonPath('data.0.sheet_height_cm', '200.00')
            ->assertJsonPath('data.0.sheet_width_cm', '100.00')
            ->assertJsonPath('data.0.physical_type', 'roll');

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
}
