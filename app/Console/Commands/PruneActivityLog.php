<?php

namespace App\Console\Commands;

use App\Models\ActivityLog;
use Illuminate\Console\Command;

class PruneActivityLog extends Command
{
    protected $signature = 'activity:prune {--days= : Retention window in days}';

    protected $description = 'Delete activity log entries older than the retention window';

    public function handle(): int
    {
        $days = (int) ($this->option('days') ?: config('panel.activity_retention_days', 90));

        if ($days < 1) {
            $this->error('The retention window must be at least one day.');

            return self::FAILURE;
        }

        $deleted = ActivityLog::query()
            ->where('created_at', '<', now()->subDays($days))
            ->delete();

        $this->line("Deleted {$deleted} activity log entr".($deleted === 1 ? 'y' : 'ies')." older than {$days} days.");

        return self::SUCCESS;
    }
}
