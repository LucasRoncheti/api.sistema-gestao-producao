<?php

use Illuminate\Support\Facades\Schedule;

//faz backup
Schedule::command('backup:run')->dailyAt('02:00');
