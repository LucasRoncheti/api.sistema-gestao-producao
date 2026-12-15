<?php

namespace App\Services\Notifications;

use App\Models\NotificationTemplate;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

class ScheduledNotificationDispatcher
{
    public function __construct(private readonly InternalNotificationService $notifications) {}

    public function dispatchDue(?CarbonInterface $dateTime = null): int
    {
        $now = $dateTime
            ? CarbonImmutable::instance($dateTime)
            : CarbonImmutable::now();
        $today = $now->toDateString();
        $currentTime = $now->format('H:i:s');
        $weekday = $now->dayOfWeekIso;

        $templateIds = NotificationTemplate::query()
            ->where('active', true)
            ->whereDate('starts_on', '<=', $today)
            ->where(function ($query) use ($today) {
                $query->whereNull('ends_on')->orWhereDate('ends_on', '>=', $today);
            })
            ->whereTime('send_time', '<=', $currentTime)
            ->where(function ($query) use ($today) {
                $query->whereNull('last_dispatched_on')->orWhereDate('last_dispatched_on', '<', $today);
            })
            ->pluck('id');

        $sent = 0;
        foreach ($templateIds as $templateId) {
            $sent += DB::transaction(function () use ($templateId, $today, $weekday): int {
                $template = NotificationTemplate::query()
                    ->with(['creator:id,name,login', 'recipients:id,name,login,status,role'])
                    ->lockForUpdate()
                    ->find($templateId);

                if (! $template || ! $template->active || $template->last_dispatched_on?->toDateString() === $today) {
                    return 0;
                }

                if (! in_array($weekday, array_map('intval', $template->weekdays ?? []), true)) {
                    return 0;
                }

                $recipients = $template->audience === 'all'
                    ? $this->notifications->resolveRecipients('all', null, false)
                    : $template->recipients->filter(
                        fn ($user): bool => $user->role === 'operator' && (bool) $user->status,
                    )->values();

                $created = $recipients->isEmpty()
                    ? collect()
                    : $this->notifications->deliver(
                        $template->creator,
                        $recipients,
                        $template->message,
                        $template->response_type,
                        $template,
                    );

                $template->update(['last_dispatched_on' => $today]);

                return $created->count();
            });
        }

        return $sent;
    }
}
