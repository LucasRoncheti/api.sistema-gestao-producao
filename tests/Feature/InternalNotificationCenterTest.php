<?php

namespace Tests\Feature;

use App\Models\Collaborator;
use App\Models\OperatorAdminNotification;
use App\Models\Stage;
use App\Models\User;
use App\Services\Notifications\ScheduledNotificationDispatcher;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class InternalNotificationCenterTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_view_operator_messages_grouped_by_any_admin(): void
    {
        $admin = $this->user('admin', 'admin1@linea.test');
        $otherAdmin = $this->user('admin', 'admin2@linea.test');
        $operator = $this->user('operator', 'operator@linea.test');

        OperatorAdminNotification::query()->create([
            'sender_id' => $operator->id,
            'recipient_id' => $otherAdmin->id,
            'direction' => 'operator_to_admin',
            'message' => 'Mensagem para o segundo administrador',
            'response_type' => 'ok',
        ]);

        Sanctum::actingAs($admin);

        $this->getJson('/api/v1/notifications?admin_id='.$otherAdmin->id)
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.message', 'Mensagem para o segundo administrador')
            ->assertJsonPath('data.0.recipient.id', $otherAdmin->id)
            ->assertJsonPath('data.0.sender.id', $operator->id);
    }

    public function test_admin_sends_question_and_operator_signs_the_answer(): void
    {
        $admin = $this->user('admin', 'admin@linea.test');
        $operator = $this->user('operator', 'operator1@linea.test');
        $otherOperator = $this->user('operator', 'operator2@linea.test');
        $stage = Stage::query()->create(['stage_key' => 'assembly', 'stage_name' => 'Montagem']);
        $operator->stages()->attach($stage->id, ['active' => true]);
        $collaborator = Collaborator::query()->create([
            'name' => 'Operador Assinante',
            'function' => 'Operador',
            'pattern_hash' => Hash::make('1478'),
            'active' => true,
        ]);

        Sanctum::actingAs($admin);
        $this->postJson('/api/v1/notifications/operator-messages', [
            'audience' => 'all',
            'message' => 'Você participou da reunião diária?',
            'response_type' => 'yes_no',
        ])->assertCreated()->assertJsonPath('sent_count', 2);

        $notification = OperatorAdminNotification::query()
            ->where('recipient_id', $operator->id)
            ->firstOrFail();

        Sanctum::actingAs($operator);
        $this->getJson('/api/v1/notifications/operator-inbox')
            ->assertOk()
            ->assertJsonPath('data.0.response_type', 'yes_no')
            ->assertJsonPath('data.0.sender.id', $admin->id);

        $this->postJson("/api/v1/notifications/{$notification->id}/respond", [
            'response' => 'yes',
            'stage_id' => $stage->id,
        ])->assertStatus(423);

        $token = $this->postJson('/api/v1/collaborator-sessions', [
            'pattern' => '1478',
            'stage_id' => $stage->id,
        ])->assertOk()->json('token');

        $this->withHeader('X-Collaborator-Session', $token)
            ->postJson("/api/v1/notifications/{$notification->id}/respond", [
                'response' => 'yes',
                'stage_id' => $stage->id,
            ])->assertOk()
            ->assertJsonPath('response_value', 'yes')
            ->assertJsonPath('responded_by_collaborator_name', 'Operador Assinante');

        $this->assertDatabaseHas('operator_admin_notifications', [
            'id' => $notification->id,
            'response_value' => 'yes',
            'responded_by_collaborator_id' => $collaborator->id,
            'stage_id' => $stage->id,
        ]);
        $this->assertDatabaseHas('logs', [
            'event_key' => 'admin_notification_responded',
            'user_id' => $operator->id,
            'collaborator_id' => $collaborator->id,
            'stage_id' => $stage->id,
        ]);

        Sanctum::actingAs($admin);
        $this->getJson('/api/v1/notifications/operator-messages')
            ->assertOk()
            ->assertJsonFragment([
                'response_value' => 'yes',
                'responded_by_collaborator_name' => 'Operador Assinante',
            ])
            ->assertJsonFragment([
                'id' => $otherOperator->id,
                'login' => 'operator2@linea.test',
            ]);
    }

    public function test_weekday_template_dispatches_once_per_due_day(): void
    {
        $admin = $this->user('admin', 'scheduler@linea.test');
        $this->user('operator', 'scheduled-operator@linea.test');
        Sanctum::actingAs($admin);

        $templateId = $this->postJson('/api/v1/notifications/templates', [
            'name' => 'Reunião diária',
            'message' => 'Você participou da reunião diária?',
            'audience' => 'all',
            'response_type' => 'yes_no',
            'weekdays' => [1, 2, 3, 4, 5],
            'send_time' => '08:00',
            'starts_on' => '2026-09-21',
        ])->assertCreated()->json('id');

        $dispatcher = app(ScheduledNotificationDispatcher::class);
        $this->assertSame(0, $dispatcher->dispatchDue(CarbonImmutable::parse('2026-09-21 07:59:00')));
        $this->assertSame(1, $dispatcher->dispatchDue(CarbonImmutable::parse('2026-09-21 08:00:00')));
        $this->assertSame(0, $dispatcher->dispatchDue(CarbonImmutable::parse('2026-09-21 08:30:00')));
        $this->assertSame(1, $dispatcher->dispatchDue(CarbonImmutable::parse('2026-09-22 08:00:00')));

        $this->assertDatabaseCount('operator_admin_notifications', 2);
        $this->assertDatabaseHas('operator_admin_notifications', [
            'notification_template_id' => $templateId,
            'direction' => 'admin_to_operator',
            'response_type' => 'yes_no',
        ]);
    }

    public function test_admin_filters_operator_deliveries_by_date_and_defaults_to_today(): void
    {
        CarbonImmutable::setTestNow('2026-09-22 10:00:00');

        try {
            $admin = $this->user('admin', 'filter-admin@linea.test');
            $operator = $this->user('operator', 'filter-operator@linea.test');

            $today = OperatorAdminNotification::query()->create([
                'sender_id' => $admin->id,
                'recipient_id' => $operator->id,
                'direction' => 'admin_to_operator',
                'message' => 'Comunicado de hoje',
                'response_type' => 'ok',
            ]);
            $yesterday = OperatorAdminNotification::query()->create([
                'sender_id' => $admin->id,
                'recipient_id' => $operator->id,
                'direction' => 'admin_to_operator',
                'message' => 'Comunicado anterior',
                'response_type' => 'ok',
            ]);
            $yesterday->forceFill(['created_at' => '2026-09-21 14:00:00'])->save();

            Sanctum::actingAs($admin);

            $this->getJson('/api/v1/notifications/operator-messages')
                ->assertOk()
                ->assertJsonCount(1, 'data')
                ->assertJsonPath('data.0.id', $today->id);

            $this->getJson('/api/v1/notifications/operator-messages?delivery_date=2026-09-21')
                ->assertOk()
                ->assertJsonCount(1, 'data')
                ->assertJsonPath('data.0.id', $yesterday->id);

            $this->getJson('/api/v1/notifications/operator-messages?delivery_date=21-09-2026')
                ->assertUnprocessable();
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    private function user(string $role, string $login): User
    {
        return User::query()->create([
            'name' => ucfirst($role).' '.strstr($login, '@', true),
            'login' => $login,
            'password' => Hash::make('password'),
            'barcode' => random_int(100000000, 999999999),
            'role' => $role,
            'status' => true,
        ]);
    }
}
