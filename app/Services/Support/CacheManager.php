<?php

namespace App\Services\Support;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Throwable;

class CacheManager
{
    /**
     * @return array<string, mixed>
     */
    public function summary(): array
    {
        $compiledViews = File::glob(storage_path('framework/views/*.php')) ?: [];

        return [
            'cache_store' => (string) config('cache.default'),
            'config_cached' => File::exists(base_path('bootstrap/cache/config.php')),
            'routes_cached' => count(File::glob(base_path('bootstrap/cache/routes-*.php')) ?: []) > 0,
            'events_cached' => File::exists(base_path('bootstrap/cache/events.php')),
            'compiled_views' => count($compiledViews),
            'opcache_enabled' => function_exists('opcache_get_status') && (bool) @opcache_get_status(false)['opcache_enabled'],
            'opcache_memory' => $this->opcacheMemory(),
        ];
    }

    public function clearApplicationCache(): void
    {
        try {
            Cache::flush();
        } catch (Throwable $exception) {
            throw new RuntimeException('Could not clear the application cache: '.$exception->getMessage(), 0, $exception);
        }
    }

    public function clearViews(): void
    {
        $this->call('view:clear');
    }

    public function clearConfig(): void
    {
        $this->call('config:clear');
    }

    public function clearRoutes(): void
    {
        $this->call('route:clear');
    }

    public function clearEvents(): void
    {
        $this->call('event:clear');
    }

    public function clearAll(): void
    {
        $this->clearApplicationCache();
        $this->clearViews();
        $this->clearConfig();
        $this->clearRoutes();
        $this->clearEvents();

        try {
            Artisan::call('filament:optimize-clear');
        } catch (Throwable) {
            // Filament may not expose the clear command in every version.
        }
    }

    public function optimize(): void
    {
        $this->call('config:cache');
        $this->call('route:cache');
        $this->call('view:cache');

        try {
            Artisan::call('filament:optimize');
        } catch (Throwable) {
            // Optional: assets already published during deploy.
        }
    }

    public function resetOpcache(): bool
    {
        if (! function_exists('opcache_reset') || ! (bool) @opcache_get_status(false)['opcache_enabled']) {
            return false;
        }

        return (bool) @opcache_reset();
    }

    /**
     * @return array{used_mb: float, free_mb: float, total_mb: float, hit_rate: ?float}|null
     */
    private function opcacheMemory(): ?array
    {
        if (! function_exists('opcache_get_status')) {
            return null;
        }

        $status = @opcache_get_status(false);

        if (! is_array($status) || ! ($status['opcache_enabled'] ?? false)) {
            return null;
        }

        $memory = $status['memory_usage'] ?? [];
        $stats = $status['opcache_statistics'] ?? [];
        $used = (int) ($memory['used_memory'] ?? 0);
        $free = (int) ($memory['free_memory'] ?? 0);
        $wasted = (int) ($memory['wasted_memory'] ?? 0);

        return [
            'used_mb' => round($used / 1048576, 1),
            'free_mb' => round($free / 1048576, 1),
            'total_mb' => round(($used + $free + $wasted) / 1048576, 1),
            'hit_rate' => isset($stats['opcache_hit_rate']) ? round((float) $stats['opcache_hit_rate'], 1) : null,
        ];
    }

    private function call(string $command): void
    {
        try {
            $exitCode = Artisan::call($command);
        } catch (Throwable $exception) {
            throw new RuntimeException("Could not run {$command}: ".$exception->getMessage(), 0, $exception);
        }

        if ($exitCode !== 0) {
            throw new RuntimeException("Could not run {$command}: ".trim(Artisan::output()));
        }
    }
}
