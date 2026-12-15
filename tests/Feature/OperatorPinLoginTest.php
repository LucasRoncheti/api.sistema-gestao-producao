<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class OperatorPinLoginTest extends TestCase
{
    use RefreshDatabase;

    public function test_operator_can_login_with_enabled_pin(): void
    {
        $operator = User::factory()->create([
            'name' => 'Operador',
            'login' => 'operador@linea.com',
            'role' => 'operator',
            'status' => true,
            'pin_hash' => Hash::make('1234'),
            'pin_login_enabled' => true,
            'operator_route' => '/dashboardOperator',
        ]);

        $response = $this->postJson('/api/v1/operator-pin-login', [
            'pin' => '1234',
        ]);

        $response->assertOk()
            ->assertCookie('access_token')
            ->assertJsonPath('success', true)
            ->assertJsonPath('operator.id', $operator->id)
            ->assertJsonPath('operator.name', 'Operador')
            ->assertJsonPath('operator.login', 'operador@linea.com')
            ->assertJsonPath('operator.role', 'operator')
            ->assertJsonPath('operator.operator_route', '/dashboardOperator')
            ->assertJsonPath('destination_route', '/dashboardOperator')
            ->assertJsonMissingPath('access_token')
            ->assertJsonMissingPath('operator.pin_hash')
            ->assertJsonMissingPath('operator.pin_failed_attempts')
            ->assertJsonMissingPath('operator.locked_until');

        $this->assertDatabaseHas('personal_access_tokens', [
            'tokenable_id' => $operator->id,
            'name' => 'access-token',
        ]);

        $this->assertDatabaseHas('users', [
            'id' => $operator->id,
            'pin_failed_attempts' => 0,
            'locked_until' => null,
        ]);

        $this->assertNotNull($operator->fresh()->last_pin_login_at);
        $this->assertDatabaseHas('logs', [
            'event_key' => 'login',
            'user_id' => $operator->id,
            'user' => 'Operador',
            'message' => 'Fez login por PIN no sistema.',
        ]);
    }

    public function test_invalid_pin_uses_generic_failure_response(): void
    {
        User::factory()->create([
            'role' => 'operator',
            'status' => true,
            'pin_hash' => Hash::make('1234'),
            'pin_login_enabled' => true,
        ]);

        $response = $this->postJson('/api/v1/operator-pin-login', [
            'pin' => '9999',
        ]);

        $response->assertStatus(401)
            ->assertJson([
                'success' => false,
                'message' => 'PIN invalido ou nao autorizado',
            ])
            ->assertJsonMissingPath('operator')
            ->assertJsonMissingPath('pin_hash');
    }

    public function test_panel_user_can_login_with_enabled_pin(): void
    {
        $panel = User::factory()->create([
            'name' => 'Painel',
            'login' => 'painel@linea.com',
            'role' => 'painel',
            'status' => true,
            'pin_hash' => Hash::make('4321'),
            'pin_login_enabled' => true,
            'operator_route' => '/painel-fabrica',
        ]);

        $response = $this->postJson('/api/v1/operator-pin-login', [
            'pin' => '4321',
        ]);

        $response->assertOk()
            ->assertCookie('access_token')
            ->assertJsonPath('success', true)
            ->assertJsonPath('operator.id', $panel->id)
            ->assertJsonPath('operator.role', 'painel')
            ->assertJsonPath('operator.operator_route', '/painel-fabrica')
            ->assertJsonPath('destination_route', '/painel-fabrica')
            ->assertJsonMissingPath('access_token')
            ->assertJsonMissingPath('operator.pin_hash');

        $this->assertNotNull($panel->fresh()->last_pin_login_at);
    }

    public function test_disabled_or_unauthorized_operator_gets_same_generic_failure_response(): void
    {
        User::factory()->create([
            'role' => 'operator',
            'status' => false,
            'pin_hash' => Hash::make('1234'),
            'pin_login_enabled' => true,
        ]);

        $response = $this->postJson('/api/v1/operator-pin-login', [
            'pin' => '1234',
        ]);

        $response->assertStatus(401)
            ->assertJson([
                'success' => false,
                'message' => 'PIN invalido ou nao autorizado',
            ]);
    }
}
