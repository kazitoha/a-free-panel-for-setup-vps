<?php

namespace App\Services\Security;

use App\Filament\Pages\ActiveSessions;
use App\Filament\Pages\ManageBackups;
use App\Filament\Pages\ManagePhpVersions;
use App\Filament\Pages\ManagePorts;
use App\Filament\Pages\ManageServices;
use App\Filament\Pages\ManageUpdates;
use App\Filament\Resources\Sites\SiteResource;
use App\Filament\Resources\Users\UserResource;
use App\Models\LocalBackup;
use App\Models\Site;
use App\Models\User;
use App\Services\Operations\PackageUpdates;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Computes the Security Health Score shown on the dashboard.
 *
 * The scheduled `security:audit` command probes host state (fail2ban,
 * PHP-FPM disable_functions) and caches the full report. The dashboard widget
 * reads that cache, so web requests never shell out or run password hashes.
 */
class SecurityAudit
{
    public const SYSTEM_CACHE_KEY = 'security.system-audit';

    public const REPORT_CACHE_KEY = 'security.audit.report';

    private const DANGEROUS_PHP_FUNCTIONS = ['exec', 'shell_exec', 'system', 'passthru', 'proc_open', 'popen'];

    private const RISKY_PORTS = [3306, 5432, 5433, 6379, 11211, 27017, 9200, 9300, 2375, 2376, 5984, 1433, 1521, 2049, 21, 23, 3389];

    private const WEAK_PASSWORDS = [
        'password', 'password123', 'admin', 'admin123', 'administrator', '123456', '12345678',
        '123456789', 'qwerty', 'letmein', 'welcome', 'changeme', 'root', 'vpspanel', 'panel',
        'default', 'passw0rd', 'iloveyou', 'abc123', 'secret',
    ];

    /**
     * Probe the host (CLI only) and cache the result for the widget.
     *
     * @return array<string, mixed>
     */
    public function refreshSystem(): array
    {
        $disabled = $this->phpDisabledFunctions();
        $fail2ban = $this->fail2banActive();

        $snapshot = [
            'checked_at' => now()->toIso8601String(),
            'fail2ban_active' => $fail2ban,
            'php_disabled_functions' => $disabled['functions'],
            'php_config_found' => $disabled['found'],
            'php_config_files' => $disabled['files'],
        ];

        Cache::put(self::SYSTEM_CACHE_KEY, $snapshot, now()->addDay());

        return $snapshot;
    }

    /**
     * Refresh host probes and recompute the cached dashboard report. Runs on
     * the CLI scheduler only.
     *
     * @return array{score: int, grade: string, status: string, summary: string, generated_at: string, checks: list<array{key: string, label: string, status: string, detail: string, weight: int, action: array{label: string, url: string|null}|null}>}
     */
    public function refreshReport(): array
    {
        $this->refreshSystem();

        return $this->cacheReport();
    }

    /**
     * Dashboard-safe report reader. Returns the cached scheduler snapshot and
     * never shells out; if the cache is empty it computes DB/cache checks once.
     *
     * @return array{score: int, grade: string, status: string, summary: string, generated_at: string, checks: list<array{key: string, label: string, status: string, detail: string, weight: int, action: array{label: string, url: string|null}|null}>}
     */
    public function report(): array
    {
        try {
            $cached = Cache::get(self::REPORT_CACHE_KEY);
        } catch (Throwable) {
            $cached = null;
        }

        if (is_array($cached) && isset($cached['checks'], $cached['score'])) {
            return $cached;
        }

        return $this->cacheReport();
    }

    /**
     * @return array{score: int, grade: string, status: string, summary: string, generated_at: string, checks: list<array{key: string, label: string, status: string, detail: string, weight: int, action: array{label: string, url: string|null}|null}>}
     */
    private function cacheReport(): array
    {
        $report = $this->computeReport();
        $report['generated_at'] = now()->toIso8601String();

        try {
            Cache::put(self::REPORT_CACHE_KEY, $report, now()->addMinutes(20));
        } catch (Throwable) {
            // The widget can still render the freshly computed report.
        }

        return $report;
    }

