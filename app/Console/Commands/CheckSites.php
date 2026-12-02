<?php

namespace App\Console\Commands;

use App\Models\Site;
use App\Services\SiteChecker;
use Illuminate\Console\Command;

class CheckSites extends Command
{
    protected $signature = 'sites:check {--only= : Check only one site id}';

    protected $description = 'Check all active sites: HTTP status, response time and SSL expiry';

    public function handle(SiteChecker $checker): int
    {
        $query = Site::query()->where('is_active', true)->orderBy('sort_order');

        if ($id = $this->option('only')) {
            $query->whereKey($id);
        }

        $sites = $query->get();

        foreach ($sites as $site) {
            $result = $checker->check($site->url);

            $site->update([
                'last_status_code' => $result['code'] ?: null,
                'last_response_ms' => $result['ms'],
                'last_checked_at' => now(),
                'ssl_expires_at' => $result['ssl'],
                'last_error' => $result['error'],
            ]);

            $this->line(sprintf(
                '%-28s %s  %5dms  SSL:%s',
                $site->name,
                $result['code'] ?: 'FAIL',
                $result['ms'],
                $result['ssl']?->format('Y-m-d') ?? '-'
            ));
        }

        return self::SUCCESS;
    }
}
