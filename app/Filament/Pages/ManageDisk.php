<?php

namespace App\Filament\Pages;

use App\Services\DiskUsage;
use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Artisan;
use UnitEnum;

class ManageDisk extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedServerStack;

    protected static string|UnitEnum|null $navigationGroup = 'Server';

    protected static ?string $navigationLabel = 'Disk';

    protected static ?string $title = 'Disk usage';

    protected static ?string $slug = 'disk';

    protected static ?int $navigationSort = 5;

    protected string $view = 'filament.pages.manage-disk';

    /**
     * @var array<string, mixed>
     */
    public array $snapshot = [];

    public int $logBytes = 0;

    public function mount(DiskUsage $disk): void
    {
        $this->snapshot = $disk->snapshot();
        $this->logBytes = $this->laravelLogSize();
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

    public function refreshSnapshot(DiskUsage $disk): void
    {
        $this->snapshot = $disk->snapshot();
    }

    public function clearLog(): void
    {
        $path = storage_path('logs/laravel.log');

        if (is_file($path)) {
            file_put_contents($path, '');
        }

        $this->logBytes = $this->laravelLogSize();

        Notification::make()
            ->title('Laravel log cleared')
            ->success()
            ->send();
    }

    public function clearViews(): void
    {
        Artisan::call('view:clear');

        Notification::make()
            ->title('Compiled views cleared')
            ->success()
            ->send();
    }

    public function clearCache(DiskUsage $disk): void
    {
        Artisan::call('cache:clear');
        $disk->requestScan();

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
}
