<?php

namespace App\Console\Commands;

use App\Services\Alerting\AlertService;
use App\Services\Monitoring\ServerHistory;
use App\Services\Monitoring\ServerStats;
use Illuminate\Console\Command;

class CheckServer extends Command
{
    protected $signature = 'server:check';

    protected $description = 'Check disk usage and systemd services, then raise or resolve alerts';

    public function handle(ServerStats $stats, AlertService $alerts, ServerHistory $history): int
    {
        $snapshot = $stats->snapshot();

        $history->record($snapshot);
        $alerts->serverChecked($snapshot);

        $this->line(sprintf(
            'disk %.1f%% · services: %s',
            data_get($snapshot, 'disk.percent', 0),
            collect($snapshot['services'] ?? [])
                ->map(fn (string $state, string $name): string => "{$name}={$state}")
                ->implode(' ')
        ));

        return self::SUCCESS;
    }
}
