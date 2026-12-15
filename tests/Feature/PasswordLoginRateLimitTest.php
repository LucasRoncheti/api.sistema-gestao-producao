<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class PasswordLoginRateLimitTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        RateLimiter::clear('password-login:ip:127.0.0.1');
    }

    public function test_password_login_is_blocked_after_five_failed_attempts(): void
    {
        $user = User::factory()->create([
            'login' => 'admin@linea.test',
            'password' => Hash::make('senha-correta'),
            'status' => true,
        ]);

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $response = $this->postJson('/api/v1/login', [
                'login' => $user->login,
                'password' => 'senha-incorreta',
            ])->assertUnauthorized()
                ->assertJsonPath('message', 'Credenciais inválidas.')
                ->assertJsonPath('attempts_remaining', 5 - $attempt);

            if ($attempt === 5) {
                $response->assertHeader('Retry-After');
                $this->assertGreaterThan(0, $response->json('retry_after_seconds'));
                $this->assertLessThanOrEqual(900, $response->json('retry_after_seconds'));
                $this->assertSame((string) $response->json('retry_after_seconds'), $response->headers->get('Retry-After'));
            } else {
                $response->assertJsonMissingPath('retry_after_seconds');
                $response->assertHeaderMissing('Retry-After');
            }
        }

        $this->postJson('/api/v1/login', [
            'login' => $user->login,
            'password' => 'senha-correta',
        ])->assertStatus(429)
            ->assertHeader('Retry-After')
            ->assertJsonPath('message', 'Muitas tentativas de login. Aguarde antes de tentar novamente.');
    }

    public function test_successful_login_clears_failed_attempts(): void
    {
        $user = User::factory()->create([
            'login' => 'gestor@linea.test',
            'password' => Hash::make('senha-correta'),
            'status' => true,
        ]);

        $this->postJson('/api/v1/login', ['login' => $user->login, 'password' => 'errada'])->assertUnauthorized();
        $this->postJson('/api/v1/login', ['login' => strtoupper($user->login), 'password' => 'senha-correta'])->assertOk();

        $this->postJson('/api/v1/login', ['login' => $user->login, 'password' => 'errada'])->assertUnauthorized()
            ->assertJsonPath('attempts_remaining', 4);
    }

    public function test_password_login_is_allowed_after_the_lock_expires(): void
    {
        $user = User::factory()->create([
            'login' => 'bloqueado@linea.test',
            'password' => Hash::make('senha-correta'),
            'status' => true,
        ]);

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson('/api/v1/login', ['login' => $user->login, 'password' => 'errada'])
                ->assertUnauthorized();
        }

        $this->postJson('/api/v1/login', ['login' => $user->login, 'password' => 'senha-correta'])
            ->assertStatus(429);

        $this->travel(901)->seconds();

        $this->postJson('/api/v1/login', ['login' => $user->login, 'password' => 'senha-correta'])
            ->assertOk();
    }

    public function test_disabled_user_receives_same_generic_failure_message(): void
    {
        $user = User::factory()->create([
            'login' => 'desativado@linea.test',
            'password' => Hash::make('senha-correta'),
            'status' => false,
        ]);

        $this->postJson('/api/v1/login', ['login' => $user->login, 'password' => 'senha-correta'])
            ->assertUnauthorized()
            ->assertJsonPath('message', 'Credenciais inválidas.');
    }
}