    /**
     * @return array{
     *     score: int,
     *     grade: string,
     *     status: string,
     *     summary: string,
     *     checks: list<array{key: string, label: string, status: string, detail: string, weight: int, action: array{label: string, url: string|null}|null}>
     * }
     */
    private function computeReport(): array
    {
        $checks = [
            $this->adminPasswordCheck(),
            $this->twoFactorCheck(),
            $this->pendingUpdatesCheck(),
            $this->backupAgeCheck(),
            $this->sslExpiryCheck(),
            $this->openPortsCheck(),
            $this->phpDisableFunctionsCheck(),
            $this->fail2banCheck(),
        ];

        $earned = 0;
        $total = 0;
        $failures = 0;

        foreach ($checks as $check) {
            $weight = (int) $check['weight'];
            $total += $weight;
            $earned += match ($check['status']) {
                'pass' => $weight,
                'warn' => (int) round($weight * 0.5),
                'unknown' => (int) round($weight * 0.5),
                default => 0,
            };

            if ($check['status'] === 'fail') {
                $failures++;
            }
        }

        $score = $total > 0 ? (int) round($earned / $total * 100) : 0;

        $grade = match (true) {
            $score >= 90 => 'A',
            $score >= 80 => 'B',
            $score >= 65 => 'C',
            $score >= 50 => 'D',
            default => 'F',
        };

        $status = match (true) {
            $score >= 85 => 'good',
            $score >= 65 => 'warning',
            default => 'critical',
        };

        $summary = $failures === 0
            ? 'No critical security findings.'
            : $failures.' critical security '.($failures === 1 ? 'finding needs' : 'findings need').' attention.';

        return [
            'score' => $score,
            'grade' => $grade,
            'status' => $status,
            'summary' => $summary,
            'checks' => $checks,
        ];
    }

    /**
     * @return array{key: string, label: string, status: string, detail: string, weight: int, action: array{label: string, url: string|null}|null}
     */
    private function adminPasswordCheck(): array
    {
        $admins = User::query()->where('role', User::ROLE_ADMIN)->get();
        $signature = md5($admins->map(fn (User $admin): string => implode(':', [
            $admin->getKey(),
            (string) $admin->password,
            $admin->password_changed_at?->timestamp ?? '',
        ]))->implode('|'));
        $cacheKey = 'security.audit.admin-passwords.'.$signature;
        $cached = null;

        try {
            $cached = Cache::get($cacheKey);
        } catch (Throwable) {
            // Cache is unavailable; recompute below.
        }

        if (is_array($cached) && isset($cached['weak'], $cached['old'])) {
            $weak = array_values(array_map('strval', (array) $cached['weak']));
            $old = array_values(array_map('strval', (array) $cached['old']));
        } else {
            $weak = [];
            $old = [];

            foreach ($admins as $admin) {
                foreach (self::WEAK_PASSWORDS as $candidate) {
                    try {
                        if (Hash::check($candidate, (string) $admin->password)) {
                            $weak[] = (string) $admin->email;

                            continue 2;
                        }
                    } catch (Throwable) {
                        break;
                    }
                }

                if ($admin->password_changed_at !== null && $admin->password_changed_at->lt(now()->subDays(180))) {
                    $old[] = (string) $admin->email;
                }
            }

            try {
                Cache::put($cacheKey, ['weak' => $weak, 'old' => $old], now()->addDay());
            } catch (Throwable) {
                // Ignore cache misses.
            }
        }

        if ($weak !== []) {
            return $this->check(
                'admin_password',
                'Admin passwords',
                'fail',
                'Default/weak password still set for: '.implode(', ', $weak).'. Change it immediately.',
                20,
                ['Open users', $this->url(fn (): string => UserResource::getUrl())],
            );
        }

        if ($old !== []) {
            return $this->check(
                'admin_password',
                'Admin passwords',
                'warn',
                'Password not changed in over 180 days for: '.implode(', ', $old).'.',
                20,
                ['Open users', $this->url(fn (): string => UserResource::getUrl())],
            );
        }

        return $this->check('admin_password', 'Admin passwords', 'pass', 'No weak or stale admin passwords found.', 20, null);
    }

