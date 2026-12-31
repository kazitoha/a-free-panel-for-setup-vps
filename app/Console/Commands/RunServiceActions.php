<?php

namespace App\Console\Commands;

use App\Services\Operations\ServiceActionRunner;
use Illuminate\Console\Command;

class RunServiceActions extends Command
{
    protected $signature = 'services:run';

    protected $description = 'Run queued service reload/restart requests through the restricted panel-service helper';

    public function handle(ServiceActionRunner $runner): int
    {
        $result = $runner->runPending();

        if ($result['processed'] === 0) {
            return self::SUCCESS;
        }

        $this->line(sprintf('service actions: %d processed, %d failed', $result['processed'], $result['failed']));

        return $result['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
