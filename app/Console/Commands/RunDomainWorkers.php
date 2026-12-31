<?php

namespace App\Console\Commands;

use App\Models\Domain;
use App\Services\Domains\DomainRuntime;
use Illuminate\Console\Command;

class RunDomainWorkers extends Command
{
    protected $signature = 'domains:worker';

    protected $description = 'Drain the Laravel queue for every domain that has a queue worker enabled';

    public function handle(DomainRuntime $runtime): int
    {
        $domains = Domain::query()
            ->where('type', Domain::TYPE_LARAVEL)
            ->where('is_active', true)
            ->where('queue_worker_enabled', true)
            ->orderBy('id')
            ->get();

        foreach ($domains as $domain) {
            $result = $runtime->runWorker($domain);

            $this->line(sprintf('%-28s %s', $domain->domain, $result['status']));
        }

        return self::SUCCESS;
    }
}
