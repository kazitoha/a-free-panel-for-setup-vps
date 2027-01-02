<?php

use App\Services\Support\Scheduling\RegistersDbScheduledTasks;
use Illuminate\Support\Facades\Schedule;

/*
|--------------------------------------------------------------------------
| Panel scheduler
|--------------------------------------------------------------------------
|
| Every job below runs through the CLI scheduler (www-data crontab runs
| `php artisan schedule:run` each minute). Web requests never shell out.
| Entries are grouped by feature domain so new jobs are easy to place.
|
*/

// ── Monitoring: sites, server, disk, ports ─────────────────────────────────

Schedule::command('sites:check')->everyMinute()->withoutOverlapping();
Schedule::command('server:check')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('disk:scan')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('ports:check')->everyMinute()->withoutOverlapping(10);
Schedule::command('security:audit')->everyTenMinutes()->withoutOverlapping(10);
Schedule::command('files:permissions')->everyMinute()->withoutOverlapping(5);

// ── Alerting & reliability ─────────────────────────────────────────────────

Schedule::command('panel:heartbeat')->everyFiveMinutes()->withoutOverlapping(5);
Schedule::command('alerts:retry')->everyMinute()->withoutOverlapping(5);

// ── Package & panel updates ────────────────────────────────────────────────

Schedule::command('updates:check')->everyFifteenMinutes()->withoutOverlapping();
Schedule::command('updates:run')->everyMinute()->withoutOverlapping();
Schedule::command('panel:update-check')->everyThirtyMinutes()->withoutOverlapping();
Schedule::command('panel:update-run')->everyMinute()->withoutOverlapping(30);

// ── Backups: local, Google Drive, restore, verify, prune ───────────────────

Schedule::command('backups:run')->everyMinute()->withoutOverlapping(1800);
Schedule::command('backups:run-local')->everyMinute()->withoutOverlapping(1800);
Schedule::command('backups:run-local --scheduled')->hourlyAt(15)->withoutOverlapping(1800);
Schedule::command('backups:restore')->everyMinute()->withoutOverlapping(1800);
Schedule::command('backups:verify')
    ->weeklyOn(0, '04:00')
    ->timezone(config('app.timezone'))
    ->withoutOverlapping(180);
Schedule::command('backups:run --scheduled')
    ->dailyAt('02:00')
    ->timezone(config('app.timezone'))
    ->withoutOverlapping(1800);
Schedule::command('backups:offsite --retry')
    ->everyFifteenMinutes()
    ->timezone(config('app.timezone'))
    ->withoutOverlapping(300);
Schedule::command('backups:watchdog')
    ->hourlyAt(5)
    ->timezone(config('app.timezone'))
    ->withoutOverlapping(5);
Schedule::command('backups:drill')
    ->weeklyOn(0, '04:30')
    ->timezone(config('app.timezone'))
    ->withoutOverlapping(120);
Schedule::command('backups:prune')
    ->dailyAt('03:00')
    ->timezone(config('app.timezone'))
    ->withoutOverlapping(60);

// ── Domains & Caddy ────────────────────────────────────────────────────────

Schedule::command('domains:scheduler')->everyMinute()->withoutOverlapping(5);
Schedule::command('domains:worker')->everyMinute()->withoutOverlapping(10);
Schedule::command('domains:deploy')->everyMinute()->withoutOverlapping(20);
Schedule::command('domains:backups')->everyMinute()->withoutOverlapping(15);
Schedule::command('domains:metrics')->everyTenMinutes()->withoutOverlapping(5);
Schedule::command('apps:install')->everyMinute()->withoutOverlapping(30);
Schedule::command('caddy:apply')->everyMinute()->withoutOverlapping();

// ── Services, firewall & server connect ────────────────────────────────────

Schedule::command('services:run')->everyMinute()->withoutOverlapping(5);
Schedule::command('connect:apply')->everyMinute()->withoutOverlapping(30);

// ── Mail ───────────────────────────────────────────────────────────────────

Schedule::command('mail:queue')->everyMinute()->withoutOverlapping(2);

// ── Housekeeping: prunes + host schedule snapshot ──────────────────────────

Schedule::command('activity:prune')
    ->dailyAt('03:15')
    ->timezone(config('app.timezone'))
    ->withoutOverlapping(30);

Schedule::command('checks:prune')
    ->dailyAt('03:30')
    ->timezone(config('app.timezone'))
    ->withoutOverlapping(30);

Schedule::command('system:schedules')
    ->everyTenMinutes()
    ->withoutOverlapping(5);

// ── Setup wizard (component installs) ──────────────────────────────────────

Schedule::command('setup:run')->everyMinute()->withoutOverlapping(1800);

// ── User-defined DB cron tasks ─────────────────────────────────────────────

RegistersDbScheduledTasks::register();