    private function twoFactorCheck(): array
    {
        $admins = User::query()->where('role', User::ROLE_ADMIN)->get();
        $total = $admins->count();
        $enabled = $admins->filter(fn (User $user): bool => $user->hasTwoFactorEnabled())->count();
        $url = $this->url(fn (): string => ActiveSessions::getUrl());

        if ($total === 0 || $enabled === $total) {
            return $this->check('two_factor', 'Two-factor authentication', 'pass', 'All admin accounts have 2FA enabled.', 10, null);
        }

        return $this->check(
            'two_factor',
            'Two-factor authentication',
            $enabled === 0 ? 'fail' : 'warn',
            $enabled.'/'.$total.' admin accounts protect sign-in with an authenticator app.',
            10,
            ['Manage 2FA', $url],
        );
    }

    private function pendingUpdatesCheck(): array
    {
        $pending = app(PackageUpdates::class)->pendingCount();
        $url = $this->url(fn (): string => ManageUpdates::getUrl());

        if ($pending === 0) {
            return $this->check('pending_updates', 'Pending updates', 'pass', 'No package updates are waiting.', 15, null);
        }

        return $this->check(
            'pending_updates',
            'Pending updates',
            $pending > 5 ? 'fail' : 'warn',
            $pending.' package '.($pending === 1 ? 'update is' : 'updates are').' available.',
            15,
            ['Review updates', $url],
        );
    }

    private function backupAgeCheck(): array
    {
        $hours = max(1, (int) config('panel.backup_watchdog_hours', 48));
        $latest = LocalBackup::query()->where('status', 'success')->latest('completed_at')->first();
        $url = $this->url(fn (): string => ManageBackups::getUrl());

        if ($latest === null) {
            return $this->check(
                'backup_age',
                'Backup age',
                'fail',
                'No successful backup has ever been recorded.',
                20,
                ['Open backups', $url],
            );
        }

        $completed = $latest->completed_at ?? $latest->created_at;
        $ageHours = $completed ? $completed->diffInHours(now(), true) : PHP_INT_MAX;

        if ($ageHours > $hours) {
            return $this->check(
                'backup_age',
                'Backup age',
                'fail',
                'Last successful backup was '.($completed?->diffForHumans() ?? 'unknown').' (threshold '.$hours.'h).',
                20,
                ['Open backups', $url],
            );
        }

        if ($ageHours > 24) {
            return $this->check(
                'backup_age',
                'Backup age',
                'warn',
                'Last successful backup was '.($completed?->diffForHumans() ?? 'unknown').'.',
                20,
                ['Open backups', $url],
            );
        }

        return $this->check(
            'backup_age',
            'Backup age',
            'pass',
            'Last successful backup was '.($completed?->diffForHumans() ?? 'recently').'.',
            20,
            null,
        );
    }

    private function sslExpiryCheck(): array
    {
        $sites = Site::query()
            ->where('is_active', true)
            ->whereNotNull('ssl_expires_at')
            ->orderBy('ssl_expires_at')
            ->get();

        $soonest = $sites->first();

        if ($soonest === null) {
            return $this->check('ssl_expiry', 'SSL certificates', 'pass', 'No expiring tracked certificates.', 10, null);
        }

        $days = $soonest->sslDaysLeft();
        $url = $this->url(fn (): string => SiteResource::getUrl());

        if ($days !== null && $days <= 3) {
            return $this->check(
                'ssl_expiry',
                'SSL certificates',
                'fail',
                $soonest->name.($days < 0 ? ' certificate expired '.abs($days).' days ago.' : ' certificate expires in '.$days.' days.'),
                10,
                ['Open sites', $url],
            );
        }

        if ($days !== null && $days <= 14) {
            return $this->check(
                'ssl_expiry',
                'SSL certificates',
                'warn',
                $soonest->name.' certificate expires in '.$days.' days.',
                10,
                ['Open sites', $url],
            );
        }

        return $this->check('ssl_expiry', 'SSL certificates', 'pass', 'Earliest certificate expires in '.$days.' days.', 10, null);
    }

