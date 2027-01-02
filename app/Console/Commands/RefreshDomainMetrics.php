<?php

namespace App\Console\Commands;

use App\Services\Domains\DomainMetrics;
use Illuminate\Console\Command;

class RefreshDomainMetrics extends Command
{
    protected $signature = 'domains:metrics';

    protected $description = 'Refresh disk usage, traffic counters and quota alerts for domains';

    public function handle(DomainMetrics $metrics): int
    {
        $count = $metrics->refresh();

        if ($count > 0) {
            $this->line("domain metrics refreshed: {$count}");
        }

        return self::SUCCESS;
    }
}
