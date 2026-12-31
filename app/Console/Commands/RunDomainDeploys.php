<?php

namespace App\Console\Commands;

use App\Services\Domains\DomainDeployer;
use Illuminate\Console\Command;

class RunDomainDeploys extends Command
{
    protected $signature = 'domains:deploy';

    protected $description = 'Run queued per-domain deploy commands';

    public function handle(DomainDeployer $deployer): int
    {
        $count = $deployer->runRequested();

        if ($count > 0) {
            $this->line("Processed {$count} queued deploy(s).");
        }

        return self::SUCCESS;
    }
}
