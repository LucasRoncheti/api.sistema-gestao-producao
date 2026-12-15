<?php

namespace Tests\Feature;

use App\Models\Orders;
use App\Models\Products;
use App\Models\Stage;
use App\Models\StockReservation;
use App\Models\StockSetting;
use App\Models\Supply;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SupplyManufacturingTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_configures_recipe_and_manufactures_supply_atomically(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'status' => true]);
        $top = $this->supply('Tampo de mesa', 1, 'UN');
        $mdf = $this->supply('Chapa MDF', 10, 'M2');
        Sanctum::actingAs($admin);

        $this->putJson("/api/v1/stock/supplies/{$top->id}/composition", [
            'items' => [
                ['supply_id' => $mdf->id, 'quantity' => 2],
            ],
        ])->assertOk()
            ->assertJsonPath('data.0.component_supply.name', 'Chapa MDF')
            ->assertJsonPath('data.0.quantity_per_unit', '2.0000');

        $this->postJson("/api/v1/stock/supplies/{$top->id}/manufacture", [
            'quantity' => 3,
            'notes' => 'Lote de teste',
        ])->assertCreated()
            ->assertJsonPath('data.supply.current_stock', '4.0000');

        $this->assertSame(4.0, (float) $mdf->fresh()->current_stock);
        $this->assertDatabaseHas('stock_movements', [
            'item_id' => $mdf->id,
            'movement_type' => 'manufacturing_input',
            'quantity' => 6,
            'previous_stock' => 10,
            'new_stock' => 4,
        ]);
        $this->assertDatabaseHas('stock_movements', [
            'item_id' => $top->id,
            'movement_type' => 'manufacturing_output',
            'quantity' => 3,
            'previous_stock' => 1,
            'new_stock' => 4,
        ]);
        $this->assertDatabaseCount('supply_production_batches', 1);
        $this->assertDatabaseCount('stock_movements', 2);
    }

    public function test_half_a_manufactured_supply_consumes_half_its_recipe(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'admin', 'status' => true]));
        $output = $this->supply('Capa', 0, 'UN');
        $fabric = $this->supply('Courvin', 10, 'M');
        $this->putJson("/api/v1/stock/supplies/{$output->id}/composition", [
            'items' => [['supply_id' => $fabric->id, 'quantity' => 3]],
        ])->assertOk();

        $this->postJson("/api/v1/stock/supplies/{$output->id}/manufacture", [
            'quantity' => 0.5,
        ])->assertCreated()->assertJsonPath('data.supply.current_stock', '0.5000');

        $this->assertSame(8.5, (float) $fabric->fresh()->current_stock);
        $this->assertDatabaseHas('stock_movements', [
            'item_id' => $fabric->id,
            'movement_type' => 'manufacturing_input',
            'quantity' => 1.5,
            'previous_stock' => 10,
            'new_stock' => 8.5,
        ]);
    }

    public function test_composition_rejects_self_reference_and_indirect_cycles(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'status' => true]);
        $top = $this->supply('Tampo');
        $panel = $this->supply('Painel');
        Sanctum::actingAs($admin);

        $this->putJson("/api/v1/stock/supplies/{$top->id}/composition", [
            'items' => [['supply_id' => $top->id, 'quantity' => 1]],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('items');

        $this->putJson("/api/v1/stock/supplies/{$top->id}/composition", [
            'items' => [['supply_id' => $panel->id, 'quantity' => 1]],
        ])->assertOk();

        $this->putJson("/api/v1/stock/supplies/{$panel->id}/composition", [
            'items' => [['supply_id' => $top->id, 'quantity' => 1]],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('items');

        $this->assertDatabaseMissing('supply_compositions', [
            'output_supply_id' => $panel->id,
            'component_supply_id' => $top->id,
        ]);
    }

    public function test_each_m2_component_uses_its_own_piece_dimensions(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'admin', 'status' => true]));
        $top = $this->supply('Tampa', 0, 'UN');
        $leather = $this->supply('Couro', 10, 'M2');
        $foam = $this->supply('Espuma', 10, 'M2');

        $this->putJson("/api/v1/stock/supplies/{$top->id}/composition", [
            'items' => [
                ['supply_id' => $leather->id, 'quantity' => 1, 'pieces' => [['height_cm' => 40, 'width_cm' => 40, 'quantity' => 1]]],
                ['supply_id' => $foam->id, 'quantity' => 1, 'pieces' => [['height_cm' => 20, 'width_cm' => 20, 'quantity' => 1]]],
            ],
        ])->assertOk()
            ->assertJsonPath('data.0.quantity_per_unit', '0.1600')
            ->assertJsonPath('data.0.pieces.0.height_cm', 40)
            ->assertJsonPath('data.1.quantity_per_unit', '0.0400')
            ->assertJsonPath('data.1.pieces.0.width_cm', 20);
    }

    public function test_manufacturing_respects_active_reservations_and_rolls_back(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'status' => true]);
        $top = $this->supply('Tampo', 0, 'UN');
        $mdf = $this->supply('MDF', 10, 'M2');
        $order = Orders::query()->create([
            'order_id' => 'RESERVED-1',
            'client_id' => 1,
            'order_sequence' => '1',
            'client_name' => 'Cliente',
            'order_date' => now(),
            'order_status' => 'pending',
        ]);
        $productionProduct = Products::query()->create([
            'order_id' => $order->order_id,
            'product_description' => 'Mesa',
            'product_status' => 'pending',
            'external_item_id' => 991122,
        ]);
        StockReservation::query()->create([
            'production_product_id' => $productionProduct->id,
            'supply_id' => $mdf->id,
            'quantity' => 8,
            'status' => 'active',
            'reserved_by' => $admin->id,
            'reserved_at' => now(),
        ]);
        Sanctum::actingAs($admin);

        $this->putJson("/api/v1/stock/supplies/{$top->id}/composition", [
            'items' => [['supply_id' => $mdf->id, 'quantity' => 2]],
        ])->assertOk();

        $this->postJson("/api/v1/stock/supplies/{$top->id}/manufacture", [
            'quantity' => 2,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('quantity');

        $this->assertSame(10.0, (float) $mdf->fresh()->current_stock);
        $this->assertSame(0.0, (float) $top->fresh()->current_stock);
        $this->assertDatabaseCount('supply_production_batches', 0);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_operator_with_view_capability_can_read_but_cannot_change_or_manufacture(): void
    {
        $operator = User::factory()->create(['role' => 'operator', 'status' => true]);
        $stage = Stage::query()->create(['stage_key' => 'view-stock', 'stage_name' => 'Consulta', 'active' => true]);
        $operator->stages()->attach($stage->id, ['active' => true]);
        StockSetting::current()->responsibleStages()->sync([
            $stage->id => ['permission' => StockSetting::PERMISSION_VIEW, 'can_view' => true],
        ]);
        $top = $this->supply('Tampo');
        $mdf = $this->supply('MDF', 10, 'M2');
        Sanctum::actingAs($operator);

        $this->getJson("/api/v1/stock/supplies/{$top->id}/composition")
            ->assertOk();
        $this->putJson("/api/v1/stock/supplies/{$top->id}/composition", [
            'items' => [['supply_id' => $mdf->id, 'quantity' => 1]],
        ])->assertForbidden();
        $this->postJson("/api/v1/stock/supplies/{$top->id}/manufacture", [
            'quantity' => 1,
        ])->assertForbidden();

        $this->assertDatabaseCount('supply_compositions', 0);
        $this->assertDatabaseCount('stock_movements', 0);
    }

    public function test_component_can_be_shared_across_output_variations_with_same_or_distinct_values(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'admin', 'status' => true]));
        $output = $this->supply('Capa', 0, 'UN');
        $default = $output->variations()->where('is_default', true)->firstOrFail();
        $blue = $output->variations()->create(['name' => 'Azul', 'unit_measure' => 'UN', 'current_stock' => 0, 'minimum_stock' => 0, 'status' => 'active']);
        $red = $output->variations()->create(['name' => 'Vermelha', 'unit_measure' => 'UN', 'current_stock' => 0, 'minimum_stock' => 0, 'status' => 'active']);
        $glue = $this->supply('Cola', 10, 'L');
        $fabric = $this->supply('Tecido', 10, 'M');
        $existing = $this->supply('Espuma existente', 10, 'UN');
        $output->manufacturingComponents()->create([
            'output_supply_variation_id' => $blue->id,
            'component_supply_id' => $existing->id,
            'component_supply_variation_id' => $existing->variations()->value('id'),
            'quantity_per_unit' => 3,
        ]);

        $this->putJson("/api/v1/stock/supplies/{$output->id}/composition", [
            'output_supply_variation_id' => $default->id,
            'items' => [
                [
                    'supply_id' => $glue->id,
                    'supply_variation_id' => $glue->variations()->value('id'),
                    'quantity' => 0.05,
                    'share_with_all_variations' => true,
                    'use_same_values' => false,
                    'shared_values' => [
                        ['target_variation_id' => $blue->id, 'supply_variation_id' => $glue->variations()->value('id'), 'quantity' => 0.1],
                        ['target_variation_id' => $red->id, 'supply_variation_id' => $glue->variations()->value('id'), 'quantity' => 0.2],
                    ],
                ],
                [
                    'supply_id' => $fabric->id,
                    'supply_variation_id' => $fabric->variations()->value('id'),
                    'quantity' => 1.5,
                    'share_with_all_variations' => true,
                    'use_same_values' => true,
                ],
            ],
        ])->assertOk()
            ->assertJsonPath('data.0.component_supply.name', 'Cola');

        $this->assertDatabaseHas('supply_compositions', ['output_supply_variation_id' => $default->id, 'component_supply_id' => $glue->id, 'quantity_per_unit' => 0.05]);
        $this->assertDatabaseHas('supply_compositions', ['output_supply_variation_id' => $blue->id, 'component_supply_id' => $glue->id, 'quantity_per_unit' => 0.1]);
        $this->assertDatabaseHas('supply_compositions', ['output_supply_variation_id' => $red->id, 'component_supply_id' => $glue->id, 'quantity_per_unit' => 0.2]);
        $this->assertDatabaseHas('supply_compositions', ['output_supply_variation_id' => $blue->id, 'component_supply_id' => $fabric->id, 'quantity_per_unit' => 1.5]);
        $this->assertDatabaseHas('supply_compositions', ['output_supply_variation_id' => $red->id, 'component_supply_id' => $fabric->id, 'quantity_per_unit' => 1.5]);
        $this->assertDatabaseHas('supply_compositions', ['output_supply_variation_id' => $blue->id, 'component_supply_id' => $existing->id, 'quantity_per_unit' => 3]);
    }

    private function supply(string $name, float $stock = 0, string $unit = 'UN'): Supply
    {
        return Supply::query()->create([
            'name' => $name,
            'unit_measure' => $unit,
            'current_stock' => $stock,
            'minimum_stock' => 0,
            'status' => 'active',
        ]);
    }
}
