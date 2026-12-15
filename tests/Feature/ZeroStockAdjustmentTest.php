<?php

namespace Tests\Feature;

use App\Models\ProdutoVhsys;
use App\Models\Supply;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ZeroStockAdjustmentTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_zero_product_and_supply_stock_by_adjustment_or_correction(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'status' => true]);
        Sanctum::actingAs($admin);
        foreach (['adjustment', 'correction'] as $movementType) {
            $product = ProdutoVhsys::query()->create(['id_vhsys' => fake()->unique()->numberBetween(1000, 9999), 'nome' => 'Cadeira', 'ativo' => true, 'estoque_informado' => 5, 'dados_json' => []]);
            $supply = Supply::query()->create(['name' => 'Couro', 'unit_measure' => 'M2', 'current_stock' => 5, 'sheet_height_cm' => 140, 'sheet_width_cm' => 100, 'status' => 'active']);
            foreach ([['product', $product, []], ['supply', $supply, []], ['supply', $supply, ['input_quantity' => 0, 'input_unit' => 'linear_meter']], ['supply', $supply, ['unit_quantity' => 0]]] as [$type, $item, $measure]) {
                $variation = $item->variations()->where('is_default', true)->firstOrFail();
                $variation->update(['current_stock' => 5]);
                $other = $item->variations()->firstOrCreate(['name' => 'Outra'], ['unit_measure' => 'M2', 'current_stock' => 2, 'status' => 'active']);
                $this->postJson('/api/v1/stock/movements', [
                    'item_type' => $type, 'item_id' => $item->id, 'variation_id' => $variation->id,
                    'movement_type' => $movementType, 'quantity' => 0, ...$measure,
                ])->assertCreated()->assertJsonPath('data.new_stock', '0.0000');
                $this->assertSame(0.0, (float) $variation->fresh()->current_stock);
                $this->assertSame(2.0, (float) $other->fresh()->current_stock);
                $this->assertDatabaseHas('stock_movements', ['item_type' => $type, 'item_id' => $item->id, 'movement_type' => $movementType, 'previous_stock' => 5, 'new_stock' => 0, 'quantity' => 0, 'user_id' => $admin->id]);
            }
        }
    }

    public function test_zero_entries_exits_and_negative_or_empty_counts_are_rejected(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'admin', 'status' => true]));
        $supply = Supply::query()->create(['name' => 'Couro', 'unit_measure' => 'M', 'current_stock' => 5, 'status' => 'active']);
        foreach ([['entry', 0], ['exit', 0], ['adjustment', -1], ['correction', -1], ['adjustment', '']] as [$type, $quantity]) {
            $this->postJson('/api/v1/stock/movements', [
                'item_type' => 'supply', 'item_id' => $supply->id, 'movement_type' => $type, 'quantity' => $quantity,
            ])->assertUnprocessable()->assertJsonValidationErrors('quantity');
        }
        $this->assertSame(5.0, (float) $supply->fresh()->current_stock);
        $this->assertDatabaseCount('stock_movements', 0);
    }
}
