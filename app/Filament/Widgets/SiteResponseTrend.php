<?php

namespace App\Filament\Widgets;

use App\Models\Site;
use App\Models\SiteCheck;
use App\Services\Monitoring\UptimeHistory;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class SiteResponseTrend extends StatsOverviewWidget
{
    public static function canView(): bool
    {
        return auth()->user()?->isAdmin() || auth()->user()?->isOperator();
    }

    protected static ?int $sort = 2;

    protected ?string $heading = 'Site checks';

    protected ?string $description = 'Last 24 hours across active sites · refreshed every 60 seconds';

    protected ?string $pollingInterval = '60s';

    protected int|array|null $columns = 2;

    protected function getStats(): array
    {
        $history = app(UptimeHistory::class);
        $series = $history->responseSeries(24, 24);

        $checks = SiteCheck::query()->where('checked_at', '>=', now()->subDay());
        $total = (clone $checks)->count();
        $failures = (clone $checks)->where('is_up', false)->count();
        $avg = $total > 0 ? (int) round((float) (clone $checks)->avg('response_ms')) : null;
        $down = Site::query()->where('is_active', true)->get()->reject(fn (Site $site): bool => $site->isUp())->count();

        $responseColor = $failures > 0 ? 'warning' : 'success';

        $responseStat = Stat::make('Response time', $avg === null ? '—' : $avg.' ms')
            ->description($total > 0
                ? sprintf('Avg over 24h · %d checks · %d failed', $total, $failures)
                : 'No checks in the last 24 hours')
            ->descriptionIcon('heroicon-m-bolt')
            ->color($responseColor)
            ->chartColor($responseColor);

        if ($series !== []) {
            $responseStat->chart($series);
        }

        return [
            $responseStat,

            Stat::make('Site availability', $total > 0
                ? number_format(($total - $failures) / $total * 100, 2).'%'
                : '—')
                ->description($down > 0 ? "{$down} active site(s) currently down" : 'All active sites responding')
                ->descriptionIcon('heroicon-m-signal')
                ->color($down > 0 ? 'danger' : 'success'),
        ];
    }
}
