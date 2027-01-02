<?php

namespace App\Services\Domains;

use App\Models\Domain;
use App\Services\Alerting\AlertService;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Throwable;

class DomainMetrics
{
    public function __construct(private AlertService $alerts) {}

    public function refresh(?Domain $domain = null): int
    {
        $domains = $domain !== null
            ? collect([$domain])
            : Domain::query()->orderBy('id')->get();

        $updated = 0;

        foreach ($domains as $item) {
            try {
                $disk = $this->diskUsage($item);
                $traffic = $this->trafficUsage($item);

                $item->forceFill([
                    'disk_used_bytes' => $disk,
                    'traffic_used_bytes' => $traffic,
                    'metrics_updated_at' => now(),
                ])->saveQuietly();

                $this->checkQuotas($item, $disk, $traffic);
                $updated++;
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        return $updated;
    }

    public function diskUsage(Domain $domain): int
    {
        $source = $domain->resolvedAppRoot() ?: $domain->document_root;

        if ($source === null) {
            return 0;
        }

        $real = realpath($source);

        if ($real === false || ! is_dir($real) || ! $this->isAllowedPath($real)) {
            return 0;
        }

        $bytes = 0;

        try {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($real, RecursiveDirectoryIterator::SKIP_DOTS),
                RecursiveIteratorIterator::LEAVES_ONLY,
            );

            /** @var SplFileInfo $file */
            foreach ($iterator as $file) {
                if ($file->isFile() && ! $file->isLink()) {
                    $bytes += $file->getSize();
                }
            }
        } catch (Throwable) {
            return $bytes;
        }

        return $bytes;
    }

    public function trafficUsage(Domain $domain): int
    {
        $directory = rtrim((string) config('panel.caddy_log_dir', '/var/log/caddy'), '/');
        $host = strtolower((string) $domain->domain);
        $bytes = 0;

        foreach (glob($directory.'/'.$host.'.log*') ?: [] as $file) {
            if (! is_file($file) || ! is_readable($file)) {
                continue;
            }

            $handle = @fopen($file, 'r');

            if ($handle === false) {
                continue;
            }

            try {
                while (($line = fgets($handle)) !== false) {
                    $entry = json_decode($line, true);

                    if (! is_array($entry)) {
                        continue;
                    }

                    $requestHost = strtolower((string) data_get($entry, 'request.host', ''));

                    if ($requestHost !== $host && $requestHost !== 'www.'.$host) {
                        continue;
                    }

                    $bytes += max(0, (int) ($entry['size'] ?? 0));
                }
            } finally {
                fclose($handle);
            }
        }

        return $bytes;
    }

    public function isOverQuota(Domain $domain): bool
    {
        if ($domain->disk_quota_mb && $domain->disk_used_bytes >= (int) $domain->disk_quota_mb * 1024 * 1024) {
            return true;
        }

        return (bool) ($domain->traffic_quota_mb && $domain->traffic_used_bytes >= (int) $domain->traffic_quota_mb * 1024 * 1024);
    }

    public function humanBytes(int|float|null $bytes): string
    {
        $bytes = (float) ($bytes ?? 0);
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $index = 0;

        while ($bytes >= 1024 && $index < count($units) - 1) {
            $bytes /= 1024;
            $index++;
        }

        return $index === 0 ? number_format($bytes).' B' : number_format($bytes, 1).' '.$units[$index];
    }

    private function checkQuotas(Domain $domain, int $disk, int $traffic): void
    {
        $diskLimit = $domain->disk_quota_mb ? (int) $domain->disk_quota_mb * 1024 * 1024 : null;
        $trafficLimit = $domain->traffic_quota_mb ? (int) $domain->traffic_quota_mb * 1024 * 1024 : null;
        $violations = [];

        if ($diskLimit !== null && $diskLimit > 0 && $disk >= $diskLimit) {
            $violations[] = sprintf('disk %s of %s', $this->humanBytes($disk), $this->humanBytes($diskLimit));
        }

        if ($trafficLimit !== null && $trafficLimit > 0 && $traffic >= $trafficLimit) {
            $violations[] = sprintf('traffic %s of %s', $this->humanBytes($traffic), $this->humanBytes($trafficLimit));
        }

        $key = 'domain:'.$domain->getKey().':quota';

        if ($violations === []) {
            $this->alerts->resolve(
                key: $key,
                title: "Quota normal: {$domain->domain}",
                body: "Usage is back within the configured limits for {$domain->domain}.",
            );

            return;
        }

        $this->alerts->raise(
            key: $key,
            type: 'domain_quota',
            severity: 'warning',
            title: "Quota exceeded: {$domain->domain}",
            body: ucfirst(implode(' and ', $violations)).' at '.now()->format('Y-m-d H:i:s').'.',
        );
    }

    private function isAllowedPath(string $path): bool
    {
        foreach ((array) config('panel.domain_roots', ['/var/www']) as $root) {
            $realRoot = realpath((string) $root) ?: rtrim((string) $root, '/');

            if ($realRoot !== '' && ($path === $realRoot || str_starts_with($path, rtrim($realRoot, '/').'/'))) {
                return true;
            }
        }

        return false;
    }
}
