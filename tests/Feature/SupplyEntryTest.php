<?php

namespace Tests\Feature;

use App\Models\Supply;
use App\Models\SupplyComposition;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SupplyEntryTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_registers_supply_entry_and_updates_stock_atomically(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'admin', 'status' => true]));
        $supply = $this->supply();
        $today = now()->toDateString();

        $response = $this->postJson("/api/v1/stock/supplies/{$supply->id}/entries", [
            'quantity' => 12.5,
            'supplier_name' => 'Fornecedor Teste',
            'supplier_document' => '12.345.678/0001-90',
            'invoice_number' => '9876',
            'invoice_series' => '1',
            'invoice_key' => str_repeat('1', 44),
            'invoice_date' => '2026-07-23',
            'received_at' => $today,
            'unit_cost' => 8.4,
            'purchase_order' => 'PC-123',
            'batch_number' => 'LOTE-9',
            'notes' => 'Material conferido.',
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.supply.current_stock', '22.5000')
            ->assertJsonPath('data.movement.movement_type', 'entry')
            ->assertJsonPath('data.entry.total_cost', '105.00');

        $this->assertDatabaseHas('stock_movements', [
            'item_type' => 'supply',
            'item_id' => $supply->id,
            'movement_type' => 'entry',
            'previous_stock' => 10,
            'new_stock' => 22.5,
        ]);
        $this->assertDatabaseHas('supply_entries', [
            'supply_id' => $supply->id,
            'supplier_name' => 'Fornecedor Teste',
            'invoice_number' => '9876',
            'total_cost' => 105,
        ]);

        $this->getJson("/api/v1/stock/movements?movement_type=entry&search=Fornecedor%20Teste&date_from={$today}&date_to={$today}")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.entry.invoice_number', '9876');

        $this->getJson('/api/v1/stock/movements?movement_type=exit')
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_entry_validates_quantity_and_invoice_key(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'admin', 'status' => true]));

        $this->postJson("/api/v1/stock/supplies/{$this->supply()->id}/entries", [
            'quantity' => 0,
            'received_at' => '2026-07-24',
            'invoice_key' => '123',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['quantity', 'invoice_key']);
    }

    public function test_entry_can_consume_manufacturing_components_automatically(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'admin', 'status' => true]));
        $output = $this->supply();
        $output->update(['current_stock' => 0]);
        $output->variations()->where('is_default', true)->update(['current_stock' => 0]);
        $component = Supply::query()->create([
            'name' => 'Espuma', 'unit_measure' => 'M2', 'current_stock' => 10,
            'minimum_stock' => 0, 'status' => 'active',
        ]);
        SupplyComposition::query()->create([
            'output_supply_id' => $output->id,
            'component_supply_id' => $component->id,
            'quantity_per_unit' => 2,
        ]);

        $this->postJson("/api/v1/stock/supplies/{$output->id}/entries", [
            'quantity' => 3,
            'received_at' => now()->toDateString(),
            'consume_components' => true,
        ])->assertCreated()
            ->assertJsonPath('data.movement.movement_type', 'entry');

        $this->assertSame(3.0, (float) $output->fresh()->current_stock);
        $this->assertSame(4.0, (float) $component->fresh()->current_stock);
        $this->assertDatabaseHas('stock_movements', ['item_id' => $component->id, 'movement_type' => 'manufacturing_input', 'quantity' => 6]);
        $this->assertDatabaseCount('supply_entries', 1);
        $this->assertDatabaseCount('supply_production_batches', 1);
    }

    public function test_operator_cannot_register_supply_entry(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'operator', 'status' => true]));

        $this->postJson("/api/v1/stock/supplies/{$this->supply()->id}/entries", [
            'quantity' => 1,
            'received_at' => '2026-07-24',
        ])->assertForbidden();
    }

    public function test_entry_cannot_be_registered_for_inactive_supply(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'admin', 'status' => true]));
        $supply = $this->supply();
        $supply->update(['status' => 'inactive']);

        $this->postJson("/api/v1/stock/supplies/{$supply->id}/entries", [
            'quantity' => 1,
            'received_at' => '2026-07-24',
        ])->assertUnprocessable();

        $this->assertDatabaseCount('stock_movements', 0);
        $this->assertSame('10.0000', $supply->fresh()->current_stock);
    }

    private function supply(): Supply
    {
        return Supply::query()->create([
            'name' => 'Couro preto',
            'unit_measure' => 'M',
            'current_stock' => 10,
            'minimum_stock' => 2,
            'status' => 'active',
        ]);
    }
}