    private function openPortsCheck(): array
    {
        $snapshot = app(FirewallManager::class)->snapshot();
        $url = $this->url(fn (): string => ManagePorts::getUrl().'?tab=listening');

        if ($snapshot['listeners'] === [] && ! ($snapshot['available'] ?? false)) {
            return $this->check(
                'open_ports',
                'Risky open ports',
                'unknown',
                'The firewall/listener snapshot is not available yet. It refreshes every minute.',
                15,
                ['Open firewall', $url],
            );
        }

        $defaultDeny = ($snapshot['default_incoming'] ?? '') === 'deny';
        $rules = collect($snapshot['rules'] ?? []);
        $exposed = [];

        foreach ($snapshot['listeners'] ?? [] as $listener) {
            $port = (int) ($listener['port'] ?? 0);
            $address = (string) ($listener['address'] ?? '');
            $protocol = strtolower((string) ($listener['protocol'] ?? 'tcp'));

            if (! in_array($port, self::RISKY_PORTS, true)) {
                continue;
            }

            if (! in_array($address, ['0.0.0.0', '::', '*', ''], true)) {
                continue;
            }

            $allowed = ! $defaultDeny || $rules->contains(function (array $rule) use ($port, $protocol): bool {
                if (($rule['action'] ?? '') === 'deny') {
                    return false;
                }

                $rulePort = (int) ($rule['port'] ?? 0);
                $ruleProtocol = strtolower((string) ($rule['protocol'] ?? 'any'));

                return $rulePort === $port && in_array($ruleProtocol, [$protocol, 'any'], true);
            });

            if ($allowed) {
                $exposed[$port] = true;
            }
        }

        if ($exposed !== []) {
            $ports = implode(', ', array_keys($exposed));

            return $this->check(
                'open_ports',
                'Risky open ports',
                'fail',
                'Database/cache ports publicly reachable: '.$ports.'. Restrict them in the firewall.',
                15,
                ['Fix in firewall', $this->url(fn (): string => ManagePorts::getUrl())],
            );
        }

        return $this->check('open_ports', 'Risky open ports', 'pass', 'No risky database/cache ports are exposed publicly.', 15, null);
    }

    private function phpDisableFunctionsCheck(): array
    {
        $system = $this->systemSnapshot();
        $url = $this->url(fn (): string => ManagePhpVersions::getUrl());

        if ($system === null) {
            return $this->check(
                'php_fpm',
                'PHP-FPM command execution',
                'unknown',
                'Not audited yet. Run php artisan security:audit or wait for the scheduler.',
                10,
                ['PHP versions', $url],
            );
        }

        if (! ($system['php_config_found'] ?? false)) {
            return $this->check(
                'php_fpm',
                'PHP-FPM command execution',
                'warn',
                'No active disable_functions setting was found in /etc/php/*/fpm.',
                10,
                ['PHP versions', $url],
            );
        }

        $disabled = array_map('strval', (array) ($system['php_disabled_functions'] ?? []));
        $missing = array_values(array_diff(self::DANGEROUS_PHP_FUNCTIONS, $disabled));

        if ($missing === []) {
            return $this->check('php_fpm', 'PHP-FPM command execution', 'pass', 'PHP-FPM disables '.implode(', ', self::DANGEROUS_PHP_FUNCTIONS).'.', 10, null);
        }

        $status = count($missing) === count(self::DANGEROUS_PHP_FUNCTIONS) ? 'fail' : 'warn';

        return $this->check(
            'php_fpm',
            'PHP-FPM command execution',
            $status,
            'Enabled in PHP-FPM: '.implode(', ', $missing).'. Add them to disable_functions in the FPM php.ini.',
            10,
            ['PHP versions', $url],
        );
    }

