<?php

namespace App\Services\Operations;

use App\Models\Domain;
use App\Models\PackageUpdate;
use App\Services\Support\ActivityLogger;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

class PackageUpdates
{
    private const AGENT = '/usr/local/bin/panel-upgrade';

    /**
     * Pseudo package name used in the upgrade history for the "Update all"
     * action, which runs one apt-get upgrade for the whole server.
     */
    public const SYSTEM_PACKAGE = 'system-packages';

    private const CACHE_KEY = 'package.upgradable';

    private const PHPMYADMIN_CACHE_KEY = 'package.phpmyadmin.latest';

    /**
     * PHP series the apt repositories can install, cached by the CLI check so
     * the web app can validate an install without running apt itself.
     */
    private const PHP_AVAILABLE_CACHE_KEY = 'package.php.available';

    /**
     * Packages with a pending upgrade, from the cache the scheduler (CLI)
     * fills. PHP-FPM disables shell_exec, so the web app never runs apt.
     *
     * @return list<array{name: string, source: string, new: string, current: string}>
     */
    public function upgradable(): array
    {
        $cached = Cache::get(self::CACHE_KEY);

        if (is_array($cached)) {
            return array_values($cached);
        }

        // CLI (tests, scheduler): shell_exec is available, so check directly.
        if (function_exists('shell_exec')) {
            return $this->checkIndex();
        }

        return [];
    }

    public function lastCheckedAt(): ?CarbonInterface
    {
        $timestamp = Cache::get(self::CACHE_KEY.'.checked_at');

        return is_int($timestamp)
            ? Carbon::createFromTimestamp($timestamp, timezone: config('app.timezone'))
            : null;
    }

    /**
     * Number of packages in the last cached apt check. Used for the sidebar
     * badge, so it only reads the cache and never shells out.
     */
    public function pendingCount(): int
    {
        $cached = Cache::get(self::CACHE_KEY);

        return is_array($cached) ? count($cached) : 0;
    }

    /**
     * Refresh the apt index through the agent, list upgradable packages and
     * cache the result. Must run on the CLI (scheduler or tests).
     *
     * @return list<array{name: string, source: string, new: string, current: string}>
     */
    public function checkIndex(): array
    {
        if ($this->agentAvailable()) {
            $this->runAgent('refresh');
        }

        return $this->refreshCachedList();
    }

    /**
     * Re-read `apt list --upgradable` without refreshing the apt index and
     * cache the result. Called after the scheduler ran upgrades so the page
     * and the sidebar badge clear immediately instead of waiting for the next
     * 15-minute check.
     *
     * @return list<array{name: string, source: string, new: string, current: string}>
     */
    public function refreshCachedList(): array
    {
        if (! $this->canRunCommands()) {
            $cached = Cache::get(self::CACHE_KEY);

            return is_array($cached) ? $cached : [];
        }

        $raw = @shell_exec('LC_ALL=C apt list --upgradable 2>/dev/null');
        $packages = is_string($raw) ? $this->parseUpgradable($raw) : [];

        Cache::put(self::CACHE_KEY, $packages, now()->addMinutes(20));
        Cache::put(self::CACHE_KEY.'.checked_at', now()->getTimestamp(), now()->addMinutes(20));

        return $packages;
    }

    /**
     * Upgrade one package through the agent. The allowlist is enforced by the
     * agent, which runs as root. Must run on the CLI (scheduler or tests).
     *
     * @return array{ok: bool, exit_code: ?int, output: string}
     */
    public function upgrade(string $package): array
    {
        if (! preg_match('/^[a-z0-9][a-z0-9+.-]*$/', $package)) {
            return ['ok' => false, 'exit_code' => null, 'output' => "Invalid package name: {$package}"];
        }

        if (preg_match('/^php-uninstall-([0-9]+\.[0-9]+)$/', $package, $matches)) {
            $refusal = $this->phpUninstallRefusal($matches[1]);

            if ($refusal !== null) {
                return [
                    'ok' => false,
                    'exit_code' => null,
                    'output' => $this->phpUninstallRefusalMessage($matches[1], $refusal),
                ];
            }
        }

        if (! $this->agentAvailable()) {
            return [
                'ok' => false,
                'exit_code' => null,
                'output' => 'The '.$this->agent().' agent is not installed on this server (see deploy/panel-upgrade in the repo).',
            ];
        }

        $arguments = $this->agentArguments($package);

        if ($arguments === null) {
            return [
                'ok' => false,
                'exit_code' => null,
                'output' => "{$package} cannot be upgraded from the panel: it is not in "
                    .$this->setting('panel.upgrade_allowlist', '/etc/panel-upgrade.allowlist').'.',
            ];
        }

        return $this->runAgent(implode(' ', array_map('escapeshellarg', $arguments)));
    }

