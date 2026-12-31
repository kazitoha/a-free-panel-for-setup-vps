<?php

namespace App\Filament\Pages;

use App\Filament\Pages\Concerns\InteractsWithPanelTabs;
use App\Services\Support\ActivityLogger;
use App\Services\Support\CacheManager;
use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Throwable;
use UnitEnum;

class ManageCache extends Page
{
    use InteractsWithPanelTabs;

    private const TABS = ['status', 'actions'];

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCommandLine;

    protected static string|UnitEnum|null $navigationGroup = 'Maintenance';

    protected static ?string $navigationLabel = 'Cache';

    protected static ?string $title = 'Cache & optimization';

    protected static ?string $slug = 'cache';

    protected static ?int $navigationSort = 5;

    protected string $view = 'filament.pages.manage-cache';

    /**
     * @var array<string, mixed>
     */
    public array $summary = [];

    public function mount(CacheManager $cache): void
    {
        $this->initializePanelTab('status');
        $this->summary = $cache->summary();
    }

    public static function canAccess(): bool
    {
        return auth()->user()?->isAdmin() ?? false;
    }

    public function refreshStatus(CacheManager $cache): void
    {
        $this->summary = $cache->summary();
    }

    public function clearApplicationCache(CacheManager $cache): void
    {
        $this->run($cache, 'clearApplicationCache', 'Application cache cleared', 'cache.clear.app');
    }

    public function clearViews(CacheManager $cache): void
    {
        $this->run($cache, 'clearViews', 'Compiled views cleared', 'cache.clear.views');
    }

    public function clearConfig(CacheManager $cache): void
    {
        $this->run($cache, 'clearConfig', 'Config cache cleared', 'cache.clear.config');
    }

    public function clearRoutes(CacheManager $cache): void
    {
        $this->run($cache, 'clearRoutes', 'Route cache cleared', 'cache.clear.routes');
    }

    public function clearAll(CacheManager $cache): void
    {
        $this->run($cache, 'clearAll', 'All panel caches cleared', 'cache.clear.all');
    }

    public function optimize(CacheManager $cache): void
    {
        $this->run($cache, 'optimize', 'Config, routes and views cached', 'cache.optimize');
    }

    public function resetOpcache(CacheManager $cache): void
    {
        try {
            if ($cache->resetOpcache()) {
                app(ActivityLogger::class)->log('cache.opcache', 'Reset PHP OPcache');
                Notification::make()->title('OPcache reset')->success()->send();
            } else {
                Notification::make()->title('OPcache is not enabled')->warning()->send();
            }

            $this->refreshStatus($cache);
        } catch (Throwable $exception) {
            Notification::make()->title('Could not reset OPcache')->body($exception->getMessage())->danger()->send();
        }
    }

    private function run(CacheManager $cache, string $method, string $title, string $event): void
    {
        try {
            $cache->{$method}();
            app(ActivityLogger::class)->log($event, $title);
            Notification::make()->title($title)->success()->send();
        } catch (Throwable $exception) {
            Notification::make()->title('Action failed')->body($exception->getMessage())->danger()->send();
        }

        $this->refreshStatus($cache);
    }
}
