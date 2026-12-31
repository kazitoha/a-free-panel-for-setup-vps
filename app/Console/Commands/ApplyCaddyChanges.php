<?php

namespace App\Console\Commands;

use App\Services\Hosting\CaddyAgent;
use App\Services\Hosting\CaddyConfig;
use Illuminate\Console\Command;

class ApplyCaddyChanges extends Command
{
    protected $signature = 'caddy:apply';

    protected $description = 'Apply pending Caddy configuration changes through the restricted panel-caddy helper';

    public function handle(CaddyConfig $config, CaddyAgent $agent): int
    {
        if (! $agent->available()) {
            $this->warn('panel-caddy helper is not installed — nothing applied');

            return self::SUCCESS;
        }

        $result = $config->applyPending($agent);

        if ($result['applied'] === 0 && $result['failed'] === 0) {
            return self::SUCCESS;
        }

        $this->line(sprintf('caddy changes: %d applied, %d failed', $result['applied'], $result['failed']));

        return $result['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
