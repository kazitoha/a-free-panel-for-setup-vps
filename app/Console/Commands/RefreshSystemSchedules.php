<?php

namespace App\Console\Commands;

use App\Services\Operations\SystemSchedule;
use Illuminate\Console\Command;

class RefreshSystemSchedules extends Command
{
    protected $signature = 'system:schedules';

    protected $description = 'Refresh the cached list of system cron jobs and systemd timers';

    public function handle(SystemSchedule $schedules): int
    {
        $snapshot = $schedules->refresh();

        $this->line(sprintf(
            'system schedules: %d cron entries, %d timers%s',
            count($snapshot['cron']),
            count($snapshot['timers']),
            $snapshot['helper'] ? '' : ' (panel-service helper missing)',
        ));

        return self::SUCCESS;
    }
}