    private function fail2banCheck(): array
    {
        $system = $this->systemSnapshot();
        $url = $this->url(fn (): string => ManageServices::getUrl());

        if ($system === null) {
            return $this->check(
                'fail2ban',
                'Fail2ban',
                'unknown',
                'Not audited yet. Run php artisan security:audit or wait for the scheduler.',
                10,
                ['Services', $url],
            );
        }

        if (! ($system['fail2ban_active'] ?? false)) {
            return $this->check('fail2ban', 'Fail2ban', 'fail', 'fail2ban is not active, so brute-force attempts are not blocked.', 10, ['Services', $url]);
        }

        return $this->check('fail2ban', 'Fail2ban', 'pass', 'fail2ban is active.', 10, ['Services', $url]);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function systemSnapshot(): ?array
    {
        try {
            $snapshot = Cache::get(self::SYSTEM_CACHE_KEY);
        } catch (Throwable) {
            $snapshot = null;
        }

        return is_array($snapshot) ? $snapshot : null;
    }

    /**
     * @return array{found: bool, functions: list<string>, files: list<string>}
     */
    private function phpDisabledFunctions(): array
    {
        $files = array_merge(
            glob('/etc/php/*/fpm/php.ini') ?: [],
            glob('/etc/php/*/fpm/pool.d/*.conf') ?: [],
        );

        $functions = [];
        $found = false;
        $matchedFiles = [];

        foreach ($files as $file) {
            $contents = @file_get_contents($file);

            if ($contents === false) {
                continue;
            }

            $parsed = self::parseDisabledFunctions($contents);

            if ($parsed === null) {
                continue;
            }

            $found = true;
            $matchedFiles[] = $file;
            $functions = array_merge($functions, $parsed);
        }

        $functions = array_values(array_unique($functions));
        sort($functions);

        return [
            'found' => $found,
            'functions' => $functions,
            'files' => array_values(array_unique($matchedFiles)),
        ];
    }

    /**
     * Parse active disable_functions directives from one php.ini or FPM pool
     * config. Commented examples and directive lines with an empty value are
     * handled without bleeding into following lines.
     *
     * @return list<string>|null Null when the file has no active directive.
     */
    public static function parseDisabledFunctions(string $contents): ?array
    {
        if (preg_match_all('/^[ \t]*(?:php_(?:admin_)?value\[disable_functions\]|disable_functions)[ \t]*=[ \t]*(.*)$/mi', $contents, $matches) === 0) {
            return null;
        }

        $functions = [];

        foreach ($matches[1] as $line) {
            $line = trim($line, " \t\"'");

            if ($line === '') {
                continue;
            }

            foreach (explode(',', $line) as $function) {
                $function = strtolower(trim($function, " \t\"'"));

                if ($function !== '') {
                    $functions[] = $function;
                }
            }
        }

        return array_values(array_unique($functions));
    }

    private function fail2banActive(): bool
    {
        try {
            $process = new Process(['systemctl', 'is-active', 'fail2ban']);
            $process->setTimeout(10);
            $process->run();

            return trim($process->getOutput()) === 'active';
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @param  array{0: string, 1: string|null}|null  $action
     * @return array{key: string, label: string, status: string, detail: string, weight: int, action: array{label: string, url: string|null}|null}
     */
    private function check(string $key, string $label, string $status, string $detail, int $weight, ?array $action): array
    {
        return [
            'key' => $key,
            'label' => $label,
            'status' => $status,
            'detail' => $detail,
            'weight' => $weight,
            'action' => $action === null ? null : ['label' => $action[0], 'url' => $action[1]],
        ];
    }

    private function url(\Closure $resolver): ?string
    {
        try {
            return $resolver();
        } catch (Throwable) {
            return null;
        }
    }
}
