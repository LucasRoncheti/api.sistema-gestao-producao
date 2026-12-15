<?php

namespace App\Services\Notifications;

use App\Models\NotificationTemplate;
use App\Models\OperatorAdminNotification;
use App\Models\User;
use App\Services\Audit\OperatorActivityLogger;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class InternalNotificationService
{
    public function __construct(private readonly OperatorActivityLogger $activityLogger) {}

    public function sendFromAdmin(
        User $admin,
        string $audience,
        ?int $recipientId,
        string $message,
        string $responseType,
    ): Collection {
        return DB::transaction(function () use ($admin, $audience, $recipientId, $message, $responseType): Collection {
            $notifications = $this->deliver(
                $admin,
                $this->resolveRecipients($audience, $recipientId),
                trim($message),
                $responseType,
            );

            $this->activityLogger->record(
                $admin,
                'operator_notification_sent',
                sprintf(
                    'Enviou comunicado para %d operador(es): %s',
                    $notifications->count(),
                    trim($message),
                ),
                type: 'update',
            );

            return $notifications;
        });
    }

    public function deliver(
        User $sender,
        Collection $recipients,
        string $message,
        string $responseType,
        ?NotificationTemplate $template = null,
    ): Collection {
        return $recipients->map(fn (User $recipient): OperatorAdminNotification => OperatorAdminNotification::query()->create([
            'sender_id' => $sender->id,
            'recipient_id' => $recipient->id,
            'direction' => 'admin_to_operator',
            'message' => $message,
            'response_type' => $responseType,
            'notification_template_id' => $template?->id,
        ]));
    }

    public function resolveRecipients(string $audience, ?int $recipientId, bool $failWhenEmpty = true): Collection
    {
        $query = User::query()
            ->where('role', 'operator')
            ->where('status', true)
            ->orderBy('name');

        if ($audience === 'operator') {
            $query->whereKey($recipientId);
        }

        $recipients = $query->get(['id', 'name', 'login']);
        if ($failWhenEmpty && $recipients->isEmpty()) {
            throw ValidationException::withMessages([
                'recipient_id' => 'Nenhum operador ativo foi encontrado para o envio.',
            ]);
        }

        return $recipients;
    }
}
