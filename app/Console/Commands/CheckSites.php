<?php

namespace App\Console\Commands;

use App\Models\Site;
use App\Models\SiteCheck;
use App\Services\Alerting\AlertService;
use App\Services\Monitoring\SiteChecker;
use Illuminate\Console\Command;

class CheckSites extends Command
{
    protected $signature = 'sites:check {--only= : Check only one site id}';

    protected $description = 'Check all active sites: HTTP status, response time and SSL expiry';

    public function handle(SiteChecker $checker, AlertService $alerts): int
    {
        $query = Site::query()->where('is_active', true)->orderBy('sort_order');

        if ($id = $this->option('only')) {
            $query->whereKey($id);
        }

        $sites = $query->get();

        foreach ($sites as $site) {
            $wasUp = $site->last_checked_at !== null ? $site->isUp() : null;
            $result = $checker->checkSite($site);

            $site->update([
                'last_status_code' => $result['code'] ?: null,
                'last_check_ok' => $result['ok'],
                'last_response_ms' => $result['ms'],
                'last_checked_at' => now(),
                'ssl_expires_at' => $result['ssl'],
                'last_error' => $result['error'],
            ]);

            SiteCheck::query()->create([
                'site_id' => $site->getKey(),
                'status_code' => $result['code'] ?: null,
                'response_ms' => $result['ms'],
                'is_up' => $result['ok'],
                'error' => $result['error'],
                'checked_at' => now(),
            ]);

            $alerts->siteChecked($site, $wasUp, $result);

            $this->line(sprintf(
                '%-28s %s  %5dms  SSL:%s',
                $site->name,
                $result['ok'] ? ($result['code'] ?: 'OK') : 'FAIL',
                $result['ms'],
                $result['ssl']?->format('Y-m-d') ?? '-'
            ));
        }

        return self::SUCCESS;
    }
}