    /**
     * Upgrade every apt package on the server through the agent. This is the
     * backend of the panel's "Update all" action and must run on the CLI.
     *
     * @return array{ok: bool, exit_code: ?int, output: string}
     */
    public function systemUpgrade(): array
    {
        if (! $this->agentAvailable()) {
            return [
                'ok' => false,
                'exit_code' => null,
                'output' => 'The '.$this->agent().' agent is not installed on this server (see deploy/panel-upgrade in the repo).',
            ];
        }

        return $this->runAgent('system-upgrade');
    }

    /**
     * Arguments for the agent that upgrade one package, or null when the panel
     * may not touch it. phpMyAdmin is a tarball install, so it does not go
     * through apt; the version is resolved here and re-checked by the agent.
     *
     * @return list<string>|null
     */
    public function agentArguments(string $package): ?array
    {
        if ($package === 'phpmyadmin') {
            $latest = $this->latestPhpMyAdminVersion();

            return $latest === null ? null : ['phpmyadmin', $latest];
        }

        if (preg_match('/^php([0-9]+\.[0-9]+)$/', $package, $matches)) {
            return ['php-install', $matches[1]];
        }

        if (preg_match('/^php-uninstall-([0-9]+\.[0-9]+)$/', $package, $matches)) {
            return ['php-uninstall', $matches[1]];
        }

        if (! preg_match('/^[a-z0-9][a-z0-9+.-]*$/', $package)) {
            return null;
        }

        return $this->isAllowlisted($package) ? ['upgrade', $package] : null;
    }

    /**
     * Whether the panel is allowed to upgrade that package: either it matches
     * the root-owned allowlist, or it is the phpMyAdmin tarball install.
     */
    public function canUpgrade(string $package): bool
    {
        return $this->agentAvailable() && $this->agentArguments($package) !== null;
    }

    /**
     * Queue a PHP series install as a package-updates job (runs via CLI).
     *
     * Returns `queued`, `pending`, `invalid` (not a PHP series) or
     * `unavailable` (valid series, but the apt repositories do not carry it).
     */
    public function queuePhpInstall(string $version, string $requestedBy): string
    {
        $series = $this->normalizePhpSeries($version);

        if ($series === null) {
            return 'invalid';
        }

        if (in_array($series, $this->phpVersions(), true)) {
            return 'installed';
        }

        if ($this->phpSeriesAvailable($series) === false) {
            return 'unavailable';
        }

        return $this->queueUpgrade('php'.$series, $requestedBy, pendingResult: 'pending');
    }

    /**
     * Queue removal of an installed PHP series unless it is the panel runtime
     * or a configured Laravel/PHP domain still uses it.
     *
     * @return 'queued'|'pending'|'invalid'|'current'|'in_use'|'not_installed'
     */
    public function queuePhpUninstall(string $version, string $requestedBy): string
    {
        $series = $this->normalizePhpSeries($version);

        if ($series === null) {
            return 'invalid';
        }

        $refusal = $this->phpUninstallRefusal($series);

        if ($refusal !== null) {
            return $refusal;
        }

        $package = 'php-uninstall-'.$series;
        $hasPendingPhpOperation = PackageUpdate::query()
            ->whereIn('status', ['requested', 'running'])
            ->where(function ($query) use ($package, $series): void {
                $query
                    ->where('package', 'php'.$series)
                    ->orWhere('package', 'like', 'php'.$series.'-%')
                    ->orWhere('package', $package);
            })
            ->exists();

        if ($hasPendingPhpOperation) {
            return 'pending';
        }

        return $this->queueUpgrade($package, $requestedBy, pendingResult: 'pending');
    }

    /**
     * Patch upgrades the panel may run for an installed PHP series (8.4-fpm,
     * 8.4-cli, 8.4-common ...), from the cached apt list.
     *
     * @return list<array{name: string, source: string, new: string, current: string}>
     */
    public function phpSeriesUpdates(string $series): array
    {
        $pattern = '/^php'.preg_quote($series, '/').'(?:-|$)/';

        return array_values(array_filter(
            $this->upgradable(),
            fn (array $package): bool => preg_match($pattern, $package['name']) === 1
                && $this->canUpgrade($package['name']),
        ));
    }

