<?php

namespace Tests\Feature;

use App\Models\ProdutoVhsys;
use App\Models\Supply;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProductSupplyCompositionTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_save_and_list_decimal_composition(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'admin', 'status' => true]));
        $product = $this->product();
        $fabric = Supply::query()->create(['name' => 'Tecido', 'unit_measure' => 'm', 'current_stock' => 10, 'minimum_stock' => 1, 'status' => 'active']);
        $foam = Supply::query()->create(['name' => 'Espuma', 'unit_measure' => 'kg', 'current_stock' => 10, 'minimum_stock' => 1, 'status' => 'active']);

        $this->putJson("/api/v1/produtos-vhsys/{$product->id}/insumos", ['items' => [
            ['supply_id' => $fabric->id, 'quantity' => 2.5],
            ['supply_id' => $foam->id, 'quantity' => 0.75],
        ]])->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.supply.unit_measure', 'm');

        $this->getJson("/api/v1/produtos-vhsys/{$product->id}/insumos")
            ->assertOk()->assertJsonPath('data.1.supply.name', 'Espuma');
        $this->assertDatabaseHas('product_supply_compositions', ['product_id' => $product->id, 'supply_id' => $fabric->id, 'quantity' => 2.5]);
    }

    public function test_composition_rejects_duplicate_zero_and_inactive_supplies(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'admin', 'status' => true]));
        $product = $this->product();
        $active = Supply::query()->create(['name' => 'Cola', 'unit_measure' => 'L', 'current_stock' => 1, 'minimum_stock' => 0, 'status' => 'active']);
        $inactive = Supply::query()->create(['name' => 'Antigo', 'unit_measure' => 'un', 'current_stock' => 1, 'minimum_stock' => 0, 'status' => 'inactive']);

        $this->putJson("/api/v1/produtos-vhsys/{$product->id}/insumos", ['items' => [
            ['supply_id' => $active->id, 'quantity' => 1], ['supply_id' => $active->id, 'quantity' => 2],
        ]])->assertStatus(422)->assertJsonValidationErrors('items.1.supply_id');
        $this->putJson("/api/v1/produtos-vhsys/{$product->id}/insumos", ['items' => [['supply_id' => $active->id, 'quantity' => 0]]])
            ->assertStatus(422)->assertJsonValidationErrors('items.0.quantity');
        $this->putJson("/api/v1/produtos-vhsys/{$product->id}/insumos", ['items' => [['supply_id' => $inactive->id, 'quantity' => 1]]])
            ->assertStatus(422)->assertJsonValidationErrors('items.0.supply_id');
    }

    public function test_m2_composition_returns_saved_measurements_and_calculated_total(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'admin', 'status' => true]));
        $product = $this->product();
        $board = Supply::query()->create(['name' => 'MDF', 'unit_measure' => 'M2', 'current_stock' => 10, 'minimum_stock' => 1, 'status' => 'active']);

        $this->putJson("/api/v1/produtos-vhsys/{$product->id}/insumos", ['items' => [[
            'supply_id' => $board->id,
            'quantity' => 1,
            'piece_quantity' => 2,
            'height_cm' => 100.5,
            'width_cm' => 50,
        ]]])->assertOk()
            ->assertJsonPath('data.0.piece_quantity', '2.0000')
            ->assertJsonPath('data.0.height_cm', '100.50')
            ->assertJsonPath('data.0.width_cm', '50.00')
            ->assertJsonPath('data.0.quantity', '1.0050');

        $this->getJson("/api/v1/produtos-vhsys/{$product->id}/insumos")
            ->assertOk()
            ->assertJsonPath('data.0.piece_quantity', '2.0000')
            ->assertJsonPath('data.0.height_cm', '100.50')
            ->assertJsonPath('data.0.width_cm', '50.00')
            ->assertJsonPath('data.0.quantity', '1.0050');
    }

    public function test_m2_composition_sums_multiple_pieces_and_returns_the_list(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'admin', 'status' => true]));
        $product = $this->product();
        $board = Supply::query()->create(['name' => 'MDF múltiplos cortes', 'unit_measure' => 'M2', 'current_stock' => 10, 'minimum_stock' => 1, 'status' => 'active']);

        $this->putJson("/api/v1/produtos-vhsys/{$product->id}/insumos", ['items' => [[
            'supply_id' => $board->id,
            'quantity' => 999,
            'pieces' => [
                ['height_cm' => 100, 'width_cm' => 50, 'quantity' => 2],
                ['height_cm' => 40, 'width_cm' => 25, 'quantity' => 3],
            ],
        ]]])->assertOk()
            ->assertJsonPath('data.0.quantity', '1.3000')
            ->assertJsonPath('data.0.piece_quantity', '5.0000')
            ->assertJsonCount(2, 'data.0.pieces')
            ->assertJsonPath('data.0.pieces.1.height_cm', 40)
            ->assertJsonPath('data.0.pieces.1.width_cm', 25)
            ->assertJsonPath('data.0.pieces.1.quantity', 3);

        $this->getJson("/api/v1/produtos-vhsys/{$product->id}/insumos")
            ->assertOk()
            ->assertJsonPath('data.0.quantity', '1.3000')
            ->assertJsonCount(2, 'data.0.pieces');
    }

    public function test_operator_cannot_manage_composition(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'operator', 'status' => true]));
        $product = $this->product();
        $this->getJson("/api/v1/produtos-vhsys/{$product->id}/insumos")->assertForbidden();
    }

    private function product(): ProdutoVhsys
    {
        return ProdutoVhsys::query()->create(['id_vhsys' => 999, 'nome' => 'Cadeira', 'ativo' => true, 'dados_json' => []]);
    }
}
