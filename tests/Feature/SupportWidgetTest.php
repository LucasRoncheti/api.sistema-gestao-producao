<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SupportWidgetTest extends TestCase
{
    use RefreshDatabase;

    public function test_authenticated_user_receives_signed_widget_identity(): void
    {
        config([
            'services.support_widget.identity_secret' => 'shared-secret',
            'services.support_widget.system_name' => 'Linea Producao',
        ]);

        $user = User::factory()->create([
            'name' => 'Lucas Admin',
            'login' => 'lucas@example.com',
            'role' => 'admin',
            'status' => true,
        ]);

        $response = $this->actingAs($user)
            ->getJson('/api/v1/support-widget/identity')
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('user.id', (string) $user->id)
            ->assertJsonPath('user.email', 'lucas@example.com')
            ->assertJsonPath('user.company', 'Linea Producao');

        $identity = $response->json('user');
        $expectedSignature = hash_hmac(
            'sha256',
            json_encode($identity, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'shared-secret',
        );

        $this->assertSame($expectedSignature, $response->json('user_signature'));
    }

    public function test_support_users_requires_configured_token(): void
    {
        config(['services.support_widget.support_api_token' => 'support-token']);

        User::factory()->create([
            'name' => 'Usuario Ativo',
            'login' => 'ativo@example.com',
            'status' => true,
        ]);
        User::factory()->create([
            'name' => 'Usuario Sem Email',
            'login' => 'usuario-sem-email',
            'status' => true,
        ]);
        User::factory()->create([
            'name' => 'Usuario Inativo',
            'login' => 'inativo@example.com',
            'status' => false,
        ]);

        $this->getJson('/api/v1/support-users')
            ->assertUnauthorized();

        $this->withToken('support-token')
            ->getJson('/api/v1/support-users')
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('data.count', 1)
            ->assertJsonPath('data.users.0.nome', 'Usuario Ativo')
            ->assertJsonPath('data.users.0.email', 'ativo@example.com');
    }
}
