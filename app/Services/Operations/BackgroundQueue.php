<?php

namespace App\Services\Operations;

use App\Models\BackupRestore;
use App\Models\CaddyConfigChange;
use App\Models\ComponentInstall;
use App\Models\DomainDeploy;
use App\Models\FirewallRuleChange;
use App\Models\GoogleDriveBackup;
use App\Models\PackageUpdate;
use App\Models\ServiceAction;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Read-only view of every panel background job: the rows the web UI queues
 * (package upgrades, PHP installs, backups, firewall and Caddy changes) that
 * the CLI scheduler picks up. Nothing here shells out, so it is safe to render
 * in a topbar widget on every page.
 */
class BackgroundQueue
{
    /**
     * Finished jobs stay in the dropdown this long after they end.
     */
    private const RECENT_MINUTES = 30;

    private const RECENT_LIMIT = 5;

    /**
     * Only the latest successes are used to estimate how long a job takes.
     */
    private const ESTIMATE_SAMPLES = 20;

    /**
     * @return array{
     *     running: list<array<string, mixed>>,
     *     queued: list<array<string, mixed>>,
     *     recent: list<array<string, mixed>>,
     *     counts: array{running: int, queued: int, failed: int},
     *     percent: int,
     *     empty: bool,
     *     recentMinutes: int
     * }
     */
    public function snapshot(): array
    {
        $jobs = $this->jobs();

        $running = $jobs->where('status', 'running')->sortBy('queuedAt')->values();
        $queued = $jobs->where('status', 'requested')->sortBy('queuedAt')->values();
        $recent = $jobs
            ->filter(fn (array $job): bool => in_array($job['status'], ['success', 'failed'], true))
            ->sortByDesc('finishedAt')
            ->take(self::RECENT_LIMIT)
            ->values();

        $running = $running->map(fn (array $job, int $index): array => [
            ...$job,
            'percent' => $this->runningPercent($job),
            'elapsed' => $this->humanDuration($this->secondsSince($job['startedAt'])),
            'index' => $index + 1,
        ])->all();

        $queued = $queued->map(fn (array $job, int $index): array => [
            ...$job,
            'position' => $index + 1,
            'waiting' => $this->humanDuration($this->secondsSince($job['queuedAt'])),
        ])->all();

        $recent = $recent->map(fn (array $job): array => [
            ...$job,
            'ago' => $this->humanDuration($this->secondsSince($job['finishedAt'])),
            'duration' => $this->humanDuration($this->duration($job)),
        ])->all();

        $failed = collect($recent)->where('status', 'failed')->count();

        return [
            'running' => $running,
            'queued' => $queued,
            'recent' => $recent,
            'counts' => [
                'running' => count($running),
                'queued' => count($queued),
                'failed' => $failed,
            ],
            'percent' => $this->overallPercent($running, $queued, $recent),
            'empty' => $running === [] && $queued === [] && $recent === [],
            'recentMinutes' => self::RECENT_MINUTES,
        ];
    }

    /**
     * Every job row from every queue table, normalised to one shape.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function jobs(): Collection
    {
        $sources = [
            ['model' => PackageUpdate::class, 'type' => 'package', 'label' => fn (Model $row): string => $this->packageLabel((string) $row->getAttribute('package')), 'url' => '/admin/updates'],
            ['model' => ComponentInstall::class, 'type' => 'setup', 'label' => fn (Model $row): string => $row instanceof ComponentInstall ? $row->label() : 'Component install', 'url' => '/admin/setup'],
            ['model' => GoogleDriveBackup::class, 'type' => 'backup', 'label' => fn (Model $row): string => 'Google Drive backup', 'url' => '/admin/backups'],
            ['model' => FirewallRuleChange::class, 'type' => 'firewall', 'label' => fn (Model $row): string => $this->firewallLabel($row), 'url' => '/admin/ports'],
            ['model' => CaddyConfigChange::class, 'type' => 'caddy', 'label' => fn (Model $row): string => 'Apply Caddy config', 'url' => '/admin/caddy'],
            ['model' => ServiceAction::class, 'type' => 'service', 'label' => fn (Model $row): string => (string) $row->label(), 'url' => '/admin/services'],
            ['model' => BackupRestore::class, 'type' => 'restore', 'label' => fn (Model $row): string => (string) $row->label(), 'url' => '/admin/backups'],
            ['model' => DomainDeploy::class, 'type' => 'deploy', 'label' => fn (Model $row): string => 'Deploy '.($row->domain?->domain ?? 'domain'), 'url' => '/admin/domains'],
        ];

        $jobs = collect();

        foreach ($sources as $source) {
            try {
                $rows = $source['model']::query()
                    ->whereIn('status', ['requested', 'running', 'success', 'failed'])
                    ->where(function ($query): void {
                        $query->whereIn('status', ['requested', 'running'])
                            ->orWhere('updated_at', '>=', now()->subMinutes(self::RECENT_MINUTES));
                    })
                    ->orderBy('id')
                    ->limit(100)
                    ->get();
            } catch (Throwable) {
                continue;
            }

            foreach ($rows as $row) {
                $jobs->push($this->normalize($row, $source));
            }
        }

        return $jobs;
    }

    /**
     * @param  array{model: class-string, type: string, label: callable, url: string}  $source
     * @return array<string, mixed>
     */
    private function normalize(Model $row, array $source): array
    {
        $status = (string) $row->getAttribute('status');
        $createdAt = $row->getAttribute('created_at');
        $updatedAt = $row->getAttribute('updated_at');
        $finishedAt = $row->getAttribute('completed_at') ?? $updatedAt;

        return [
            'key' => $source['type'].'-'.$row->getKey(),
            'type' => $source['type'],
            'label' => ($source['label'])($row),
            'status' => $status,
            'requestedBy' => (string) ($row->getAttribute('requested_by') ?? '-'),
            'queuedAt' => $createdAt,
            'startedAt' => $status === 'running' ? $updatedAt : null,
            'finishedAt' => in_array($status, ['success', 'failed'], true) ? $finishedAt : null,
            'message' => $this->trim((string) ($row->getAttribute('message') ?? $row->getAttribute('output') ?? '')),
            'url' => $source['url'],
            'estimate' => $this->estimateSeconds($source['type']),
        ];
    }