    /**
     * Queue every allowlisted patch upgrade of one PHP series.
     *
     * @return array{queued: int, pending: int}
     */
    public function queuePhpSeriesUpgrades(string $series, string $requestedBy): array
    {
        $result = ['queued' => 0, 'pending' => 0];

        if (PackageUpdate::query()
            ->where('package', 'php-uninstall-'.$series)
            ->whereIn('status', ['requested', 'running'])
            ->exists()) {
            return ['queued' => 0, 'pending' => 1];
        }

        foreach ($this->phpSeriesUpdates($series) as $package) {
            $status = $this->queueUpgrade($package['name'], $requestedBy);
            $result[$status] = ($result[$status] ?? 0) + 1;
        }

        return $result;
    }

    /**
     * Queue one package upgrade for the CLI scheduler, ignoring duplicates.
     */
    public function queueUpgrade(string $package, string $requestedBy, string $pendingResult = 'pending'): string
    {
        if (! preg_match('/^[a-z0-9][a-z0-9+.-]*$/', $package)) {
            return 'invalid';
        }

        $pending = PackageUpdate::query()
            ->whereIn('status', ['requested', 'running'])
            ->where('package', $package)
            ->exists();

        if ($pending) {
            return $pendingResult;
        }

        PackageUpdate::create([
            'package' => $package,
            'requested_by' => $requestedBy,
            'status' => 'requested',
        ]);

        return 'queued';
    }

    /**
     * Package patterns from the root-owned allowlist (blank lines and # comments
     * ignored). Unreadable on purpose outside the server: then nothing is allowed.
     *
     * @return list<string>
     */
    public function allowlistPatterns(): array
    {
        $path = $this->setting('panel.upgrade_allowlist', '/etc/panel-upgrade.allowlist');

        if (! is_readable($path)) {
            return [];
        }

        $contents = @file_get_contents($path);

        if (! is_string($contents)) {
            return [];
        }

        $patterns = [];

        foreach (preg_split('/\r?\n/', $contents) ?: [] as $line) {
            $line = trim((string) Str::before($line, '#'));

            if ($line !== '') {
                $patterns[] = $line;
            }
        }

        return $patterns;
    }

