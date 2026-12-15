<?php

use App\Services\Notifications\ScheduledNotificationDispatcher;
use Illuminate\Support\Facades\Schedule;

Schedule::command('backup:run')->daily();


Schedule::call(fn () => app(ScheduledNotificationDispatcher::class)->dispatchDue())
    ->name('dispatch-recurring-operator-notifications')
    ->everyMinute()
    ->withoutOverlapping();
