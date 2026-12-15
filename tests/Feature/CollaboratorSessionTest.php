<?php

namespace Tests\Feature;

use App\Models\Collaborator;
use App\Models\CollaboratorFunction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class CollaboratorSessionTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_admin_manages_collaborators_and_pattern_is_never_exposed(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        Sanctum::actingAs($admin);
        $function = CollaboratorFunction::query()->where('name', 'Costureiro')->firstOrFail();

        $response = $this->postJson('/api/v1/collaborators', [
            'name' => 'Maria', 'function_id' => $function->id, 'pattern' => '1258',
        ])->assertCreated()->assertJsonMissingPath('pattern_hash');

        $this->assertTrue(Hash::check('1258', Collaborator::findOrFail($response->json('id'))->pattern_hash));

        Sanctum::actingAs(User::factory()->create(['role' => 'operator']));
        $this->getJson('/api/v1/collaborators')->assertForbidden();
    }

    public function test_admin_can_create_a_function_and_assign_it_to_a_collaborator(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));

        $functionId = $this->postJson('/api/v1/collaborator-functions', ['name' => 'Marceneiro'])
            ->assertCreated()->json('id');

        $this->postJson('/api/v1/collaborators', [
            'name' => 'Carlos', 'function_id' => $functionId, 'pattern' => '2589',
        ])->assertCreated()->assertJsonPath('function_ref.name', 'Marceneiro');

        $this->assertDatabaseHas('collaborators', [
            'name' => 'Carlos', 'function_id' => $functionId, 'function' => 'Marceneiro',
        ]);
    }

    public function test_operator_session_expires_and_authorizes_production_actions(): void
    {
        Collaborator::create(['name' => 'João', 'function' => 'gerente', 'pattern_hash' => Hash::make('1478'), 'active' => true]);
        $operator = User::factory()->create(['role' => 'operator']);
        Sanctum::actingAs($operator);

        $this->postJson('/api/v1/production/products/start', [])->assertStatus(423);
        $session = $this->postJson('/api/v1/collaborator-sessions', ['pattern' => '1478'])
            ->assertOk()->assertJsonPath('collaborator.name', 'João')->json();

        $this->withHeader('X-Collaborator-Session', $session['token'])
            ->postJson('/api/v1/production/products/start', [])->assertUnprocessable();

        $this->withHeader('X-Collaborator-Session', $session['token'])
            ->deleteJson('/api/v1/collaborator-sessions/current')->assertNoContent();
        $this->withHeader('X-Collaborator-Session', $session['token'])
            ->postJson('/api/v1/production/products/start', [])->assertStatus(423);
    }

    public function test_cors_allows_collaborator_session_header_for_operational_actions(): void
    {
        $this->withHeaders([
            'Origin' => 'http://localhost:5173',
            'Access-Control-Request-Method' => 'POST',
            'Access-Control-Request-Headers' => 'X-Collaborator-Session, Content-Type',
        ])->options('/api/v1/production/products/start')
            ->assertNoContent()
            ->assertHeader('Access-Control-Allow-Origin', 'http://localhost:5173');

        $allowedHeaders = (string) $this->withHeaders([
            'Origin' => 'http://localhost:5173',
            'Access-Control-Request-Method' => 'POST',
            'Access-Control-Request-Headers' => 'X-Collaborator-Session, Content-Type',
        ])->options('/api/v1/production/products/start')->headers->get('Access-Control-Allow-Headers');

        $this->assertStringContainsStringIgnoringCase('X-Collaborator-Session', $allowedHeaders);
    }
}
