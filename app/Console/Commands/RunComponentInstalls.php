<?php

namespace App\Console\Commands;

use App\Services\Operations\ServerSetup;
use Illuminate\Console\Command;

class RunComponentInstalls extends Command
{
    protected $signature = 'setup:run';

    protected $description = 'Run component installs requested from the panel setup page (CLI only)';

    public function handle(ServerSetup $setup): int
    {
        $result = $setup->runPending();

        if ($result['processed'] === 0) {
            return self::SUCCESS;
        }

        $this->line(sprintf('component installs: %d processed, %d failed', $result['processed'], $result['failed']));

        return $result['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
