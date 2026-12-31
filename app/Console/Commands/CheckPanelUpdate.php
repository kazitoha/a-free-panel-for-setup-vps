<?php

namespace App\Console\Commands;

use App\Services\Operations\PanelUpdater;
use Illuminate\Console\Command;

class CheckPanelUpdate extends Command
{
    protected $signature = 'panel:update-check';

    protected $description = 'Check GitHub for a newer panel commit and cache the result';

    public function handle(PanelUpdater $updater): int
    {
        $result = $updater->checkForUpdate();

        if (($result['ok'] ?? false) !== true) {
            $this->warn((string) ($result['error'] ?? 'Could not check for panel updates.'));

            return self::FAILURE;
        }

        $remote = (array) ($result['remote'] ?? []);
        $this->line(sprintf(
            'Panel update check: latest %s on %s; %s',
            (string) ($remote['short'] ?? 'unknown'),
            $updater->branch(),
            ($result['available'] ?? false) ? 'update available' : 'up to date',
        ));

        return self::SUCCESS;
    }
}
