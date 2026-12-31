<?php

namespace App\Services\Operations;

use Illuminate\Support\Facades\Cache;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Read-only snapshot of host-level schedules: /etc/crontab, /etc/cron.d,
 * user crontabs and systemd timers. Commands shell out only from the CLI
 * scheduler (system:schedules) and store the result in cache for the web UI.
 */
class SystemSchedule
{
    public const CACHE_KEY = 'system.schedules';

    public function __construct(private ServiceAgent $agent) {}

    /**
     * @return array{
     *     cron: list<array{source: string, user: string, schedule: string, command: string, raw: string}>,
     *     timers: list<array{unit: string, activates: string, next: ?string, last: ?string}>,
     *     root_crontab: string,
     *     helper: bool,
     *     generated_at: ?string
     * }
     */
    public function snapshot(): array
    {
        $cached = Cache::get(self::CACHE_KEY);

        if (is_array($cached)) {
            return $cached;
        }

        return $this->emptySnapshot();
    }

    /**
     * @return array{
     *     cron: list<array{source: string, user: string, schedule: string, command: string, raw: string}>,
     *     timers: list<array{unit: string, activates: string, next: ?string, last: ?string}>,
     *     root_crontab: string,
     *     helper: bool,
     *     generated_at: ?string
     * }
     */
    public function emptySnapshot(): array
    {
        return [
            'cron' => [],
            'timers' => [],
            'root_crontab' => '',
            'helper' => false,
            'generated_at' => null,
        ];
    }

    public function refresh(): array
    {
        $cron = [];

        foreach ([
            '/etc/crontab' => true,
            '/etc/anacrontab' => true,
        ] as $path => $hasUser) {
            if (is_readable($path)) {
                $cron = [...$cron, ...$this->parseCron((string) file_get_contents($path), $path, $hasUser)];
            }
        }

        foreach (glob('/etc/cron.d/*') ?: [] as $path) {
            if (is_file($path) && is_readable($path)) {
                $cron = [...$cron, ...$this->parseCron((string) file_get_contents($path), basename($path), true)];
            }
        }

        // www-data's own crontab (no user column in spool files).
        foreach (['/var/spool/cron/crontabs/www-data', '/var/spool/cron/www-data'] as $path) {
            if (is_file($path) && is_readable($path)) {
                $cron = [...$cron, ...$this->parseCron((string) file_get_contents($path), 'www-data crontab', false, 'www-data')];
            }
        }

        $rootCrontab = '';
        $helper = $this->agent->available();

        if ($helper) {
            try {
                $result = $this->agent->rootCrontab();
                $rootCrontab = trim((string) ($result['output'] ?? ''));

                if ($rootCrontab !== '') {
                    $cron = [...$cron, ...$this->parseCron($rootCrontab, 'root crontab', false, 'root')];
                }
            } catch (Throwable $exception) {
                $rootCrontab = 'Could not read root crontab: '.$exception->getMessage();
            }
        }

        $snapshot = [
            'cron' => array_values($cron),
            'timers' => $this->timers(),
            'root_crontab' => $rootCrontab,
            'helper' => $helper,
            'generated_at' => now()->toIso8601String(),
        ];

        Cache::put(self::CACHE_KEY, $snapshot, now()->addHour());

        return $snapshot;
    }

    /**
     * @return list<array{unit: string, activates: string, next: ?string, last: ?string}>
     */
    public function timers(): array
    {
        try {
            $process = new Process(['systemctl', 'list-timers', '--all', '--no-pager', '--output=json']);
            $process->setTimeout(15);
            $process->run();

            if (! $process->isSuccessful()) {
                return [];
            }

            $decoded = json_decode($process->getOutput(), true);

            return is_array($decoded) ? $this->parseTimers($decoded) : [];
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Parse crontab text into individual entries.
     *
     * @return list<array{source: string, user: string, schedule: string, command: string, raw: string}>
     */
    public function parseCron(string $contents, string $source, bool $hasUserField, string $defaultUser = 'root'): array
    {
        $entries = [];

        foreach (preg_split('/\r\n|\r|\n/', $contents) ?: [] as $line) {
            $line = trim($line);

            if ($line === '' || str_starts_with($line, '#') || preg_match('/^[A-Za-z_][A-Za-z0-9_]*\s*=/', $line) === 1) {
                continue;
            }

            $tokens = preg_split('/\s+/', $line) ?: [];

            if ($tokens === []) {
                continue;
            }

            if (str_starts_with($tokens[0], '@')) {
                $scheduleTokens = [array_shift($tokens)];
            } else {
                if (count($tokens) < 6) {
                    continue;
                }

                $scheduleTokens = array_splice($tokens, 0, 5);
            }

            $user = $defaultUser;

            if ($hasUserField && $tokens !== []) {
                $user = (string) array_shift($tokens);
            }

            $command = trim(implode(' ', $tokens));

            if ($command === '') {
                continue;
            }

            $entries[] = [
                'source' => $source,
                'user' => $user,
                'schedule' => implode(' ', $scheduleTokens),
                'command' => $command,
                'raw' => $line,
            ];
        }

        return $entries;
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<array{unit: string, activates: string, next: ?string, last: ?string}>
     */
    public function parseTimers(array $rows): array
    {
        $timers = [];

        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }

            $unit = (string) ($row['unit'] ?? '');

            if ($unit === '') {
                continue;
            }

            $timers[] = [
                'unit' => $unit,
                'activates' => (string) ($row['activates'] ?? ''),
                'next' => isset($row['next']) ? (string) $row['next'] : null,
                'last' => isset($row['last']) ? (string) $row['last'] : null,
            ];
        }

        return $timers;
    }
}
