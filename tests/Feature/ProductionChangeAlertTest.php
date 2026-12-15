<?php

namespace Tests\Feature;

use App\Models\Orders;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProductionChangeAlertTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_change_is_shared_with_all_operators_and_panel_until_acknowledged(): void
    {
        $admin = $this->user('admin', 'admin@test.local');
        $operator = $this->user('operator', 'operator@test.local');
        $secondOperator = $this->user('operator', 'operator2@test.local');
        $panel = $this->user('painel', 'panel@test.local');
        $order = $this->order();

        Sanctum::actingAs($admin);
        $this->patchJson("/api/v1/orders/{$order->id}/update-notes", [
            'order_notes' => 'Separar embalagem reforçada',
        ])->assertOk();

        Sanctum::actingAs($panel);
        $alertId = $this->getJson('/api/v1/production/change-alerts')
            ->assertOk()
            ->assertJsonPath('count', 1)
            ->assertJsonPath('alerts.0.order_number', '#4001')
            ->assertJsonPath('alerts.0.changes.0.label', 'Observação interna')
            ->assertJsonPath('alerts.0.changes.0.before', 'Não informado')
            ->assertJsonPath('alerts.0.changes.0.after', 'Separar embalagem reforçada')
            ->json('alerts.0.id');

        Sanctum::actingAs($operator);
        $this->getJson('/api/v1/production/change-alerts')->assertJsonPath('count', 1);
        $this->postJson('/api/v1/production/change-alerts/acknowledge', ['alert_ids' => [$alertId]])
            ->assertOk();

        Sanctum::actingAs($panel);
        $this->getJson('/api/v1/production/change-alerts')->assertJsonPath('count', 0);

        Sanctum::actingAs($secondOperator);
        $this->getJson('/api/v1/production/change-alerts')
            ->assertOk()
            ->assertJsonPath('count', 1)
            ->assertJsonPath('alerts.0.id', $alertId);
    }

    public function test_operator_and_automatic_status_changes_do_not_create_admin_alerts(): void
    {
        $order = $this->order();
        Sanctum::actingAs($this->user('operator'));
        $order->update(['order_notes' => 'Alteração do operador']);
        $order->update(['order_status' => 'done']);

        $this->getJson('/api/v1/production/change-alerts')->assertJsonPath('count', 0);
    }

    public function test_operator_cannot_change_internal_order_notes(): void
    {
        $order = $this->order();
        Sanctum::actingAs($this->user('operator'));

        $this->patchJson("/api/v1/orders/{$order->id}/update-notes", [
            'order_notes' => 'Tentativa sem permissão',
        ])->assertForbidden();

        $this->assertNull($order->fresh()->order_notes);
    }

    private function order(): Orders
    {
        return Orders::query()->create([
            'order_id' => 'CHANGE-1', 'client_id' => 1, 'order_sequence' => '4001',
            'client_name' => 'Cliente teste', 'order_date' => now(), 'order_status' => 'in_progress',
        ]);
    }

    private function user(string $role, string $login = 'user@test.local'): User
    {
        return User::query()->create([
            'name' => ucfirst($role), 'login' => $login, 'password' => Hash::make('secret'),
            'barcode' => random_int(100000000, 999999999), 'role' => $role, 'status' => true,
        ]);
    }
}
