<?php

namespace App\Console\Commands;

use App\Services\Security\FirewallManager;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('ports:check')]
#[Description('Apply queued firewall rule changes and refresh the local port snapshot')]
class CheckFirewall extends Command
{
    public function handle(FirewallManager $firewall): int
    {
        $processed = $firewall->processRequested();
        $snapshot = $firewall->refreshSnapshot();

        if (! $snapshot['available']) {
            $this->warn($snapshot['error'] ?? 'Firewall helper is not available.');

            return self::SUCCESS;
        }

        $this->line(sprintf(
            'Firewall %s · %d rule change(s) processed · %d listening port(s)',
            $snapshot['active'] ? 'active' : 'inactive',
            $processed,
            count($snapshot['listeners']),
        ));

        return self::SUCCESS;
    }
}
