<?php

namespace Tests\Feature;

use App\Models\Orders;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProductionOrderAlertTest extends TestCase
{
    use RefreshDatabase;

    public function test_operator_acknowledgement_clears_the_shared_panel_alert(): void
    {
        $operator = $this->user('operator');
        $secondOperator = $this->user('operator', 'operator2@linea.test');
        $panel = $this->user('painel', 'painel@linea.test');

        Orders::query()->create([
            'order_id' => 'NEW-1',
            'client_id' => 1,
            'order_sequence' => '3001',
            'client_name' => 'Cliente teste',
            'order_date' => now(),
            'order_status' => 'in_progress',
        ]);

        Sanctum::actingAs($panel);
        $alertId = $this->getJson('/api/v1/production/order-alerts')
            ->assertOk()
            ->assertJsonPath('count', 1)
            ->assertJsonPath('alerts.0.order_number', '#3001')
            ->json('alerts.0.id');

        Sanctum::actingAs($operator);
        $this->postJson('/api/v1/production/order-alerts/acknowledge', ['alert_ids' => [$alertId]])
            ->assertOk()
            ->assertJsonPath('acknowledged_count', 1);

        Sanctum::actingAs($panel);
        $this->getJson('/api/v1/production/order-alerts')
            ->assertOk()
            ->assertJsonPath('count', 0);

        Sanctum::actingAs($secondOperator);
        $this->getJson('/api/v1/production/order-alerts')
            ->assertOk()
            ->assertJsonPath('count', 1)
            ->assertJsonPath('alerts.0.id', $alertId);
    }

    public function test_panel_cannot_acknowledge_alerts(): void
    {
        Sanctum::actingAs($this->user('painel'));

        $this->postJson('/api/v1/production/order-alerts/acknowledge', ['alert_ids' => [1]])
            ->assertForbidden();
    }

    private function user(string $role, string $login = 'usuario@linea.test'): User
    {
        return User::query()->create([
            'name' => ucfirst($role),
            'login' => $login,
            'password' => Hash::make('secret'),
            'barcode' => random_int(100000000, 999999999),
            'role' => $role,
            'status' => true,
        ]);
    }
}
