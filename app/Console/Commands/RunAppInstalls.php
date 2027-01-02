<?php

namespace App\Console\Commands;

use App\Services\Domains\AppInstaller;
use Illuminate\Console\Command;

class RunAppInstalls extends Command
{
    protected $signature = 'apps:install';

    protected $description = 'Run queued one-click app installs';

    public function handle(AppInstaller $installer): int
    {
        $count = $installer->runPending();

        if ($count > 0) {
            $this->line("app installs processed: {$count}");
        }

        return self::SUCCESS;
    }
}
