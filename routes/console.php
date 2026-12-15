<?php
use Illuminate\Support\Facades\Schedule;

Schedule::command('backup:run')->daily();


// Ex.: rodar todos os dias às 00:05
Schedule::command('app:expire-vouchers-command')->dailyAt('00:05');