    private function packageLabel(string $package): string
    {
        return match (true) {
            $package === PackageUpdates::SYSTEM_PACKAGE => 'System upgrade (apt)',
            $package === 'phpmyadmin' => 'phpMyAdmin update',
            (bool) preg_match('/^php([0-9]+\.[0-9]+)$/', $package, $matches) => 'PHP '.$matches[1].' install',
            (bool) preg_match('/^php-uninstall-([0-9]+\.[0-9]+)$/', $package, $matches) => 'PHP '.$matches[1].' uninstall',
            default => 'Package upgrade · '.$package,
        };
    }

    private function firewallLabel(Model $row): string
    {
        $operation = ucfirst((string) $row->getAttribute('operation'));
        $port = $row->getAttribute('port');
        $protocol = $row->getAttribute('protocol');

        return trim(sprintf('Firewall %s %s%s', $operation, $port ?? '', $protocol ? '/'.$protocol : ''));
    }

    /**
     * Estimated percent for a running job, from how long that queue usually
     * takes. Capped at 95 so a slow run never looks finished.
     *
     * @param  array<string, mixed>  $job
     */
    private function runningPercent(array $job): ?int
    {
        $estimate = $job['estimate'];

        if (! is_int($estimate) || $estimate <= 0) {
            return null;
        }

        $elapsed = (int) $this->secondsSince($job['startedAt'] ?? $job['queuedAt']);

        return max(3, min(95, (int) round($elapsed / $estimate * 100)));
    }

    /**
     * How far the current wave is: finished jobs plus the estimated part of the
     * ones still running, over everything that is queued or running now.
     *
     * @param  list<array<string, mixed>>  $running
     * @param  list<array<string, mixed>>  $queued
     * @param  list<array<string, mixed>>  $recent
     */
    private function overallPercent(array $running, array $queued, array $recent): int
    {
        $total = count($running) + count($queued) + count($recent);

        if ($total === 0) {
            return 0;
        }

        $done = count($recent);

        foreach ($running as $job) {
            $done += ($job['percent'] ?? 0) / 100;
        }

        return (int) round(min(100, $done / $total * 100));
    }

    /**
     * Median duration of the last successes of that queue, in seconds.
     */
    private function estimateSeconds(string $type): ?int
    {
        $model = match ($type) {
            'package' => PackageUpdate::class,
            'backup' => GoogleDriveBackup::class,
            'firewall' => FirewallRuleChange::class,
            'caddy' => CaddyConfigChange::class,
            default => null,
        };

        if ($model === null) {
            return null;
        }

        try {
            return Cache::remember(
                'background.queue.estimate.'.$type,
                now()->addMinutes(5),
                fn (): ?int => $this->medianDuration($model),
            );
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param  class-string<Model>  $model
     */
    private function medianDuration(string $model): ?int
    {
        $durations = $model::query()
            ->where('status', 'success')
            ->latest('id')
            ->limit(self::ESTIMATE_SAMPLES)
            ->get()
            ->map(fn (Model $row): int => max(1, (int) $row->getAttribute('created_at')?->diffInSeconds($row->getAttribute('updated_at'))))
            ->sort()
            ->values();

        if ($durations->isEmpty()) {
            return null;
        }

        return (int) $durations->get(intdiv($durations->count(), 2));
    }

    /**
     * @param  array<string, mixed>  $job
     */
    private function duration(array $job): int
    {
        $start = $job['queuedAt'];
        $end = $job['finishedAt'];

        if (! $start instanceof CarbonInterface || ! $end instanceof CarbonInterface) {
            return 0;
        }

        return max(0, (int) $start->diffInSeconds($end));
    }

    private function secondsSince(?CarbonInterface $moment): int
    {
        if (! $moment instanceof CarbonInterface) {
            return 0;
        }

        return max(0, (int) $moment->diffInSeconds(now(), absolute: true));
    }

    private function humanDuration(int $seconds): string
    {
        return match (true) {
            $seconds < 60 => $seconds.'s',
            $seconds < 3600 => intdiv($seconds, 60).'m '.($seconds % 60).'s',
            default => intdiv($seconds, 3600).'h '.intdiv($seconds % 3600, 60).'m',
        };
    }

    private function trim(string $value): string
    {
        $value = trim(preg_replace('/\s+/', ' ', $value) ?? '');

        return mb_strlen($value) > 160 ? mb_substr($value, 0, 157).'…' : $value;
    }
}
