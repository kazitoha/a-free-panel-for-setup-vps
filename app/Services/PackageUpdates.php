<?php

namespace App\Services;

use App\Models\PackageUpdate;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class PackageUpdates
{
    private const AGENT = '/usr/local/bin/panel-upgrade';

    private const CACHE_KEY = 'package.upgradable';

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

        if (! $this->agentAvailable()) {
            return [
                'ok' => false,
                'exit_code' => null,
                'output' => 'The '.self::AGENT.' agent is not installed on this server (see deploy/panel-upgrade in the repo).',
            ];
        }

        return $this->runAgent('upgrade '.escapeshellarg($package));
    }

    /**
     * Whether the restricted root agent is installed on this server.
     */
    public function agentAvailable(): bool
    {
        return is_executable(self::AGENT);
    }

    /**
     * @return list<array{name: string, source: string, new: string, current: string}>
     */
    public function parseUpgradable(string $raw): array
    {
        $packages = [];

        foreach (preg_split('/\r?\n/', $raw) as $line) {
            // e.g. base-files/noble-updates,noble-security,now 12ubuntu4.6 amd64 [upgradable from: 12ubuntu4.5]
            if (! preg_match('/^([^\/\s]+)\/(\S+),now\s+(\S+)\s+\S+\s+\[upgradable from: ([^\]]+)\]/', $line, $m)) {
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

            $result = $this->upgrade($update->package);

            $update->update([
                'status' => $result['ok'] ? 'success' : 'failed',
                'exit_code' => $result['exit_code'],
                'output' => $result['output'],
            ]);
        }

        return $pending->count();
    }

    /**
     * @return array{ok: bool, exit_code: ?int, output: string}
     */
    private function runAgent(string $arguments): array
    {
        $lines = [];
        $code = 0;

        exec(sprintf(
            'sudo -n %s %s 2>&1',
            escapeshellarg(self::AGENT),
            $arguments,
        ), $lines, $code);

        $output = implode("\n", $lines);

        if (strlen($output) > 8000) {
            $output = "... (truncated)\n".substr($output, -8000);
        }

        return ['ok' => $code === 0, 'exit_code' => $code, 'output' => $output];
    }
}
