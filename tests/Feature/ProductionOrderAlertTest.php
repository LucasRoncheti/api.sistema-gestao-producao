<?php

namespace Tests\Feature;

use App\Models\Collaborator;
use App\Models\Logs;
use App\Models\Orders;
use App\Models\ProductionOrderAlert;
use App\Models\Products;
use App\Models\Stage;
use App\Models\User;
use App\Models\UserStage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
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
        $admin = $this->user('admin', 'admin@linea.test');
        $collaborator = Collaborator::query()->create([
            'name' => 'Gerente da produção',
            'function' => 'Gerente',
            'pattern_hash' => Hash::make('1478'),
            'active' => true,
        ]);
        $stage = $this->enableNewOrderVisibility($operator, $collaborator);
        $this->enableNewOrderVisibility($secondOperator);

        $order = Orders::query()->create([
            'order_id' => 'NEW-1',
            'client_id' => 1,
            'order_sequence' => '3001',
            'client_name' => 'Cliente teste',
            'order_date' => now(),
            'order_status' => 'in_progress',
        ]);
        $product = Products::query()->create([
            'order_id' => $order->order_id,
            'product_description' => 'Cadeira assinada',
            'product_status' => 'pending',
            'external_item_id' => 93001,
            'external_product_id' => 93002,
        ]);

        Sanctum::actingAs($panel);
        $alertId = $this->getJson('/api/v1/production/order-alerts')
            ->assertOk()
            ->assertJsonPath('count', 1)
            ->assertJsonPath('alerts.0.order_number', '#3001')
            ->json('alerts.0.id');

        Sanctum::actingAs($operator);
        $this->postJson('/api/v1/production/order-alerts/acknowledge', [
            'alert_ids' => [$alertId],
            'stage_id' => $stage->id,
        ])->assertStatus(423);

        $sessionToken = $this->postJson('/api/v1/collaborator-sessions', [
            'pattern' => '1478',
            'stage_id' => $stage->id,
        ])->assertOk()->json('token');

        $this->withHeader('X-Collaborator-Session', $sessionToken)
            ->postJson('/api/v1/production/order-alerts/acknowledge', [
                'alert_ids' => [$alertId],
                'stage_id' => $stage->id,
            ])
            ->assertOk()
            ->assertJsonPath('acknowledged_count', 1);

        $this->assertDatabaseHas('logs', [
            'event_key' => 'new_order_acknowledged',
            'type' => 'update',
            'user_id' => $operator->id,
            'collaborator_id' => $collaborator->id,
            'collaborator_name' => 'Gerente da produção',
            'stage_id' => $stage->id,
            'order_number' => 'NEW-1',
            'order_sequence' => '3001',
            'client_name' => 'Cliente teste',
            'product_name' => "ID {$product->id} — Cadeira assinada",
        ]);

        $this->getJson('/api/v1/production/activity-logs?stage_id='.$stage->id)
            ->assertOk()
            ->assertJsonPath('data.0.event_key', 'new_order_acknowledged')
            ->assertJsonPath('data.0.collaborator.name', 'Gerente da produção')
            ->assertJsonPath('data.0.order.id', 'NEW-1')
            ->assertJsonPath('data.0.order.client_name', 'Cliente teste')
            ->assertJsonPath('data.0.item.name', "ID {$product->id} — Cadeira assinada");

        Sanctum::actingAs($admin);
        $this->getJson('/api/v1/logs?search=Cliente%20teste')
            ->assertOk()
            ->assertJsonPath('data.0.event_key', 'new_order_acknowledged')
            ->assertJsonPath('data.0.user_login', $operator->login)
            ->assertJsonPath('data.0.collaborator_name', 'Gerente da produção')
            ->assertJsonPath('data.0.stage_name', $stage->stage_name)
            ->assertJsonPath('data.0.order_sequence', '3001')
            ->assertJsonPath('data.0.client_name', 'Cliente teste')
            ->assertJsonPath('data.0.product_name', "ID {$product->id} — Cadeira assinada");

        $this->getJson('/api/v1/logs?search='.urlencode($operator->login))
            ->assertOk()
            ->assertJsonFragment(['event_key' => 'new_order_acknowledged']);

        $this->getJson('/api/v1/logs?search=Cadeira%20assinada&type=production')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.product_name', "ID {$product->id} — Cadeira assinada");

        $this->getJson('/api/v1/logs?search=Pedido%20%233001')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.order_sequence', '3001');

        $this->getJson('/api/v1/logs?search='.urlencode('Ciência de novo pedido'))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.event_key', 'new_order_acknowledged');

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

    public function test_operator_without_an_active_stage_does_not_receive_or_acknowledge_new_order_alerts(): void
    {
        $operator = $this->user('operator');

        Orders::query()->create([
            'order_id' => 'NEW-2',
            'client_id' => 2,
            'order_sequence' => '3002',
            'client_name' => 'Cliente sem aviso',
            'order_date' => now(),
            'order_status' => 'in_progress',
        ]);

        Sanctum::actingAs($operator);

        $this->getJson('/api/v1/production/order-alerts')
            ->assertOk()
            ->assertJsonPath('count', 0);

        $this->postJson('/api/v1/production/order-alerts/acknowledge', ['alert_ids' => [1]])
            ->assertForbidden()
            ->assertJsonPath('message', 'Este operador não acompanha avisos de novos pedidos.');
    }

    public function test_admin_can_enable_visibility_only_for_an_active_stage_responsibility(): void
    {
        $admin = $this->user('admin');
        $operator = $this->user('operator', 'responsavel@linea.test');
        $stage = Stage::query()->create([
            'stage_key' => 'teste-visibilidade',
            'stage_name' => 'Teste visibilidade',
            'active' => true,
        ]);

        UserStage::query()->create([
            'user_id' => $operator->id,
            'stage_id' => $stage->id,
            'active' => true,
        ]);

        Sanctum::actingAs($admin);
        $collaborator = $this->collaborator('Responsável', '1478');

        $this->patchJson("/api/v1/users/{$operator->id}/stages/{$stage->id}/new-order-visibility", [
            'enabled' => true,
            'collaborator_id' => $collaborator->id,
        ])->assertOk()
            ->assertJsonPath('data.can_view_new_orders', true);

        $this->assertDatabaseHas('user_stages', [
            'user_id' => $operator->id,
            'stage_id' => $stage->id,
            'active' => true,
            'can_view_new_orders' => true,
            'new_order_collaborator_id' => $collaborator->id,
        ]);

        Sanctum::actingAs($operator);
        $this->patchJson("/api/v1/users/{$operator->id}/stages/{$stage->id}/new-order-visibility", [
            'enabled' => false,
        ])->assertForbidden();

        $this->assertDatabaseHas('user_stages', [
            'user_id' => $operator->id,
            'stage_id' => $stage->id,
            'can_view_new_orders' => true,
        ]);
    }

    public function test_other_collaborator_cannot_sign_on_the_responsible_tablet(): void
    {
        $operator = $this->user('operator');
        $responsible = $this->collaborator('Responsável', '1478');
        $this->collaborator('Substituto', '2589');
        $stage = $this->enableNewOrderVisibility($operator, $responsible);
        $this->order('SIGNER-1');
        Sanctum::actingAs($operator);
        $id = $this->getJson('/api/v1/production/order-alerts')->assertOk()
            ->assertJsonPath('alerts.0.can_acknowledge', true)
            ->assertJsonPath('alerts.0.responsible_collaborator_name', 'Responsável')->json('alerts.0.id');
        $token = $this->postJson('/api/v1/collaborator-sessions', ['pattern' => '2589', 'stage_id' => $stage->id])
            ->assertOk()->json('token');

        $this->withHeader('X-Collaborator-Session', $token)->postJson('/api/v1/production/order-alerts/acknowledge', [
            'alert_ids' => [$id], 'stage_id' => $stage->id,
        ])->assertForbidden();

        $this->assertDatabaseHas('production_order_alerts', ['id' => $id, 'acknowledged_at' => null]);
        $this->assertDatabaseCount('production_alert_receipts', 0);
        $this->assertDatabaseMissing('logs', ['event_key' => 'new_order_acknowledged']);
    }

    public function test_another_tablet_can_snooze_for_one_hour_without_recording_awareness(): void
    {
        $this->freezeTime();
        $responsibleAccount = $this->user('operator');
        $responsible = $this->collaborator('Responsável', '1478');
        $this->enableNewOrderVisibility($responsibleAccount, $responsible);
        $other = $this->user('operator', 'other@linea.test');
        $otherStage = $this->enableNewOrderVisibility($other);
        UserStage::query()->where('user_id', $other->id)->update(['can_view_new_orders' => false]);
        $panel = $this->user('painel', 'tv@linea.test');
        $this->order('SNOOZE-1');
        Sanctum::actingAs($other);
        $id = $this->getJson('/api/v1/production/order-alerts')->assertOk()
            ->assertJsonPath('count', 1)->assertJsonPath('alerts.0.can_acknowledge', false)
            ->assertJsonPath('alerts.0.can_snooze', true)->json('alerts.0.id');

        $this->postJson('/api/v1/production/order-alerts/snooze', ['alert_ids' => [$id]])
            ->assertOk()->assertJsonPath('snoozed_count', 1)
            ->assertJsonPath('tv_snoozed_until', now()->addHour()->toISOString());
        $this->assertDatabaseHas('production_order_alerts', [
            'id' => $id, 'acknowledged_at' => null, 'acknowledged_by' => null, 'tv_snoozed_by' => $other->id,
        ]);
        $this->assertDatabaseCount('production_alert_receipts', 0);
        $this->assertDatabaseMissing('logs', ['event_key' => 'new_order_acknowledged']);
        $this->assertDatabaseHas('logs', [
            'event_key' => 'new_order_tv_snoozed', 'user_id' => $other->id,
            'collaborator_id' => null, 'stage_id' => $otherStage->id,
        ]);

        Sanctum::actingAs($panel);
        $this->getJson('/api/v1/production/order-alerts')->assertOk()->assertJsonPath('count', 0);
        Sanctum::actingAs($responsibleAccount);
        $this->getJson('/api/v1/production/order-alerts')->assertOk()->assertJsonPath('count', 1)
            ->assertJsonPath('alerts.0.can_acknowledge', true)->assertJsonPath('alerts.0.can_snooze', false);

        $this->travel(59)->minutes();
        Sanctum::actingAs($panel);
        $this->getJson('/api/v1/production/order-alerts')->assertOk()->assertJsonPath('count', 0);
        $this->travel(1)->minutes();
        $this->getJson('/api/v1/production/order-alerts')->assertOk()->assertJsonPath('count', 1);
        Sanctum::actingAs($other);
        $this->getJson('/api/v1/production/order-alerts')->assertOk()->assertJsonPath('alerts.0.can_snooze', true);
        $this->postJson('/api/v1/production/order-alerts/snooze', ['alert_ids' => [$id]])->assertOk()->assertJsonPath('snoozed_count', 1);
    }

    public function test_responsible_can_sign_during_snooze_and_the_tv_does_not_return(): void
    {
        $this->freezeTime();
        $operator = $this->user('operator');
        $collaborator = $this->collaborator('Responsável', '1478');
        $stage = $this->enableNewOrderVisibility($operator, $collaborator);
        $panel = $this->user('painel', 'tv@linea.test');
        $this->order('SNOOZE-2');
        Sanctum::actingAs($operator);
        $id = $this->getJson('/api/v1/production/order-alerts')->assertOk()->json('alerts.0.id');
        $this->postJson('/api/v1/production/order-alerts/snooze', ['alert_ids' => [$id]])->assertOk();
        $token = $this->postJson('/api/v1/collaborator-sessions', ['pattern' => '1478', 'stage_id' => $stage->id])
            ->assertOk()->json('token');
        $this->withHeader('X-Collaborator-Session', $token)->postJson('/api/v1/production/order-alerts/acknowledge', [
            'alert_ids' => [$id], 'stage_id' => $stage->id,
        ])->assertOk()->assertJsonPath('acknowledged_count', 1);
        $this->getJson('/api/v1/production/order-alerts')->assertOk()->assertJsonPath('count', 0);
        $this->travel(61)->minutes();
        Sanctum::actingAs($panel);
        $this->getJson('/api/v1/production/order-alerts')->assertOk()->assertJsonPath('count', 0);
    }

    public function test_missing_or_inactive_signer_blocks_awareness_but_not_snooze(): void
    {
        $operator = $this->user('operator');
        $collaborator = $this->collaborator('Responsável', '1478');
        $stage = $this->enableNewOrderVisibility($operator, $collaborator);
        $this->order('SIGNER-2');
        Sanctum::actingAs($operator);
        $id = $this->getJson('/api/v1/production/order-alerts')->assertOk()->json('alerts.0.id');
        $token = $this->postJson('/api/v1/collaborator-sessions', ['pattern' => '1478', 'stage_id' => $stage->id])
            ->assertOk()->json('token');
        UserStage::query()->where('user_id', $operator->id)->update(['new_order_collaborator_id' => null]);
        $this->withHeader('X-Collaborator-Session', $token)->postJson('/api/v1/production/order-alerts/acknowledge', [
            'alert_ids' => [$id], 'stage_id' => $stage->id,
        ])->assertForbidden();
        $this->getJson('/api/v1/production/order-alerts')->assertOk()->assertJsonPath('alerts.0.can_acknowledge', false);

        UserStage::query()->where('user_id', $operator->id)->update(['new_order_collaborator_id' => $collaborator->id]);
        $collaborator->update(['active' => false]);
        $this->getJson('/api/v1/production/order-alerts')->assertOk()->assertJsonPath('alerts.0.can_acknowledge', false);
        $this->postJson('/api/v1/production/order-alerts/acknowledge', ['alert_ids' => [$id], 'stage_id' => $stage->id])
            ->assertStatus(423);
        $this->postJson('/api/v1/production/order-alerts/snooze', ['alert_ids' => [$id]])->assertOk()->assertJsonPath('snoozed_count', 1);
        $this->assertDatabaseCount('production_alert_receipts', 0);
    }

    public function test_configuration_requires_an_active_signer_and_preserves_existing_link_on_invalid_input(): void
    {
        $operator = $this->user('operator');
        $stage = $this->enableNewOrderVisibility($operator);
        $previousId = UserStage::query()->where('user_id', $operator->id)->value('new_order_collaborator_id');
        $inactive = $this->collaborator('Inativo', '1478');
        $inactive->update(['active' => false]);
        Sanctum::actingAs($this->user('admin', 'admin@linea.test'));
        $url = "/api/v1/users/{$operator->id}/stages/{$stage->id}/new-order-visibility";
        $this->patchJson($url, ['enabled' => true])->assertUnprocessable()->assertJsonValidationErrors('collaborator_id');
        $this->patchJson($url, ['enabled' => true, 'collaborator_id' => null])->assertUnprocessable();
        $this->patchJson($url, ['enabled' => true, 'collaborator_id' => $inactive->id])->assertUnprocessable();
        $this->assertDatabaseHas('user_stages', ['user_id' => $operator->id, 'new_order_collaborator_id' => $previousId]);
        $this->getJson('/api/v1/stages')->assertOk()->assertJsonPath('data.0.users.0.pivot.new_order_collaborator_id', $previousId);
    }

    public function test_snooze_cannot_be_extended_before_expiry_and_does_not_hide_a_new_order(): void
    {
        $this->freezeTime();
        $operator = $this->user('operator');
        $this->enableNewOrderVisibility($operator);
        $panel = $this->user('painel', 'tv@linea.test');
        $this->order('SNOOZE-3');
        Sanctum::actingAs($operator);
        $id = $this->getJson('/api/v1/production/order-alerts')->assertOk()->json('alerts.0.id');
        $deadline = now()->addHour()->format('Y-m-d H:i:s');
        $this->postJson('/api/v1/production/order-alerts/snooze', ['alert_ids' => [$id]])->assertOk()->assertJsonPath('snoozed_count', 1);
        $this->travel(10)->minutes();
        $this->postJson('/api/v1/production/order-alerts/snooze', ['alert_ids' => [$id]])->assertOk()->assertJsonPath('snoozed_count', 0);
        $this->assertDatabaseHas('production_order_alerts', ['id' => $id, 'tv_snoozed_until' => $deadline]);
        $this->order('SNOOZE-NEW');
        Sanctum::actingAs($panel);
        $this->getJson('/api/v1/production/order-alerts')->assertOk()->assertJsonPath('count', 1)
            ->assertJsonPath('alerts.0.order_id', 'SNOOZE-NEW');
        $this->assertDatabaseCount('production_alert_receipts', 0);
    }

    public function test_admin_cannot_bypass_signer_and_panel_or_unassigned_operator_cannot_snooze(): void
    {
        $admin = $this->user('admin');
        $panel = $this->user('painel', 'tv@linea.test');
        $operator = $this->user('operator', 'unassigned@linea.test');
        $this->order('SNOOZE-4');
        Sanctum::actingAs($admin);
        $id = $this->getJson('/api/v1/production/order-alerts')->assertOk()->json('alerts.0.id');
        $this->postJson('/api/v1/production/order-alerts/acknowledge', ['alert_ids' => [$id]])->assertForbidden();
        Sanctum::actingAs($panel);
        $this->postJson('/api/v1/production/order-alerts/snooze', ['alert_ids' => [$id]])->assertForbidden();
        Sanctum::actingAs($operator);
        $this->postJson('/api/v1/production/order-alerts/snooze', ['alert_ids' => [$id]])->assertForbidden();
        $this->assertDatabaseCount('production_alert_receipts', 0);
    }

    public function test_signature_cannot_use_another_stage_or_a_disabled_responsibility(): void
    {
        $operator = $this->user('operator');
        $collaborator = $this->collaborator('Responsável', '1478');
        $stage = $this->enableNewOrderVisibility($operator, $collaborator);
        $otherStage = Stage::query()->create(['stage_key' => 'other', 'stage_name' => 'Outra etapa', 'active' => true]);
        UserStage::query()->create(['user_id' => $operator->id, 'stage_id' => $otherStage->id, 'active' => true]);
        $this->order('SIGNER-3');
        Sanctum::actingAs($operator);
        $id = $this->getJson('/api/v1/production/order-alerts')->assertOk()->json('alerts.0.id');
        $token = $this->postJson('/api/v1/collaborator-sessions', ['pattern' => '1478', 'stage_id' => $stage->id])->assertOk()->json('token');
        $this->withHeader('X-Collaborator-Session', $token)->postJson('/api/v1/production/order-alerts/acknowledge', [
            'alert_ids' => [$id], 'stage_id' => $otherStage->id,
        ])->assertForbidden();
        UserStage::query()->where('user_id', $operator->id)->where('stage_id', $stage->id)->update(['can_view_new_orders' => false]);
        $this->postJson('/api/v1/production/order-alerts/acknowledge', ['alert_ids' => [$id], 'stage_id' => $stage->id])->assertForbidden();
        $this->assertDatabaseCount('production_alert_receipts', 0);
    }

    public function test_snooze_ignores_confirmed_or_cancelled_orders_and_rejects_invalid_ids(): void
    {
        $operator = $this->user('operator');
        $this->enableNewOrderVisibility($operator);
        $order = $this->order('SNOOZE-5');
        Sanctum::actingAs($operator);
        $id = $this->getJson('/api/v1/production/order-alerts')->assertOk()->json('alerts.0.id');
        $order->update(['order_status' => 'cancelled']);
        $this->postJson('/api/v1/production/order-alerts/snooze', ['alert_ids' => [$id]])->assertOk()->assertJsonPath('snoozed_count', 0);
        $order->update(['order_status' => 'in_progress']);
        ProductionOrderAlert::query()->whereKey($id)->update(['acknowledged_at' => now()]);
        $this->postJson('/api/v1/production/order-alerts/snooze', ['alert_ids' => [$id]])->assertOk()->assertJsonPath('snoozed_count', 0);
        $this->postJson('/api/v1/production/order-alerts/snooze', ['alert_ids' => []])->assertUnprocessable();
        $this->postJson('/api/v1/production/order-alerts/snooze', ['alert_ids' => [999999]])->assertUnprocessable();
        $this->postJson('/api/v1/production/order-alerts/snooze', ['alert_ids' => [$id, $id]])->assertUnprocessable();
        $this->assertDatabaseMissing('logs', ['event_key' => 'new_order_tv_snoozed']);
    }

    public function test_signer_and_snooze_migration_is_reversible_without_removing_existing_links(): void
    {
        $operator = $this->user('operator');
        $stage = $this->enableNewOrderVisibility($operator);
        $migration = require database_path('migrations/2026_10_01_130000_add_new_order_signer_and_tv_snooze.php');
        $migration->down();
        $this->assertFalse(Schema::hasColumn('user_stages', 'new_order_collaborator_id'));
        $this->assertFalse(Schema::hasColumn('production_order_alerts', 'tv_snoozed_until'));
        $this->assertFalse(Schema::hasColumn('production_order_alerts', 'tv_snoozed_by'));
        $this->assertDatabaseHas('user_stages', ['user_id' => $operator->id, 'stage_id' => $stage->id, 'can_view_new_orders' => true]);
        $migration->up();
        $this->assertTrue(Schema::hasColumn('production_order_alerts', 'tv_snoozed_until'));
        $this->assertDatabaseHas('user_stages', ['user_id' => $operator->id, 'new_order_collaborator_id' => null]);
    }

    public function test_snooze_with_many_products_keeps_the_audit_snapshot_within_the_column_limit(): void
    {
        $operator = $this->user('operator');
        $this->enableNewOrderVisibility($operator);
        $panel = $this->user('painel', 'tv@linea.test');
        $order = $this->order('SNOOZE-LONG');
        for ($index = 0; $index < 4; $index++) {
            Products::query()->create([
                'order_id' => $order->order_id,
                'product_description' => str_repeat('á', 80),
                'product_status' => 'pending',
                'external_item_id' => 94000 + $index,
                'external_product_id' => 95000 + $index,
            ]);
        }

        $summary = $order->products->map(fn (Products $item) => "ID {$item->id} — {$item->product_description}")->implode('; ');
        Sanctum::actingAs($operator);
        $id = $this->getJson('/api/v1/production/order-alerts')->assertOk()->json('alerts.0.id');
        $this->postJson('/api/v1/production/order-alerts/snooze', ['alert_ids' => [$id]])
            ->assertOk()->assertJsonPath('snoozed_count', 1);

        $snapshot = Logs::query()->where('event_key', 'new_order_tv_snoozed')->value('product_name');
        $this->assertLessThanOrEqual(255, mb_strlen($snapshot));
        $this->assertSame(mb_substr($summary, 0, 252).'...', $snapshot);
        $this->assertDatabaseHas('production_order_alerts', ['id' => $id, 'acknowledged_at' => null, 'tv_snoozed_by' => $operator->id]);
        $this->assertDatabaseCount('production_alert_receipts', 0);
        Sanctum::actingAs($panel);
        $this->getJson('/api/v1/production/order-alerts')->assertOk()->assertJsonPath('count', 0);
    }

    private function collaborator(string $name, string $pattern): Collaborator
    {
        return Collaborator::query()->create([
            'name' => $name, 'function' => 'Operador', 'pattern_hash' => Hash::make($pattern), 'active' => true,
        ]);
    }

    private function order(string $id): Orders
    {
        return Orders::query()->create([
            'order_id' => $id, 'client_id' => 1, 'order_sequence' => $id, 'client_name' => 'Cliente teste',
            'order_date' => now(), 'order_status' => 'in_progress',
        ]);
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

    private function enableNewOrderVisibility(User $operator, ?Collaborator $collaborator = null): Stage
    {
        $collaborator ??= $this->collaborator('Responsável '.$operator->id, '2589');
        $stage = Stage::query()->create([
            'stage_key' => 'stage-'.$operator->id,
            'stage_name' => 'Estágio '.$operator->id,
            'active' => true,
        ]);

        UserStage::query()->create([
            'user_id' => $operator->id,
            'stage_id' => $stage->id,
            'active' => true,
            'can_view_new_orders' => true,
            'new_order_collaborator_id' => $collaborator->id,
        ]);

        return $stage;
    }
}
