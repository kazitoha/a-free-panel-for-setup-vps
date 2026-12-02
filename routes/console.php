<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('sites:check')->everyMinute()->withoutOverlapping();
Schedule::command('server:check')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('updates:check')->everyFifteenMinutes()->withoutOverlapping();
Schedule::command('updates:run')->everyMinute()->withoutOverlapping();
