<?php

namespace App\Services\Monitoring;

use Illuminate\Support\Facades\Cache;

class ServerStats
{
    /**
     * @var list<string>
     */
    private const SERVICE_NAMES = ['caddy', 'php8.4-fpm', 'mysql', 'pdns', 'docker', 'fail2ban'];

    /**
     * @return list<string>
     */
    public static function serviceNames(): array
    {
        return self::SERVICE_NAMES;
    }

    /**
     * @return array<string, mixed>
     */
    public function snapshot(): array
    {
        $memory = $this->memory();
        $diskTotal = (float) disk_total_space('/');
        $diskFree = (float) disk_free_space('/');
        $diskUsed = $diskTotal - $diskFree;

        return [
            'load' => sys_getloadavg() ?: [0, 0, 0],
            'cpu_cores' => $this->cpuCores(),
            'memory' => $memory,
            'disk' => [
                'total' => $diskTotal,
                'used' => $diskUsed,
                'percent' => $diskTotal > 0 ? round($diskUsed / $diskTotal * 100, 1) : 0,
            ],
            'uptime' => $this->uptime(),
            'services' => $this->services(),
            'php_version' => PHP_VERSION,
        ];
    }

    /**
     * @return array{total:int, used:int, available:int, percent:float}
     */
    private function memory(): array
    {
        $info = [];

        foreach (@file('/proc/meminfo') ?: [] as $line) {
            if (preg_match('/^(\w+):\s+(\d+)/', $line, $m)) {
                $info[$m[1]] = (int) $m[2];
            }
        }

        $total = $info['MemTotal'] ?? 0;
        $available = $info['MemAvailable'] ?? ($info['MemFree'] ?? 0);
        $used = max(0, $total - $available);

        return [
            'total' => $total,
            'used' => $used,
            'available' => $available,
            'percent' => $total > 0 ? round($used / $total * 100, 1) : 0,
        ];
    }

    private function cpuCores(): int
    {
        $cpuinfo = @file('/proc/cpuinfo') ?: [];

        return max(1, count(preg_grep('/^processor\s*:/', $cpuinfo)));
    }

    private function uptime(): string
    {
        $seconds = (int) explode(' ', trim((string) @file_get_contents('/proc/uptime')))[0];
        $days = intdiv($seconds, 86400);
        $hours = intdiv($seconds % 86400, 3600);
        $minutes = intdiv($seconds % 3600, 60);

        return $days > 0 ? "{$days}d {$hours}h" : "{$hours}h {$minutes}m";
    }

    /**
     * @return array<string, string>
     */
    private function services(): array
    {
        $cached = Cache::get('server.services');

        // PHP-FPM disables shell_exec; the scheduler (CLI) fills this cache.
        if (! function_exists('shell_exec')) {
            return is_array($cached)
                ? $cached
                : array_fill_keys(self::SERVICE_NAMES, 'unknown');
        }

        $result = [];

        foreach (self::SERVICE_NAMES as $name) {
            $state = trim((string) @shell_exec('systemctl is-active '.escapeshellarg($name).' 2>/dev/null'));
            $result[$name] = $state !== '' ? $state : 'unknown';
        }

        Cache::put('server.services', $result, now()->addMinutes(15));

        return $result;
    }
}
