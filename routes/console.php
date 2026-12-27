<?php

use App\Models\ScheduledTask;
use App\Services\ScheduledTaskRunner;
use Cron\CronExpression;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Schema;

Schedule::command('sites:check')->everyMinute()->withoutOverlapping();
Schedule::command('server:check')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('disk:scan')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('ports:check')->everyMinute()->withoutOverlapping(10);
Schedule::command('updates:check')->everyFifteenMinutes()->withoutOverlapping();
Schedule::command('updates:run')->everyMinute()->withoutOverlapping();
Schedule::command('panel:update-check')->everyThirtyMinutes()->withoutOverlapping();
Schedule::command('panel:update-run')->everyMinute()->withoutOverlapping(30);
Schedule::command('setup:run')->everyMinute()->withoutOverlapping(1800);
Schedule::command('backups:run')->everyMinute()->withoutOverlapping(1800);
Schedule::command('backups:run-local')->everyMinute()->withoutOverlapping(1800);
Schedule::command('backups:restore')->everyMinute()->withoutOverlapping(1800);
Schedule::command('caddy:apply')->everyMinute()->withoutOverlapping();
Schedule::command('backups:run --scheduled')
    ->dailyAt('02:00')
    ->timezone(config('app.timezone'))
    ->withoutOverlapping(1800);

Schedule::command('backups:prune')
    ->dailyAt('03:00')
    ->timezone(config('app.timezone'))
    ->withoutOverlapping(60);

Schedule::command('activity:prune')
    ->dailyAt('03:15')
    ->timezone(config('app.timezone'))
    ->withoutOverlapping(30);

Schedule::command('checks:prune')
    ->dailyAt('03:30')
    ->timezone(config('app.timezone'))
    ->withoutOverlapping(30);

Schedule::command('panel:heartbeat')
    ->everyFiveMinutes()
    ->withoutOverlapping(5);

Schedule::command('alerts:retry')
    ->everyMinute()
    ->withoutOverlapping(5);

Schedule::command('backups:verify')
    ->weeklyOn(0, '04:00')
    ->timezone(config('app.timezone'))
    ->withoutOverlapping(180);

Schedule::command('domains:scheduler')
    ->everyMinute()
    ->withoutOverlapping(5);

Schedule::command('domains:worker')
    ->everyMinute()
    ->withoutOverlapping(10);

Schedule::command('domains:deploy')
    ->everyMinute()
    ->withoutOverlapping(20);

Schedule::command('services:run')
    ->everyMinute()
    ->withoutOverlapping(5);

Schedule::command('connect:apply')
    ->everyMinute()
    ->withoutOverlapping(30);

Schedule::command('system:schedules')
    ->everyTenMinutes()
    ->withoutOverlapping(5);

Schedule::command('mail:queue')
    ->everyMinute()
    ->withoutOverlapping(2);

try {
    if (Schema::hasTable('scheduled_tasks')) {
        Schedule::call(fn () => app(ScheduledTaskRunner::class)->runRequested())
            ->everyMinute()
            ->name('scheduled-tasks:requested')
            ->withoutOverlapping();

        ScheduledTask::query()
            ->where('is_active', true)
            ->get()
            ->each(function (ScheduledTask $task): void {
                if (! CronExpression::isValidExpression($task->cron_expression)) {
                    return;
                }

                Schedule::call(fn () => app(ScheduledTaskRunner::class)->run($task))
                    ->cron($task->cron_expression)
                    ->timezone($task->timezone)
                    ->name("scheduled-task:{$task->getKey()}")
                    ->withoutOverlapping(10);
            });
    }
} catch (Throwable $exception) {
    report($exception);
}
