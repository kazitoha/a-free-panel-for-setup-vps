<?php

namespace App\Console\Commands;

use App\Services\Monitoring\Heartbeat;
use Illuminate\Console\Command;

class SendPanelHeartbeat extends Command
{
    protected $signature = 'panel:heartbeat {--force : Send the daily summary now}';

    protected $description = 'Record the scheduler heartbeat, report monitoring gaps and send the daily alive summary';

    public function handle(Heartbeat $heartbeat): int
    {
        $result = $heartbeat->run((bool) $this->option('force'));

        if ($result['stale_alerted']) {
            $this->warn('Monitoring gap detected and reported.');
        }

        if ($result['heartbeat_sent']) {
            $this->line('Daily heartbeat sent.');
        } else {
            $this->line('Heartbeat recorded.');
        }

        return self::SUCCESS;
    }
}
