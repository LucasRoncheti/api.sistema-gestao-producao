<?php

namespace Tests\Feature;

use App\Models\ProdutoVhsys;
use App\Models\Supply;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProductCompositionRemovalTest extends TestCase
{
    use RefreshDatabase;

    public function test_removal_respects_current_or_all_variations_and_product_scope(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'admin', 'status' => true]));
        foreach ([false, true] as $all) {
            $product = $this->product();
            $otherProduct = $this->product();
            $current = $product->variations()->firstOrFail();
            $inactive = $product->variations()->create(['name' => 'Inativa', 'status' => 'inactive']);
            $active = $product->variations()->create(['name' => 'Azul', 'status' => 'active']);
            $other = $otherProduct->variations()->firstOrFail();
            $removed = Supply::query()->create(['name' => 'Couro', 'unit_measure' => 'M', 'status' => 'active']);
            $kept = Supply::query()->create(['name' => 'Cola', 'unit_measure' => 'L', 'status' => 'active']);
            foreach ([$current, $inactive, $active, $other] as $variation) {
                foreach ([$removed, $kept] as $supply) {
                    $variation->compositions()->create(['product_id' => $variation->product_id, 'supply_id' => $supply->id, 'supply_variation_id' => $supply->variations()->value('id'), 'quantity' => 0.5]);
                }
            }
            $this->putJson("/api/v1/produtos-vhsys/{$product->id}/insumos", [
                'product_variation_id' => $current->id,
                'remove_from_all_supply_ids' => $all ? [$removed->id] : [],
                'items' => [['supply_id' => $kept->id, 'quantity' => 0.5]],
            ])->assertOk()->assertJsonCount(1, 'data');
            $this->assertDatabaseMissing('product_supply_compositions', ['product_variation_id' => $current->id, 'supply_id' => $removed->id]);
            foreach ([$inactive, $active] as $variation) {
                $this->assertSame($all ? 0 : 1, $variation->compositions()->where('supply_id', $removed->id)->count());
                $this->assertSame(1, $variation->compositions()->where('supply_id', $kept->id)->count());
            }
            $this->assertSame(2, $other->compositions()->count());
            $this->assertDatabaseHas('supplies', ['id' => $removed->id]);
        }
    }

    public function test_invalid_or_conflicting_removal_does_not_change_any_composition(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'admin', 'status' => true]));
        $product = $this->product();
        $supply = Supply::query()->create(['name' => 'Couro', 'unit_measure' => 'M', 'status' => 'active']);
        $variation = $product->variations()->firstOrFail();
        $variation->compositions()->create(['product_id' => $product->id, 'supply_id' => $supply->id, 'quantity' => 0.5]);
        foreach ([[999999], [$supply->id, $supply->id], [$supply->id]] as $ids) {
            $this->putJson("/api/v1/produtos-vhsys/{$product->id}/insumos", [
                'items' => [['supply_id' => $supply->id, 'quantity' => 1]],
                'remove_from_all_supply_ids' => $ids,
            ])->assertUnprocessable();
            $this->assertDatabaseHas('product_supply_compositions', ['product_variation_id' => $variation->id, 'supply_id' => $supply->id, 'quantity' => 0.5]);
        }
    }

    public function test_operator_cannot_remove_components(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'operator', 'status' => true]));
        $product = $this->product();
        $this->putJson("/api/v1/produtos-vhsys/{$product->id}/insumos", ['items' => [], 'remove_from_all_supply_ids' => []])->assertForbidden();
    }

    private function product(): ProdutoVhsys
    {
        return ProdutoVhsys::query()->create(['id_vhsys' => fake()->unique()->numberBetween(1000, 9999), 'nome' => 'Cadeira', 'ativo' => true, 'dados_json' => []]);
    }
}
