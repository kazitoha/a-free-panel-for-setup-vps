<?php

namespace App\Console\Commands;

use App\Services\Operations\PanelUpdater;
use Illuminate\Console\Command;

class RunPanelUpdate extends Command
{
    protected $signature = 'panel:update-run';

    protected $description = 'Run a queued panel self-update from GitHub (backup, pull, composer/npm, migrate, caches)';

    public function handle(PanelUpdater $updater): int
    {
        $count = $updater->runPending();

        if ($count === 0) {
            return self::SUCCESS;
        }

        $latest = $updater->latestRun();
        $this->line(sprintf(
            'Processed %d panel update request(s): %s%s',
            $count,
            $latest?->status ?? 'unknown',
            $latest?->message ? ' — '.$latest->message : '',
        ));

        return self::SUCCESS;
    }
}
