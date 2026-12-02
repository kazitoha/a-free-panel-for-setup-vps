<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('sites:check')->everyMinute()->withoutOverlapping();
Schedule::command('server:check')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('disk:scan')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('updates:check')->everyFifteenMinutes()->withoutOverlapping();
Schedule::command('updates:run')->everyMinute()->withoutOverlapping();
Schedule::command('backups:run')->everyMinute()->withoutOverlapping(1800);
Schedule::command('backups:run --scheduled')
    ->dailyAt('02:00')
    ->timezone(config('app.timezone'))
    ->withoutOverlapping(1800);