    /**
     * Whether the root-owned allowlist permits this package name.
     */
    public function isAllowlisted(string $package): bool
    {
        foreach ($this->allowlistPatterns() as $pattern) {
            if (fnmatch($pattern, $package)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Version of the phpMyAdmin tarball install, from its README, or null when
     * phpMyAdmin is not installed on this server.
     */
    public function phpMyAdminVersion(): ?string
    {
        $readme = rtrim($this->setting('panel.phpmyadmin_path', '/var/www/phpmyadmin'), '/').'/README';

        if (! is_readable($readme)) {
            return null;
        }

        $contents = @file_get_contents($readme);

        if (! is_string($contents) || ! preg_match('/^Version\s+(\d+\.\d+\.\d+)/m', $contents, $matches)) {
            return null;
        }

        return $matches[1];
    }

    /**
     * Latest phpMyAdmin release, from the project's own version feed. Cached
     * for six hours; null when the feed cannot be read.
     */
    public function latestPhpMyAdminVersion(): ?string
    {
        return Cache::remember(
            self::PHPMYADMIN_CACHE_KEY,
            now()->addHours(6),
            function (): ?string {
                try {
                    $response = Http::timeout(10)->get('https://www.phpmyadmin.net/home_page/version.json');
                } catch (Throwable) {
                    return null;
                }

                if (! $response->successful()) {
                    return null;
                }

                $version = $response->json('version');

                return is_string($version) && preg_match('/^\d+\.\d+\.\d+$/', $version) ? $version : null;
            },
        );
    }

    /**
     * A table row for phpMyAdmin when a newer release exists, so it can be
     * updated next to the apt packages.
     *
     * @return list<array{name: string, source: string, new: string, current: string}>
     */
    public function phpMyAdminUpdate(): array
    {
        $current = $this->phpMyAdminVersion();
        $latest = $this->latestPhpMyAdminVersion();

        if ($current === null || $latest === null || version_compare($latest, $current, '<=')) {
            return [];
        }

        return [[
            'name' => 'phpmyadmin',
            'source' => 'tarball',
            'current' => $current,
            'new' => $latest,
        ]];
    }

    /**
     * Installed PHP series (e.g. ["7.4", "8.4"]) reported by the agent.
     * Falls back to scanning /etc/php on the local CLI when the agent is absent.
     *
     * @return list<string>
     */
    public function phpVersions(): array
    {
        $versions = [];

        if ($this->agentAvailable() && $this->canRunCommands()) {
            $result = $this->runAgent('php-versions');

            if ($result['ok']) {
                $versions = $this->parsePhpVersions($result['output']);
            }
        }

        if ($versions === [] && is_dir('/etc/php')) {
            $versions = $this->parsePhpVersions(implode("\n", scandir('/etc/php') ?: []));
        }

        $current = $this->currentPhpSeries();

        if ($current !== null && ! in_array($current, $versions, true)) {
            $versions[] = $current;
            sort($versions, SORT_NATURAL);
        }

        return array_values($versions);
    }

    /**
     * Install a PHP series with common extensions via the agent.
     *
     * @return array{ok: bool, exit_code: ?int, output: string}
     */
    public function installPhp(string $version): array
    {
        $series = $this->normalizePhpSeries($version);

        if ($series === null) {
            return ['ok' => false, 'exit_code' => null, 'output' => "Invalid PHP version: {$version}"];
        }

        if (! $this->agentAvailable()) {
            return [
                'ok' => false,
                'exit_code' => null,
                'output' => 'The '.$this->agent().' agent is not installed on this server (see deploy/panel-upgrade in the repo).',
            ];
        }

        $result = $this->runAgent('php-install '.escapeshellarg($series));

        if ($result['ok']) {
            $this->checkIndex();
            $this->checkPhpAvailability();
        }

        return $result;
    }

    public function isAllowedPhpSeries(string $version): bool
    {
        return (bool) preg_match('/^[0-9]+\.[0-9]+$/', $version);
    }

    /**
     * Turn user input like "7.4", "php8.6", "PHP 8.6" or "8.6.1" into the
     * series "7.4" or "8.6", or null when it is not a PHP series.
     */
    public function normalizePhpSeries(string $version): ?string
    {
        $value = strtolower(trim($version));

        if (preg_match('/^(?:php\s*-?\s*)?([0-9]+\.[0-9]+)(?:\.[0-9]+)*$/', $value, $matches)
            && $this->isAllowedPhpSeries($matches[1])) {
            return $matches[1];
        }

        return null;
    }

    /**
     * PHP series the apt repositories currently carry. Null when the CLI check
     * has not cached a list yet, so the panel does not reject valid input.
     *
     * @return list<string>|null
     */
    public function availablePhpSeries(): ?array
    {
        $cached = Cache::get(self::PHP_AVAILABLE_CACHE_KEY);

        return is_array($cached) ? array_values($cached) : null;
    }

    /**
     * Whether the apt repositories can install that PHP series. Null means the
     * availability list is not cached yet (unknown, so allow the attempt).
     */
    public function phpSeriesAvailable(string $version): ?bool
    {
        $available = $this->availablePhpSeries();

        return $available === null ? null : in_array($version, $available, true);
    }

    /**
     * Ask the agent which PHP series apt can install and cache the answer.
     * Must run on the CLI (scheduler or tests).
     *
     * @return list<string>
     */
    public function checkPhpAvailability(): array
    {
        if (! $this->agentAvailable()) {
            return $this->availablePhpSeries() ?? [];
        }

        $result = $this->runAgent('php-available');

        if (! $result['ok']) {
            return $this->availablePhpSeries() ?? [];
        }

        $series = array_values(array_filter(
            $this->parsePhpVersions($result['output']),
        ));

        Cache::put(self::PHP_AVAILABLE_CACHE_KEY, $series, now()->addMinutes(20));

        return $series;
    }

    public function currentPhpSeries(): ?string
    {
        $version = PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION;

        return $this->isAllowedPhpSeries($version) ? $version : null;
    }

    /**
     * @return list<string>
     */
    public function parsePhpVersions(string $raw): array
    {
        $versions = [];

        foreach (preg_split('/\r?\n/', $raw) ?: [] as $line) {
            $line = trim((string) $line);

            if ($this->isAllowedPhpSeries($line)) {
                $versions[] = $line;
            }
        }

        $versions = array_values(array_unique($versions));
        sort($versions, SORT_NATURAL);

        return $versions;
    }

    /**
     * Whether the restricted root agent is installed on this server.
     */
    public function agentAvailable(): bool
    {
        return is_executable($this->agent());
    }

    /**
     * exec()/shell_exec() are disabled under PHP-FPM on purpose; only the CLI
     * scheduler may run the agent.
     */
    public function canRunCommands(): bool
    {
        return function_exists('exec');
    }

    private function agent(): string
    {
        return $this->setting('panel.upgrade_agent', self::AGENT);
    }

    /**
     * Read a panel setting without assuming a booted application, so the
     * service also works from a plain PHPUnit test.
     */
    private function setting(string $key, string $default): string
    {
        $app = Container::getInstance();

        if (! $app->bound('config')) {
            return $default;
        }

        return (string) $app->make('config')->get($key, $default);
    }

    /**
     * @return list<array{name: string, source: string, new: string, current: string}>
     */
    public function parseUpgradable(string $raw): array
    {
        $packages = [];

        foreach (preg_split('/\r?\n/', $raw) as $line) {
            // apt changed its output between versions:
            //   base-files/noble-updates,noble-security,now 12ubuntu4.6 amd64 [upgradable from: 12ubuntu4.5]
            //   clamav-base/noble-security 1.5.5+dfsg-0ubuntu0.24.04.1 all [upgradable from: 1.5.4+dfsg-0ubuntu0.24.04.1]
            if (! preg_match('/^([^\/\s]+)\/(\S+)\s+(?:now\s+)?(\S+)\s+\S+\s+\[upgradable from: ([^\]]+)\]/', $line, $m)) {
                continue;
            }

            $packages[] = [
                'name' => $m[1],
                'source' => Str::before($m[2], ','),
                'new' => $m[3],
                'current' => $m[4],
            ];
        }

        return $packages;
    }

    /**
     * Process every requested upgrade through the agent, in order.
     * Called by the `updates:run` scheduler command on the CLI.
     */
    public function runRequested(): int
    {
        $pending = PackageUpdate::query()
            ->where('status', 'requested')
            ->orderBy('id')
            ->get();

        foreach ($pending as $update) {
            $update->update(['status' => 'running']);

            $result = $update->package === self::SYSTEM_PACKAGE
                ? $this->systemUpgrade()
                : $this->upgrade($update->package);

            $update->update([
                'status' => $result['ok'] ? 'success' : 'failed',
                'exit_code' => $result['exit_code'],
                'output' => $result['output'],
            ]);

            app(ActivityLogger::class)->log(
                'update.run',
                $this->updateRunDescription((string) $update->package, $result['ok']),
                [
                    'package' => $update->package,
                    'ok' => $result['ok'],
                    'exit_code' => $result['exit_code'],
                ],
                subject: $update,
            );
        }

        return $pending->count();
    }

    private function upgradeLabel(string $package): string
    {
        return $package === self::SYSTEM_PACKAGE ? 'every system package' : $package;
    }

    private function updateRunDescription(string $package, bool $successful): string
    {
        if (preg_match('/^php-uninstall-([0-9]+\.[0-9]+)$/', $package, $matches)) {
            return ($successful ? 'Uninstalled PHP ' : 'Failed to uninstall PHP ').$matches[1];
        }

        return ($successful ? 'Upgraded ' : 'Failed to upgrade ').$this->upgradeLabel($package);
    }

    private function phpUninstallRefusal(string $version): ?string
    {
        if ($version === $this->currentPhpSeries()) {
            return 'current';
        }

        if (Domain::query()
            ->whereIn('type', [Domain::TYPE_LARAVEL, Domain::TYPE_PHP])
            ->where('php_version', $version)
            ->exists()) {
            return 'in_use';
        }

        if (! in_array($version, $this->phpVersions(), true)) {
            return 'not_installed';
        }

        return null;
    }

    private function phpUninstallRefusalMessage(string $version, string $reason): string
    {
        return match ($reason) {
            'current' => "Cannot uninstall PHP {$version}: it is running the panel.",
            'in_use' => "Cannot uninstall PHP {$version}: a Laravel or PHP domain is configured to use it.",
            default => "Cannot uninstall PHP {$version}: it is not installed.",
        };
    }

    /**
     * @return array{ok: bool, exit_code: ?int, output: string}
     */
    private function runAgent(string $arguments): array
    {
        if (! $this->canRunCommands()) {
            return [
                'ok' => false,
                'exit_code' => null,
                'output' => 'Command execution is disabled in this PHP process (web request). Run updates:check/updates:run on the CLI instead.',
            ];
        }

        $lines = [];
        $code = 0;

        exec(sprintf(
            'sudo -n %s %s 2>&1',
            escapeshellarg($this->agent()),
            $arguments,
        ), $lines, $code);

        $output = implode("\n", $lines);

        if (strlen($output) > 8000) {
            $output = "... (truncated)\n".substr($output, -8000);
        }

        return ['ok' => $code === 0, 'exit_code' => $code, 'output' => $output];
    }
}
