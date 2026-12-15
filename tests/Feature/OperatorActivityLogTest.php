<?php

namespace Tests\Feature;

use App\Models\Collaborator;
use App\Models\Orders;
use App\Models\Products;
use App\Models\Stage;
use App\Models\User;
use App\Services\Audit\OperatorActivityLogger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class OperatorActivityLogTest extends TestCase
{
    use RefreshDatabase;

    public function test_product_snapshot_respects_the_character_limit_including_unicode(): void
    {
        $operator = User::factory()->create(['role' => 'operator', 'status' => true]);
        $order = Orders::query()->create([
            'order_id' => 'AUDIT-LONG', 'order_sequence' => '999', 'client_id' => 1,
            'client_name' => 'Cliente teste', 'order_date' => now(), 'order_status' => 'in_progress',
        ]);

        foreach ([str_repeat('A', 254), str_repeat('A', 255), str_repeat('A', 256), str_repeat('á', 300), str_repeat("e\u{0301}", 200)] as $index => $description) {
            $product = Products::query()->create([
                'order_id' => $order->order_id, 'product_description' => $description, 'product_status' => 'pending',
                'external_item_id' => 96000 + $index, 'external_product_id' => 97000 + $index,
            ]);
            $log = app(OperatorActivityLogger::class)->record($operator, 'task_started', 'Iniciou a tarefa.', product: $product);

            $this->assertLessThanOrEqual(255, mb_strlen($log->product_name));
            $this->assertSame(mb_strlen($description) > 255 ? mb_substr($description, 0, 252).'...' : $description, $log->product_name);
        }
    }

    public function test_operator_only_sees_own_activity_for_an_assigned_stage(): void
    {
        $stage = Stage::create(['stage_key' => 'woodwork', 'stage_name' => 'Marcenaria']);
        $otherStage = Stage::create(['stage_key' => 'sewing', 'stage_name' => 'Costura']);
        $operator = User::factory()->create(['role' => 'operator', 'status' => true]);
        $otherOperator = User::factory()->create(['role' => 'operator', 'status' => true]);
        $operator->stages()->attach([$stage->id, $otherStage->id], ['active' => true]);
        $otherOperator->stages()->attach($stage->id, ['active' => true]);

        $order = Orders::create([
            'order_id' => 'AUDIT-100',
            'order_sequence' => '100',
            'client_id' => 100,
            'client_name' => 'Cliente Auditoria',
            'order_date' => now(),
            'order_status' => 'in_progress',
        ]);
        $product = Products::create([
            'order_id' => $order->order_id,
            'product_description' => 'Poltrona Auditada',
            'product_status' => 'in_progress',
            'current_stage_id' => $stage->id,
            'external_item_id' => 88001,
            'external_product_id' => 88002,
        ]);
        $collaborator = Collaborator::create([
            'name' => 'Lucas Produção',
            'function' => 'Operador',
            'pattern_hash' => 'hash-interno',
            'active' => true,
        ]);
        $logger = app(OperatorActivityLogger::class);
        $logger->record($operator, 'login', 'Fez login por PIN no sistema.');
        $logger->record($operator, 'task_started', 'Iniciou a tarefa.', $product, $stage, $collaborator);
        $logger->record($operator, 'task_started', 'Atividade de outra etapa.', $product, $otherStage, $collaborator);
        $logger->record($otherOperator, 'task_started', 'Atividade de outro operador.', $product, $stage, $collaborator);

        Sanctum::actingAs($operator);

        $response = $this->getJson('/api/v1/production/activity-logs?stage_id='.$stage->id);

        $response->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.event_key', 'task_started')
            ->assertJsonPath('data.0.operator.id', $operator->id)
            ->assertJsonPath('data.0.operator.name', $operator->name)
            ->assertJsonPath('data.0.collaborator.name', 'Lucas Produção')
            ->assertJsonPath('data.0.stage.name', 'Marcenaria')
            ->assertJsonPath('data.0.order.record_id', $order->id)
            ->assertJsonPath('data.0.order.id', 'AUDIT-100')
            ->assertJsonPath('data.0.order.sequence', '100')
            ->assertJsonPath('data.0.order.name', 'Pedido #100')
            ->assertJsonPath('data.0.order.client_name', 'Cliente Auditoria')
            ->assertJsonPath('data.0.item.id', $product->id)
            ->assertJsonPath('data.0.item.name', 'Poltrona Auditada')
            ->assertJsonPath('data.1.event_key', 'login');

        $this->assertStringNotContainsString('Atividade de outra etapa.', $response->getContent());
        $this->assertStringNotContainsString('Atividade de outro operador.', $response->getContent());
    }

    public function test_operator_cannot_read_activity_from_an_unassigned_stage(): void
    {
        $stage = Stage::create(['stage_key' => 'packing', 'stage_name' => 'Embalagem']);
        $operator = User::factory()->create(['role' => 'operator', 'status' => true]);
        Sanctum::actingAs($operator);

        $this->getJson('/api/v1/production/activity-logs?stage_id='.$stage->id)
            ->assertForbidden()
            ->assertJsonPath('message', 'A etapa informada não pertence ao operador autenticado.');
    }

    public function test_admin_cannot_open_the_private_operator_activity_endpoint(): void
    {
        $stage = Stage::create(['stage_key' => 'quality', 'stage_name' => 'Qualidade']);
        $admin = User::factory()->create(['role' => 'admin', 'status' => true]);
        $admin->stages()->attach($stage->id, ['active' => true]);
        Sanctum::actingAs($admin);

        $this->getJson('/api/v1/production/activity-logs?stage_id='.$stage->id)
            ->assertForbidden();
    }

    public function test_collaborator_authentication_and_admin_message_are_audited_in_the_current_stage(): void
    {
        $stage = Stage::create(['stage_key' => 'foam', 'stage_name' => 'Espumaria']);
        $operator = User::factory()->create(['role' => 'operator', 'status' => true]);
        $operator->stages()->attach($stage->id, ['active' => true]);
        $admin = User::factory()->create(['role' => 'admin', 'status' => true]);
        $collaborator = Collaborator::create([
            'name' => 'Maria Operadora',
            'function' => 'Operadora',
            'pattern_hash' => Hash::make('1234'),
            'active' => true,
        ]);
        Sanctum::actingAs($operator);

        $this->postJson('/api/v1/collaborator-sessions', [
            'pattern' => '1234',
            'stage_id' => $stage->id,
        ])->assertOk();

        $this->postJson('/api/v1/notifications', [
            'recipient_id' => $admin->id,
            'message' => 'Preciso de apoio neste pedido.',
            'stage_id' => $stage->id,
        ])->assertCreated();

        $this->assertDatabaseHas('logs', [
            'event_key' => 'collaborator_authenticated',
            'user_id' => $operator->id,
            'collaborator_id' => $collaborator->id,
            'collaborator_name' => 'Maria Operadora',
            'stage_id' => $stage->id,
            'stage_name' => 'Espumaria',
        ]);
        $this->assertDatabaseHas('logs', [
            'event_key' => 'admin_message_sent',
            'user_id' => $operator->id,
            'stage_id' => $stage->id,
        ]);
    }
}
