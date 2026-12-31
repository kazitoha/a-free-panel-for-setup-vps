<?php

namespace App\Console\Commands;

use App\Models\Domain;
use App\Services\Domains\DomainRuntime;
use Illuminate\Console\Command;

class RunDomainSchedulers extends Command
{
    protected $signature = 'domains:scheduler';

    protected $description = 'Run the Laravel scheduler for every domain that has it enabled';

    public function handle(DomainRuntime $runtime): int
    {
        $domains = Domain::query()
            ->where('type', Domain::TYPE_LARAVEL)
            ->where('is_active', true)
            ->where('scheduler_enabled', true)
            ->orderBy('id')
            ->get();

        foreach ($domains as $domain) {
            $result = $runtime->runScheduler($domain);

            $this->line(sprintf('%-28s %s', $domain->domain, $result['status']));
        }

        return self::SUCCESS;
    }
}
