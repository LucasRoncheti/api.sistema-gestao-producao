<?php

namespace Tests\Feature;

use App\Models\Collaborator;
use App\Models\Stage;
use App\Models\StockSetting;
use App\Models\StockStageList;
use App\Models\StockStageListItem;
use App\Models\Supply;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class StageStockListTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_combines_capabilities_and_can_leave_a_stage_without_access(): void
    {
        $stages = collect(['Corte', 'Montagem', 'Revisão'])->map(fn ($name, $index) => Stage::query()->create([
            'stage_key' => 'stage-'.$index,
            'stage_name' => $name,
            'active' => true,
        ]));
        Sanctum::actingAs(User::factory()->create(['role' => 'admin', 'status' => true]));

        $this->putJson('/api/v1/stock/access', ['stage_permissions' => [
            ['stage_id' => $stages[0]->id, 'permissions' => ['view']],
            ['stage_id' => $stages[1]->id, 'permissions' => ['view', 'edit', 'stage_list']],
            ['stage_id' => $stages[2]->id, 'permissions' => []],
        ]])->assertOk()
            ->assertJsonPath('data.stage_permissions.0.permissions', ['view'])
            ->assertJsonPath('data.stage_permissions.1.permissions', ['view', 'edit', 'stage_list'])
            ->assertJsonCount(2, 'data.stage_permissions');

        $this->assertDatabaseHas('stock_setting_stage', [
            'stage_id' => $stages[1]->id,
            'can_edit' => true,
            'can_stage_list' => true,
        ]);
        $this->assertDatabaseMissing('stock_setting_stage', ['stage_id' => $stages[2]->id]);
        $this->assertSame($stages[1]->id, StockSetting::current()->responsible_stage_id);

        $operator = User::factory()->create(['role' => 'operator', 'status' => true]);
        $operator->stages()->attach($stages[1]->id, ['active' => true]);
        Sanctum::actingAs($operator);
        $this->getJson('/api/v1/stock/access')->assertOk()
            ->assertJsonPath('data.can_manage', true)
            ->assertJsonPath('data.can_adjust_stage_lists', true)
            ->assertJsonPath('data.effective_permissions', ['view', 'edit', 'stage_list']);

        $operatorWithoutAccess = User::factory()->create(['role' => 'operator', 'status' => true]);
        $operatorWithoutAccess->stages()->attach($stages[2]->id, ['active' => true]);
        Sanctum::actingAs($operatorWithoutAccess);
        $this->getJson('/api/v1/stock/access')->assertOk()
            ->assertJsonPath('data.can_view', false)
            ->assertJsonPath('data.can_manage', false)
            ->assertJsonPath('data.can_adjust_stage_lists', false);
        $this->getJson('/api/v1/stock/dashboard')->assertForbidden();
    }

    public function test_stage_list_operator_only_sees_own_blocks_and_needs_signature_to_correct_balance(): void
    {
        [$allowedStage, $otherStage] = [
            Stage::query()->create(['stage_key' => 'cut', 'stage_name' => 'Corte', 'active' => true]),
            Stage::query()->create(['stage_key' => 'sew', 'stage_name' => 'Costura', 'active' => true]),
        ];
        $setting = StockSetting::current();
        $setting->responsibleStages()->sync([
            $allowedStage->id => ['permission' => StockSetting::PERMISSION_STAGE_LIST, 'can_stage_list' => true],
            $otherStage->id => ['permission' => StockSetting::PERMISSION_STAGE_LIST, 'can_stage_list' => true],
        ]);
        $operator = User::factory()->create(['role' => 'operator', 'status' => true]);
        $operator->stages()->attach($allowedStage->id, ['active' => true]);
        $supply = Supply::query()->create(['name' => 'Cola', 'unit_measure' => 'L', 'current_stock' => 12, 'minimum_stock' => 1, 'status' => 'active']);
        $variation = $supply->variations()->where('is_default', true)->firstOrFail();
        $allowedList = StockStageList::query()->create(['stage_id' => $allowedStage->id, 'name' => 'Conferência diária', 'active' => true]);
        $item = StockStageListItem::query()->create(['stock_stage_list_id' => $allowedList->id, 'supply_id' => $supply->id, 'supply_variation_id' => $variation->id]);
        StockStageList::query()->create(['stage_id' => $otherStage->id, 'name' => 'Lista privada', 'active' => true]);
        $collaborator = Collaborator::query()->create(['name' => 'Ana', 'function' => 'Operadora', 'pattern_hash' => Hash::make('1234'), 'active' => true]);
        Sanctum::actingAs($operator);

        $this->getJson('/api/v1/stock/access')->assertOk()
            ->assertJsonPath('data.can_manage', false)
            ->assertJsonPath('data.can_adjust_stage_lists', true);
        $this->getJson('/api/v1/stock/stage-lists')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $allowedList->id);
        $this->postJson('/api/v1/stock/movements', [
            'item_type' => 'supply', 'item_id' => $supply->id, 'variation_id' => $variation->id,
            'movement_type' => 'correction', 'quantity' => 8,
        ])->assertForbidden();
        $this->patchJson("/api/v1/stock/stage-lists/{$allowedList->id}/items/{$item->id}/adjust", ['new_quantity' => 8])
            ->assertStatus(423);

        $token = $this->postJson('/api/v1/collaborator-sessions', ['pattern' => '1234'])->assertOk()->json('token');
        $this->withHeader('X-Collaborator-Session', $token)
            ->patchJson("/api/v1/stock/stage-lists/{$allowedList->id}/items/{$item->id}/adjust", ['new_quantity' => 8])
            ->assertOk()->assertJsonPath('data.new_stock', '8.0000');

        $this->assertSame(8.0, (float) $variation->fresh()->current_stock);
        $this->assertDatabaseHas('stock_movements', [
            'stock_stage_list_id' => $allowedList->id,
            'stock_stage_list_item_id' => $item->id,
            'collaborator_id' => $collaborator->id,
            'collaborator_name' => 'Ana',
            'movement_type' => 'correction',
        ]);

        Sanctum::actingAs(User::factory()->create(['role' => 'admin', 'status' => true]));
        $this->getJson('/api/v1/logs?type=stock_adjustment')
            ->assertOk()
            ->assertJsonPath('data.0.type', 'stock_adjustment')
            ->assertJsonPath('data.0.collaborator_name', 'Ana');
    }

    public function test_operator_permissions_are_scoped_to_the_current_production_stage(): void
    {
        $currentStage = Stage::query()->create(['stage_key' => 'current', 'stage_name' => 'Etapa atual', 'active' => true]);
        $otherStage = Stage::query()->create(['stage_key' => 'other', 'stage_name' => 'Outra etapa', 'active' => true]);
        $operator = User::factory()->create(['role' => 'operator', 'status' => true]);
        $operator->stages()->attach([
            $currentStage->id => ['active' => true],
            $otherStage->id => ['active' => true],
        ]);
        StockSetting::current()->responsibleStages()->sync([
            $currentStage->id => ['permission' => StockSetting::PERMISSION_STAGE_LIST, 'can_stage_list' => true],
            $otherStage->id => ['permission' => StockSetting::PERMISSION_EDIT, 'can_view' => true, 'can_edit' => true],
        ]);
        $supply = Supply::query()->create(['name' => 'Cola', 'unit_measure' => 'L', 'current_stock' => 5, 'minimum_stock' => 0, 'status' => 'active']);
        $currentList = StockStageList::query()->create(['stage_id' => $currentStage->id, 'name' => 'Lista atual', 'active' => true]);
        StockStageList::query()->create(['stage_id' => $otherStage->id, 'name' => 'Lista de outra etapa', 'active' => true]);
        Sanctum::actingAs($operator);

        $this->getJson('/api/v1/stock/access')->assertOk()
            ->assertJsonPath('data.can_view', false)
            ->assertJsonPath('data.can_manage', false)
            ->assertJsonPath('data.can_adjust_stage_lists', true)
            ->assertJsonPath('data.effective_permissions', ['stage_list']);
        $this->getJson('/api/v1/stock/dashboard')->assertForbidden();
        $this->getJson('/api/v1/produtos-vhsys')->assertForbidden();
        $this->getJson('/api/v1/stock/stage-lists')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $currentList->id);
        $this->postJson('/api/v1/stock/movements', [
            'item_type' => 'supply',
            'item_id' => $supply->id,
            'movement_type' => 'correction',
            'quantity' => 3,
        ])->assertForbidden();
    }

    public function test_revoked_permission_and_cross_list_item_are_rejected_by_backend(): void
    {
        $stage = Stage::query()->create(['stage_key' => 'cut', 'stage_name' => 'Corte', 'active' => true]);
        $operator = User::factory()->create(['role' => 'operator', 'status' => true]);
        $operator->stages()->attach($stage->id, ['active' => true]);
        $setting = StockSetting::current();
        $setting->responsibleStages()->sync([$stage->id => ['permission' => StockSetting::PERMISSION_STAGE_LIST, 'can_stage_list' => true]]);
        $supply = Supply::query()->create(['name' => 'Espuma', 'unit_measure' => 'UN', 'current_stock' => 5, 'minimum_stock' => 0, 'status' => 'active']);
        $variation = $supply->variations()->where('is_default', true)->firstOrFail();
        $first = StockStageList::query()->create(['stage_id' => $stage->id, 'name' => 'Primeiro', 'active' => true]);
        $second = StockStageList::query()->create(['stage_id' => $stage->id, 'name' => 'Segundo', 'active' => true]);
        $item = StockStageListItem::query()->create(['stock_stage_list_id' => $second->id, 'supply_id' => $supply->id, 'supply_variation_id' => $variation->id]);
        Sanctum::actingAs($operator);

        $this->patchJson("/api/v1/stock/stage-lists/{$first->id}/items/{$item->id}/adjust", ['new_quantity' => 2])->assertNotFound();
        $setting->responsibleStages()->updateExistingPivot($stage->id, [
            'permission' => StockSetting::PERMISSION_VIEW,
            'can_view' => true,
            'can_stage_list' => false,
        ]);
        $this->patchJson("/api/v1/stock/stage-lists/{$second->id}/items/{$item->id}/adjust", ['new_quantity' => 2])->assertForbidden();
        $this->assertSame(5.0, (float) $variation->fresh()->current_stock);
    }

    public function test_stage_list_adjusts_m2_supply_from_linear_meters(): void
    {
        $stage = Stage::query()->create(['stage_key' => 'cut', 'stage_name' => 'Corte', 'active' => true]);
        $operator = User::factory()->create(['role' => 'operator', 'status' => true]);
        $operator->stages()->attach($stage->id, ['active' => true]);
        StockSetting::current()->responsibleStages()->sync([
            $stage->id => ['permission' => StockSetting::PERMISSION_STAGE_LIST, 'can_stage_list' => true],
        ]);
        $supply = Supply::query()->create([
            'name' => 'Tecido',
            'unit_measure' => 'M2',
            'dimension_unit' => 'CM',
            'sheet_height_cm' => 140,
            'sheet_width_cm' => null,
            'current_stock' => 14,
            'minimum_stock' => 0,
            'status' => 'active',
        ]);
        $variation = $supply->variations()->where('is_default', true)->firstOrFail();
        $list = StockStageList::query()->create(['stage_id' => $stage->id, 'name' => 'Tecidos', 'active' => true]);
        $item = StockStageListItem::query()->create(['stock_stage_list_id' => $list->id, 'supply_id' => $supply->id, 'supply_variation_id' => $variation->id]);
        Collaborator::query()->create(['name' => 'Ana', 'function' => 'Operadora', 'pattern_hash' => Hash::make('1234'), 'active' => true]);
        Sanctum::actingAs($operator);

        $this->getJson('/api/v1/stock/stage-lists')->assertOk()
            ->assertJsonPath('data.0.items.0.supply.sheet_height_cm', '140.00')
            ->assertJsonPath('data.0.items.0.supply.sheet_width_cm', null);

        $token = $this->postJson('/api/v1/collaborator-sessions', ['pattern' => '1234'])->assertOk()->json('token');
        $this->withHeader('X-Collaborator-Session', $token)
            ->patchJson("/api/v1/stock/stage-lists/{$list->id}/items/{$item->id}/adjust", [
                'new_quantity' => 12,
                'quantity_unit' => 'linear_meter',
            ])->assertOk()
            ->assertJsonPath('data.input_quantity', '12.0000')
            ->assertJsonPath('data.input_unit', 'linear_meter')
            ->assertJsonPath('data.new_stock', '16.8000');

        $this->assertSame(16.8, (float) $variation->fresh()->current_stock);
        $this->assertSame(16.8, (float) $supply->fresh()->current_stock);
        $this->assertDatabaseHas('stock_movements', [
            'stock_stage_list_item_id' => $item->id,
            'previous_stock' => 14,
            'new_stock' => 16.8,
            'input_quantity' => 12,
            'input_unit' => 'linear_meter',
        ]);

        $this->withHeader('X-Collaborator-Session', $token)
            ->patchJson("/api/v1/stock/stage-lists/{$list->id}/items/{$item->id}/adjust", [
                'new_quantity' => 10,
                'quantity_unit' => 'stock_unit',
            ])->assertUnprocessable()
            ->assertJsonPath('message', 'Informe o saldo deste insumo em metros lineares.');
    }

    public function test_full_editor_also_needs_a_valid_signature_for_stock_mutations(): void
    {
        $stage = Stage::query()->create(['stage_key' => 'assembly', 'stage_name' => 'Montagem', 'active' => true]);
        $operator = User::factory()->create(['role' => 'operator', 'status' => true]);
        $operator->stages()->attach($stage->id, ['active' => true]);
        StockSetting::current()->responsibleStages()->sync([$stage->id => ['permission' => StockSetting::PERMISSION_EDIT, 'can_edit' => true]]);
        $supply = Supply::query()->create(['name' => 'Parafuso', 'unit_measure' => 'UN', 'current_stock' => 10, 'minimum_stock' => 0, 'status' => 'active']);
        $variation = $supply->variations()->where('is_default', true)->firstOrFail();
        Collaborator::query()->create(['name' => 'Carlos', 'function' => 'Montador', 'pattern_hash' => Hash::make('5678'), 'active' => true]);
        Sanctum::actingAs($operator);
        $payload = [
            'item_type' => 'supply', 'item_id' => $supply->id, 'variation_id' => $variation->id,
            'movement_type' => 'correction', 'quantity' => 7,
        ];

        $this->postJson('/api/v1/stock/movements', $payload)->assertStatus(423);
        $token = $this->postJson('/api/v1/collaborator-sessions', ['pattern' => '5678'])->assertOk()->json('token');
        $this->withHeader('X-Collaborator-Session', $token)
            ->postJson('/api/v1/stock/movements', $payload)
            ->assertCreated()->assertJsonPath('data.new_stock', '7.0000');
        $this->assertDatabaseHas('stock_movements', ['collaborator_name' => 'Carlos', 'new_stock' => 7]);

        $m2Supply = Supply::query()->create([
            'name' => 'Tecido', 'unit_measure' => 'M2', 'sheet_height_cm' => 140,
            'current_stock' => 14, 'minimum_stock' => 0, 'status' => 'active',
        ]);
        $m2Variation = $m2Supply->variations()->where('is_default', true)->firstOrFail();
        $m2Payload = [
            'item_type' => 'supply', 'item_id' => $m2Supply->id, 'variation_id' => $m2Variation->id,
            'movement_type' => 'correction', 'quantity' => 7,
        ];

        $this->withHeader('X-Collaborator-Session', $token)
            ->postJson('/api/v1/stock/movements', $m2Payload)
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Informe a quantidade deste insumo em metros lineares.');

        $this->withHeader('X-Collaborator-Session', $token)
            ->postJson('/api/v1/stock/movements', [
                ...$m2Payload,
                'input_quantity' => 7,
                'input_unit' => 'linear_meter',
            ])->assertCreated()
            ->assertJsonPath('data.input_quantity', '7.0000')
            ->assertJsonPath('data.input_unit', 'linear_meter')
            ->assertJsonPath('data.new_stock', '9.8000');
        $this->assertDatabaseHas('stock_movements', [
            'item_id' => $m2Supply->id,
            'input_quantity' => 7,
            'input_unit' => 'linear_meter',
            'new_stock' => 9.8,
        ]);
    }

    public function test_stock_configuration_mutations_are_rate_limited(): void
    {
        $stage = Stage::query()->create(['stage_key' => 'review', 'stage_name' => 'Revisão', 'active' => true]);
        Sanctum::actingAs(User::factory()->create(['role' => 'admin', 'status' => true]));
        $payload = ['stage_permissions' => [['stage_id' => $stage->id, 'permissions' => ['view']]]];

        foreach (range(1, 30) as $attempt) {
            $this->putJson('/api/v1/stock/access', $payload)->assertOk();
        }
        $this->putJson('/api/v1/stock/access', $payload)->assertTooManyRequests();
    }
}
