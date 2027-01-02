<?php

namespace App\Filament\Widgets;

use App\Services\Monitoring\ServerHistory;
use App\Services\Monitoring\ServerStats as ServerStatsService;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class ServerStats extends StatsOverviewWidget
{
    public static function canView(): bool
    {
        return auth()->user()?->isAdmin() || auth()->user()?->isOperator();
    }

    protected static ?int $sort = 1;

    protected ?string $heading = 'Server';

    protected ?string $description = 'Cached server snapshot · refreshed every 30 seconds';

    protected ?string $pollingInterval = '30s';

    protected int|array|null $columns = 4;

    protected function getStats(): array
    {
        $stats = app(ServerStatsService::class)->snapshot();
        $history = app(ServerHistory::class);
        $load = $stats['load'];
        $cores = $stats['cpu_cores'];
        $memory = $stats['memory'];
        $disk = $stats['disk'];
        $down = array_keys(array_filter(
            $stats['services'],
            fn (string $state): bool => $state !== 'active'
        ));

        $cpuColor = $load[0] > $cores ? 'danger' : ($load[0] > $cores * 0.7 ? 'warning' : 'success');
        $memoryColor = $memory['percent'] > 90 ? 'danger' : ($memory['percent'] > 75 ? 'warning' : 'success');
        $diskColor = $disk['percent'] > 90 ? 'danger' : ($disk['percent'] > 75 ? 'warning' : 'success');

        $cpuStat = Stat::make('CPU load', number_format((float) $load[0], 2))
            ->description(sprintf('5m %.2f · 15m %.2f · %d cores', $load[1], $load[2], $cores))
            ->descriptionIcon('heroicon-m-cpu-chip')
            ->color($cpuColor)
            ->chartColor($cpuColor);

        if (($series = $history->series('load_1')) !== []) {
            $cpuStat->chart($series);
        }

        $memoryStat = Stat::make('Memory', $memory['percent'].'%')
            ->description(sprintf(
                '%s / %s',
                $this->gigabytes($memory['used'], 1024 * 1024),
                $this->gigabytes($memory['total'], 1024 * 1024)
            ))
            ->descriptionIcon('heroicon-m-server-stack')
            ->color($memoryColor)
            ->chartColor($memoryColor);

        if (($series = $history->series('memory_percent')) !== []) {
            $memoryStat->chart($series);
        }

        $diskStat = Stat::make('Disk', $disk['percent'].'%')
            ->description(sprintf(
                '%s / %s',
                $this->gigabytes($disk['used'], 1024 ** 3),
                $this->gigabytes($disk['total'], 1024 ** 3)
            ))
            ->descriptionIcon('heroicon-m-circle-stack')
            ->color($diskColor)
            ->chartColor($diskColor);

        if (($series = $history->series('disk_percent')) !== []) {
            $diskStat->chart($series);
        }

        return [
            $cpuStat,
            $memoryStat,
            $diskStat,

            Stat::make('Services', $down === [] ? 'All up' : count($down).' down')
                ->description($down === []
                    ? 'Uptime '.$stats['uptime'].' · PHP '.$stats['php_version']
                    : implode(', ', $down).' · Uptime '.$stats['uptime'])
                ->descriptionIcon('heroicon-m-shield-check')
                ->color($down === [] ? 'success' : 'danger'),
        ];
    }

    private function gigabytes(int|float $value, int|float $divisor): string
    {
        return number_format($value / $divisor, 1).' GB';
    }
}
