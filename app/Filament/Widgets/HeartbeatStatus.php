<?php

namespace App\Filament\Widgets;

use App\Services\Monitoring\Heartbeat;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class HeartbeatStatus extends StatsOverviewWidget
{
    public static function canView(): bool
    {
        return auth()->user()?->isAdmin() || auth()->user()?->isOperator();
    }

    protected static ?int $sort = 4;

    protected ?string $heading = 'Scheduler';

    protected ?string $description = 'Panel scheduler tick and daily heartbeat status';

    protected int|string|array $columnSpan = 'full';

    protected ?string $pollingInterval = '60s';

    protected int|array|null $columns = 2;

    protected function getStats(): array
    {
        $heartbeat = app(Heartbeat::class)->snapshot();

        $lastSeen = $heartbeat['last_seen_at'];
        $stale = $heartbeat['stale'];

        return [
            Stat::make('Scheduler', $stale ? 'Stalled' : ($lastSeen ? 'Running' : 'Waiting'))
                ->description($lastSeen
                    ? 'Last tick '.$lastSeen->diffForHumans()
                    : 'No heartbeat recorded yet — the scheduler writes one every 5 minutes.')
                ->descriptionIcon($stale ? 'heroicon-m-exclamation-triangle' : 'heroicon-m-heart')
                ->color($stale ? 'danger' : ($lastSeen ? 'success' : 'gray')),

            Stat::make('Daily heartbeat', $heartbeat['enabled']
                ? ($heartbeat['last_sent_at']?->diffForHumans() ?? 'not sent yet')
                : 'Off')
                ->description($heartbeat['enabled']
                    ? 'Next "panel is alive" message around '.($heartbeat['next_due_at']?->format('D H:i') ?? '—')
                    : 'Enable it in Alert settings to get one message a day.')
                ->descriptionIcon('heroicon-m-paper-airplane')
                ->color($heartbeat['enabled'] ? 'info' : 'gray'),
        ];
    }
}
