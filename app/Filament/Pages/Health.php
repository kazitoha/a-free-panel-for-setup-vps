<?php

namespace App\Filament\Pages;

use App\Services\Monitoring\DiskUsage;
use App\Services\Monitoring\ServerStats;
use App\Services\Support\ActivityLogger;
use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Artisan;
use Livewire\Attributes\Url;
use UnitEnum;

class Health extends Page
{
    /**
     * @var list<string>
     */
    private const TABS = ['overview', 'disk', 'services'];

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedHeart;

    protected static string|UnitEnum|null $navigationGroup = 'Monitoring';

    protected static ?string $navigationLabel = 'Health';

    protected static ?string $title = 'Server health';

    protected static ?string $slug = 'health';

    protected static ?int $navigationSort = 1;

    protected string $view = 'filament.pages.health';

    #[Url(as: 'tab')]
    public string $tab = 'overview';

    /**
     * @var array<string, mixed>
     */
    public array $snapshot = [];

    /**
     * @var array<string, mixed>
     */
    public array $stats = [];

    public int $logBytes = 0;

    public function mount(DiskUsage $disk, ServerStats $stats): void
    {
        $this->snapshot = $disk->snapshot();
        $this->stats = $stats->snapshot();
        $this->logBytes = $this->laravelLogSize();
    }

    public function setTab(string $tab): void
    {
        if (in_array($tab, self::TABS, true)) {
            $this->tab = $tab;
        }
    }

    public function requestScan(DiskUsage $disk): void
    {
        $disk->requestScan();

        Notification::make()
            ->title('Disk scan queued')
            ->body('The scheduler refreshes the snapshot within 5 minutes.')
            ->success()
            ->send();
    }

    public function refreshSnapshot(DiskUsage $disk, ServerStats $stats): void
    {
        $this->snapshot = $disk->snapshot();
        $this->stats = $stats->snapshot();
    }

    public function clearLog(): void
    {
        $this->authorizeAdmin();

        $path = storage_path('logs/laravel.log');

        if (is_file($path)) {
            file_put_contents($path, '');
        }

        $this->logCleanup('Truncated the Laravel log');

        $this->logBytes = $this->laravelLogSize();

        Notification::make()
            ->title('Laravel log cleared')
            ->success()
            ->send();
    }

    public function clearViews(): void
    {
        $this->authorizeAdmin();

        Artisan::call('view:clear');

        $this->logCleanup('Cleared the compiled views');

        Notification::make()
            ->title('Compiled views cleared')
            ->success()
            ->send();
    }

    public function clearCache(DiskUsage $disk): void
    {
        $this->authorizeAdmin();

        Artisan::call('cache:clear');
        $disk->requestScan();

        $this->logCleanup('Cleared the application cache');

        $this->snapshot = $disk->snapshot();

        Notification::make()
            ->title('Application cache cleared')
            ->body('A fresh disk scan has been queued.')
            ->success()
            ->send();
    }

    private function laravelLogSize(): int
    {
        $path = storage_path('logs/laravel.log');

        return is_file($path) ? (int) filesize($path) : 0;
    }

    private function authorizeAdmin(): void
    {
        abort_unless(auth()->user()?->isAdmin() ?? false, 403);
    }

    private function logCleanup(string $description): void
    {
        app(ActivityLogger::class)->log('health.cleanup', $description);
    }
}
