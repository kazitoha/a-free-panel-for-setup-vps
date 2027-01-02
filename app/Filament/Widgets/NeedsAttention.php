<?php

namespace App\Filament\Widgets;

use App\Filament\Pages\Health;
use App\Filament\Pages\ManageBackups;
use App\Filament\Pages\ManageUpdates;
use App\Filament\Resources\ScheduledTasks\ScheduledTaskResource;
use App\Filament\Resources\Sites\SiteResource;
use App\Models\GoogleDriveBackup;
use App\Models\ScheduledTask;
use App\Models\Site;
use App\Services\Monitoring\Heartbeat;
use App\Services\Monitoring\ServerStats;
use App\Services\Operations\PackageUpdates;
use Filament\Widgets\Widget;
use Illuminate\Support\Str;

class NeedsAttention extends Widget
{
    public static function canView(): bool
    {
        return auth()->user()?->isAdmin() || auth()->user()?->isOperator();
    }

    protected static ?int $sort = 0;

    protected static ?bool $isLazyLoaded = false;

    protected int|string|array $columnSpan = 'full';

    protected ?string $pollingInterval = '60s';

    protected string $view = 'filament.widgets.needs-attention';

    /**
     * Build the list from the database and cached snapshots only, so the
     * dashboard never shells out on a web request.
     *
     * @return list<array{level: string, icon: string, title: string, description: string, action: string, url: string}>
     */
    public function items(): array
    {
        $items = [];

        $sites = Site::query()->where('is_active', true)->orderBy('name')->get();
        $down = $sites->reject(fn (Site $site): bool => $site->isUp())->values();

        foreach ($down->take(3) as $site) {
            $items[] = [
                'level' => 'danger',
                'icon' => 'heroicon-m-signal-slash',
                'title' => $site->name.' is unreachable',
                'description' => $site->last_checked_at
                    ? 'Last check '.$site->last_checked_at->diffForHumans().($site->last_error ? ' · '.$site->last_error : '')
                    : 'No check has run yet.',
                'action' => 'View site',
                'url' => $this->siteUrl($site),
            ];
        }

        if ($down->count() > 3) {
            $items[] = [
                'level' => 'danger',
                'icon' => 'heroicon-m-signal-slash',
                'title' => ($down->count() - 3).' more sites are unreachable',
                'description' => 'Open the sites list to see every failing check.',
                'action' => 'All sites',
                'url' => SiteResource::getUrl(),
            ];
        }

        $failedTasks = ScheduledTask::query()->where('last_status', 'failed')->count();

        if ($failedTasks > 0) {
            $items[] = [
                'level' => 'danger',
                'icon' => 'heroicon-m-exclamation-triangle',
                'title' => $failedTasks.' scheduled '.($failedTasks === 1 ? 'task has' : 'tasks have').' failed',
                'description' => 'Open the scheduler to read the last output and re-run it.',
                'action' => 'Open scheduler',
                'url' => ScheduledTaskResource::getUrl(),
            ];
        }

        $heartbeat = app(Heartbeat::class)->snapshot();

        if ($heartbeat['stale']) {
            $items[] = [
                'level' => 'danger',
                'icon' => 'heroicon-m-heart',
                'title' => 'The scheduler heartbeat is stale',
                'description' => 'No scheduler tick for '.($heartbeat['gap_minutes'] ?? 0)
                    .' minutes, so site checks and alerts are paused. Check cron / systemctl on the server.',
                'action' => 'Server health',
                'url' => Health::getUrl(),
            ];
        }

        $failedVerification = GoogleDriveBackup::query()
            ->where('verify_status', 'failed')
            ->latest('id')
            ->first();

        if ($failedVerification !== null) {
            $items[] = [
                'level' => 'danger',
                'icon' => 'heroicon-m-archive-box-x-mark',
                'title' => 'Backup verification failed',
                'description' => 'The last check of '.($failedVerification->database_name ?? 'a database').' did not restore cleanly: '
                    .Str::limit((string) $failedVerification->verify_message, 120),
                'action' => 'Open backups',
                'url' => ManageBackups::getUrl(),
            ];
        }

        $pending = app(PackageUpdates::class)->pendingCount();

        if ($pending > 0) {
            $items[] = [
                'level' => 'warning',
                'icon' => 'heroicon-m-arrow-path',
                'title' => $pending.' package '.($pending === 1 ? 'update is' : 'updates are').' available',
                'description' => 'Tested through the restricted upgrade agent — the panel only queues the command.',
                'action' => 'Review updates',
                'url' => ManageUpdates::getUrl(),
            ];
        }

        $diskPercent = (float) (app(ServerStats::class)->snapshot()['disk']['percent'] ?? 0);

        if ($diskPercent >= 85) {
            $items[] = [
                'level' => $diskPercent >= 90 ? 'danger' : 'warning',
                'icon' => 'heroicon-m-circle-stack',
                'title' => 'Disk is '.$diskPercent.'% full',
                'description' => 'Check the largest directories and clear the Laravel log if it has grown.',
                'action' => 'Disk & logs',
                'url' => Health::getUrl().'?tab=disk',
            ];
        }

        $sslExpiring = $sites
            ->filter(fn (Site $site): bool => $site->sslDaysLeft() !== null && $site->sslDaysLeft() <= 14)
            ->sortBy(fn (Site $site): int => (int) $site->sslDaysLeft())
            ->values();

        foreach ($sslExpiring->take(2) as $site) {
            $days = (int) $site->sslDaysLeft();

            $items[] = [
                'level' => $days <= 3 ? 'danger' : 'warning',
                'icon' => 'heroicon-m-shield-exclamation',
                'title' => 'SSL for '.$site->name.($days < 0 ? ' has expired' : ' expires in '.$days.' '.($days === 1 ? 'day' : 'days')),
                'description' => 'Caddy renews certificates automatically unless the ACME challenge fails.',
                'action' => 'View site',
                'url' => $this->siteUrl($site),
            ];
        }

        return array_slice($items, 0, 6);
    }

    /**
     * Operators can only open the sites list; editing a site needs an admin.
     */
    private function siteUrl(Site $site): string
    {
        return (auth()->user()?->isAdmin() ?? false)
            ? SiteResource::getUrl('edit', ['record' => $site])
            : SiteResource::getUrl();
    }
}
