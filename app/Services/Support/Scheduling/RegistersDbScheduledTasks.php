<?php

namespace App\Services\Support\Scheduling;

use App\Models\ScheduledTask;
use App\Services\Operations\ScheduledTaskRunner;
use Cron\CronExpression;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Registers the user-defined cron tasks stored in the scheduled_tasks table
 * on the panel scheduler. Called from routes/console.php; guarded so the
 * scheduler still boots on a fresh database that has no tables yet.
 */
class RegistersDbScheduledTasks
{
    public static function register(): void
    {
        try {
            if (! Schema::hasTable('scheduled_tasks')) {
                return;
            }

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
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
