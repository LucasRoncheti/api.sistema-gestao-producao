<?php

namespace Tests\Feature;

use App\Models\Collaborator;
use App\Models\Logs;
use App\Models\Orders;
use App\Models\Products;
use App\Models\Stage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AdminLogsTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_log_list_enriches_context_and_searches_every_visible_identity(): void
    {
        $admin = $this->user('admin', 'admin-auditoria@linea.test');
        $operator = $this->user('operator', 'operador-busca@linea.test');
        $collaborator = Collaborator::query()->create([
            'name' => 'Assinante da Produção',
            'function' => 'Operador',
            'pattern_hash' => Hash::make('1478'),
            'active' => true,
        ]);
        $stage = Stage::query()->create([
            'stage_key' => 'auditoria-stage',
            'stage_name' => 'Montagem de Auditoria',
            'active' => true,
        ]);
        $order = Orders::query()->create([
            'order_id' => 'AUD-900',
            'client_id' => 900,
            'order_sequence' => '9900',
            'client_name' => 'Cliente Pesquisável',
            'order_date' => now(),
            'order_status' => 'in_progress',
        ]);
        $product = Products::query()->create([
            'order_id' => $order->order_id,
            'external_item_id' => 99001,
            'external_product_id' => 99002,
            'product_description' => 'Poltrona de Auditoria',
            'product_quantity' => 1,
            'product_status' => 'pending',
        ]);
        $log = Logs::query()->create([
            'type' => 'update',
            'event_key' => 'task_started',
            'user' => 'Nome histórico do operador',
            'user_id' => $operator->id,
            'collaborator_id' => $collaborator->id,
            'stage_id' => $stage->id,
            'order_record_id' => $order->id,
            'product_item_id' => $product->id,
            'message' => 'Iniciou a tarefa de auditoria.',
        ]);

        Sanctum::actingAs($admin);

        $this->getJson('/api/v1/logs?search='.urlencode('Cliente Pesquisável').'&type=production')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $log->id)
            ->assertJsonPath('data.0.user_login', $operator->login)
            ->assertJsonPath('data.0.collaborator_name', $collaborator->name)
            ->assertJsonPath('data.0.stage_name', $stage->stage_name)
            ->assertJsonPath('data.0.order_number', $order->order_id)
            ->assertJsonPath('data.0.order_sequence', $order->order_sequence)
            ->assertJsonPath('data.0.client_name', $order->client_name)
            ->assertJsonPath('data.0.product_name', $product->product_description);

        $this->getJson('/api/v1/logs?search='.urlencode('Login: '.$operator->login))
            ->assertOk()
            ->assertJsonPath('data.0.id', $log->id);

        $this->getJson('/api/v1/logs?search='.urlencode('Item ID '.$product->id))
            ->assertOk()
            ->assertJsonPath('data.0.id', $log->id);

        $this->getJson('/api/v1/logs?search='.urlencode('Tarefa iniciada'))
            ->assertOk()
            ->assertJsonPath('data.0.id', $log->id);

        Sanctum::actingAs($operator);
        $this->getJson('/api/v1/logs')->assertForbidden();
    }

    private function user(string $role, string $login): User
    {
        return User::query()->create([
            'name' => ucfirst($role).' de auditoria',
            'login' => $login,
            'password' => Hash::make('password'),
            'barcode' => random_int(100000000, 999999999),
            'role' => $role,
            'status' => true,
        ]);
    }
}
