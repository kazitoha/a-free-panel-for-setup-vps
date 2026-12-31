<?php

namespace App\Services\Monitoring;

use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;

class DiskUsage
{
    public const CACHE_KEY = 'disk.snapshot';

    public const REQUEST_KEY = 'disk.scan_requested';

    private const MAX_AGE_MINUTES = 30;

    /**
     * @var list<string>
     */
    private const ROOTS = [
        '/var/www',
        '/var/log',
        '/var/lib/docker',
        '/var/lib/mysql',
        '/var/cache',
        '/tmp',
        '/home',
        '/mailu',
    ];

    /**
     * Cached snapshot for the web UI; falls back to cheap totals when no scan exists.
     *
     * @return array<string, mixed>
     */
    public function snapshot(): array
    {
        $cached = Cache::get(self::CACHE_KEY);

        return is_array($cached) ? $cached : $this->basic();
    }

    public function needsScan(): bool
    {
        if (Cache::has(self::REQUEST_KEY)) {
            return true;
        }

        $cached = Cache::get(self::CACHE_KEY);

        if (! is_array($cached) || empty($cached['scanned_at'])) {
            return true;
        }

        return Carbon::parse($cached['scanned_at'])->lt(now()->subMinutes(self::MAX_AGE_MINUTES));
    }

    public function requestScan(): void
    {
        Cache::put(self::REQUEST_KEY, now()->getTimestamp(), now()->addHour());
    }

    /**
     * Run the expensive scan. Must be called from the CLI: PHP-FPM disables shell_exec.
     *
     * @return array<string, mixed>
     */
    public function scan(): array
    {
        if (! function_exists('shell_exec')) {
            return $this->basic();
        }

        $snapshot = $this->basic();
        $snapshot['inodes'] = $this->inodes();
        $snapshot['roots'] = $this->roots($snapshot['disk']['used']);
        $snapshot['top_dirs'] = $this->topDirs();
        $snapshot['large_files'] = $this->largeFiles();
        $snapshot['docker'] = $this->docker();
        $snapshot['scanned_at'] = now()->toIso8601String();

        Cache::put(self::CACHE_KEY, $snapshot, now()->addHours(2));
        Cache::forget(self::REQUEST_KEY);

        return $snapshot;
    }

    /**
     * @return array<string, mixed>
     */
    private function basic(): array
    {
        $total = (float) disk_total_space('/');
        $free = (float) disk_free_space('/');
        $used = max(0.0, $total - $free);

        return [
            'scanned_at' => null,
            'disk' => [
                'total' => (int) $total,
                'used' => (int) $used,
                'free' => (int) $free,
                'percent' => $total > 0 ? round($used / $total * 100, 1) : 0.0,
            ],
            'inodes' => null,
            'roots' => [],
            'top_dirs' => [],
            'large_files' => [],
            'docker' => [],
        ];
    }

    /**
     * @return array{total:int, used:int, free:int, percent:float}|null
     */
    private function inodes(): ?array
    {
        $output = trim((string) shell_exec('df -i --output=itotal,iused,iavail,ipcent / 2>/dev/null'));
        $lines = preg_split('/\R/', $output) ?: [];
        $line = trim((string) end($lines));

        if (! preg_match('/^(\d+)\s+(\d+)\s+(\d+)\s+(\d+)%$/', $line, $matches)) {
            return null;
        }

        return [
            'total' => (int) $matches[1],
            'used' => (int) $matches[2],
            'free' => (int) $matches[3],
            'percent' => (float) $matches[4],
        ];
    }

    /**
     * @return list<array{path:string, bytes:int, percent:float}>
     */
    private function roots(int $used): array
    {
        $rows = [];

        foreach (self::ROOTS as $path) {
            if (! is_dir($path)) {
                continue;
            }

            $output = (string) shell_exec('timeout 60 du -sxb '.escapeshellarg($path).' 2>/dev/null');
            $parsed = self::parseSizeLines($output)[0] ?? null;

            if ($parsed === null) {
                continue;
            }

            $rows[] = [
                'path' => $path,
                'bytes' => $parsed['bytes'],
                'percent' => $used > 0 ? round($parsed['bytes'] / $used * 100, 1) : 0.0,
            ];
        }

        usort($rows, fn (array $a, array $b): int => $b['bytes'] <=> $a['bytes']);

        return $rows;
    }

    /**
     * @return list<array{path:string, bytes:int}>
     */
    private function topDirs(): array
    {
        $output = (string) shell_exec('timeout 120 du -x -d1 -b /var/www /var/log /tmp 2>/dev/null | sort -rn | head -15');

        return self::parseSizeLines($output);
    }

    /**
     * @return list<array{path:string, bytes:int}>
     */
    private function largeFiles(): array
    {
        $output = (string) shell_exec(
            "timeout 60 find /var/www /var/log /tmp -xdev -type f -size +25M -printf '%s\\t%p\\n' 2>/dev/null | sort -rn | head -20"
        );

        return self::parseSizeLines($output);
    }

    /**
     * @return list<array{type:string, size:string, reclaimable:string}>
     */
    private function docker(): array
    {
        $output = trim((string) shell_exec("timeout 10 docker system df --format '{{.Type}}|{{.Size}}|{{.Reclaimable}}' 2>/dev/null"));

        if ($output === '') {
            return [];
        }

        $rows = [];

        foreach (preg_split('/\R/', $output) ?: [] as $line) {
            $parts = explode('|', $line);

            if (count($parts) !== 3) {
                continue;
            }

            $rows[] = [
                'type' => $parts[0],
                'size' => $parts[1],
                'reclaimable' => $parts[2],
            ];
        }

        return $rows;
    }

    /**
     * Parse `du` / `find` output lines shaped like "1234\t/path".
     *
     * @return list<array{path:string, bytes:int}>
     */
    public static function parseSizeLines(string $output): array
    {
        $rows = [];

        foreach (preg_split('/\R/', trim($output)) ?: [] as $line) {
            if (preg_match('/^(\d+)\s+(.+)$/', trim($line), $matches)) {
                $rows[] = ['bytes' => (int) $matches[1], 'path' => $matches[2]];
            }
        }

        return $rows;
    }

    public static function humanBytes(int|float $bytes, int $precision = 1): string
    {
        if ($bytes <= 0) {
            return '0 B';
        }

        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $power = $bytes > 0 ? (int) floor(log($bytes, 1024)) : 0;
        $power = min($power, count($units) - 1);
        $value = $bytes / (1024 ** $power);

        return number_format($value, $precision).' '.$units[$power];
    }
}
