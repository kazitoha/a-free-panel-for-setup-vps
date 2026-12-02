<?php

use Illuminate\Support\Facades\Schedule;

Schedule::command('sites:check')->everyMinute()->withoutOverlapping();
