<?php

namespace App\Console\Commands;

use App\Services\Operations\PackageUpdates;
use Illuminate\Console\Command;

class RunPackageUpdates extends Command
{
    protected $signature = 'updates:run';

    protected $description = 'Run upgrades requested from the panel through the restricted agent (CLI only)';

    public function handle(PackageUpdates $updates): int
    {
        $count = $updates->runRequested();

        if ($count > 0) {
            // apt already refreshed its index inside the agent, so re-reading
            // the list is enough. Without this the cached list and the sidebar
            // badge keep showing packages the upgrade just installed.
            $updates->refreshCachedList();
        }

        $this->line($count === 0 ? 'No requested updates.' : "Processed {$count} requested update(s).");

        return self::SUCCESS;
    }
}
