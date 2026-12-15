<?php

namespace Tests\Feature;

use App\Models\ProdutoVhsys;
use App\Models\StockMovement;
use App\Models\Supply;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProductVariationDeletionTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_deletes_unused_variation_and_its_composition_only(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'admin', 'status' => true]));
        $product = $this->product();
        $default = $product->variations()->firstOrFail();
        $variation = $product->variations()->create(['name' => 'Cópia', 'status' => 'active']);
        $supply = Supply::query()->create(['name' => 'Couro', 'unit_measure' => 'M', 'status' => 'active']);
        $variation->compositions()->create(['product_id' => $product->id, 'supply_id' => $supply->id, 'quantity' => 0.5]);
        $this->deleteJson("/api/v1/produtos-vhsys/{$product->id}/variations/{$variation->id}")->assertOk();
        $this->assertDatabaseMissing('product_variations', ['id' => $variation->id]);
        $this->assertDatabaseMissing('product_supply_compositions', ['product_variation_id' => $variation->id]);
        $this->assertDatabaseHas('product_variations', ['id' => $default->id]);
        $this->assertDatabaseHas('supplies', ['id' => $supply->id]);
    }

    public function test_default_stock_and_movement_history_block_deletion(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'admin', 'status' => true]));
        $product = $this->product();
        $default = $product->variations()->firstOrFail();
        $variation = $product->variations()->create(['name' => 'Azul', 'status' => 'active', 'current_stock' => 0.5]);
        $this->deleteJson("/api/v1/produtos-vhsys/{$product->id}/variations/{$default->id}")->assertUnprocessable();
        $this->deleteJson("/api/v1/produtos-vhsys/{$product->id}/variations/{$variation->id}")->assertUnprocessable();
        $variation->update(['current_stock' => 0]);
        StockMovement::query()->create(['item_type' => 'product', 'item_id' => $product->id, 'product_variation_id' => $variation->id, 'movement_type' => 'exit', 'quantity' => 0.5, 'previous_stock' => 0.5, 'new_stock' => 0]);
        $this->deleteJson("/api/v1/produtos-vhsys/{$product->id}/variations/{$variation->id}")->assertUnprocessable();
        $this->assertDatabaseHas('product_variations', ['id' => $variation->id]);
        $this->assertDatabaseHas('stock_movements', ['product_variation_id' => $variation->id]);
    }

    public function test_another_product_or_operator_cannot_delete_the_variation(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'admin', 'status' => true]));
        $product = $this->product();
        $other = $this->product();
        $variation = $product->variations()->create(['name' => 'Azul', 'status' => 'active']);
        $this->deleteJson("/api/v1/produtos-vhsys/{$other->id}/variations/{$variation->id}")->assertNotFound();
        Sanctum::actingAs(User::factory()->create(['role' => 'operator', 'status' => true]));
        $this->deleteJson("/api/v1/produtos-vhsys/{$product->id}/variations/{$variation->id}")->assertForbidden();
        $this->assertDatabaseHas('product_variations', ['id' => $variation->id]);
    }

    public function test_status_switch_changes_only_status_and_can_be_reversed(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'admin', 'status' => true]));
        $product = $this->product();
        $variation = $product->variations()->create(['name' => 'Azul', 'status' => 'active', 'current_stock' => 0.5, 'attributes' => ['cor' => 'Azul'], 'notes' => 'Preservar']);
        $supply = Supply::query()->create(['name' => 'Couro', 'unit_measure' => 'M', 'status' => 'active']);
        $composition = $variation->compositions()->create(['product_id' => $product->id, 'supply_id' => $supply->id, 'quantity' => 0.5]);
        foreach (['inactive', 'active'] as $status) {
            $this->patchJson("/api/v1/produtos-vhsys/{$product->id}/variations/{$variation->id}/status", ['status' => $status, 'name' => 'Não alterar'])
                ->assertOk()->assertJsonPath('data.status', $status);
            $this->assertDatabaseHas('product_variations', ['id' => $variation->id, 'name' => 'Azul', 'current_stock' => 0.5, 'notes' => 'Preservar']);
            $this->assertSame(['cor' => 'Azul'], $variation->fresh()->getAttribute('attributes'));
            $this->assertDatabaseHas('product_supply_compositions', ['id' => $composition->id, 'quantity' => 0.5]);
        }
    }

    public function test_status_switch_validates_status_product_scope_and_admin_role(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'admin', 'status' => true]));
        $product = $this->product();
        $other = $this->product();
        $variation = $product->variations()->firstOrFail();
        $this->patchJson("/api/v1/produtos-vhsys/{$product->id}/variations/{$variation->id}/status", ['status' => 'unknown'])->assertUnprocessable();
        $this->patchJson("/api/v1/produtos-vhsys/{$other->id}/variations/{$variation->id}/status", ['status' => 'inactive'])->assertNotFound();
        Sanctum::actingAs(User::factory()->create(['role' => 'operator', 'status' => true]));
        $this->patchJson("/api/v1/produtos-vhsys/{$product->id}/variations/{$variation->id}/status", ['status' => 'inactive'])->assertForbidden();
        $this->assertDatabaseHas('product_variations', ['id' => $variation->id, 'status' => 'active']);
    }

    private function product(): ProdutoVhsys
    {
        return ProdutoVhsys::query()->create(['id_vhsys' => fake()->unique()->numberBetween(1000, 9999), 'nome' => 'Cadeira', 'ativo' => true, 'dados_json' => []]);
    }
}
