<?php

namespace App\Console\Commands;

use App\Models\SiteCheck;
use App\Services\Monitoring\ServerHistory;
use Illuminate\Console\Command;

class PruneSiteChecks extends Command
{
    protected $signature = 'checks:prune {--days= : Retention window in days}';

    protected $description = 'Delete site uptime samples older than the retention window';

    public function handle(): int
    {
        $days = (int) ($this->option('days') ?: config('panel.check_retention_days', 30));

        if ($days < 1) {
            $this->error('The retention window must be at least one day.');

            return self::FAILURE;
        }

        $cutoff = now()->subDays($days);
        $deleted = 0;

        do {
            $batch = SiteCheck::query()
                ->where('checked_at', '<', $cutoff)
                ->limit(5000)
                ->delete();

            $deleted += $batch;
        } while ($batch > 0);

        $this->line("Deleted {$deleted} uptime sample(s) older than {$days} days.");

        $statsDays = max(1, (int) config('panel.stats_retention_days', 7));
        $prunedStats = app(ServerHistory::class)->prune($statsDays);
        $this->line("Deleted {$prunedStats} server stats sample(s) older than {$statsDays} days.");

        return self::SUCCESS;
    }
}
