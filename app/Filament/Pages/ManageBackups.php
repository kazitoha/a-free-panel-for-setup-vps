<?php

namespace App\Filament\Pages;

use App\Models\GoogleDriveBackup;
use App\Services\ActivityLogger;
use App\Services\GoogleDrive;
use App\Services\GoogleDriveBackupRunner;
use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Collection;
use UnitEnum;

class ManageBackups extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArchiveBox;

    protected static string|UnitEnum|null $navigationGroup = 'Maintenance';

    protected static ?string $navigationLabel = 'Backups';

    protected static ?string $title = 'Database backups';

    protected static ?string $slug = 'backups';

    protected static ?int $navigationSort = 3;

    protected string $view = 'filament.pages.manage-backups';

    public bool $dailyBackupsEnabled = false;

    public bool $googleConfigured = false;

    public bool $googleServiceAccount = false;

    public bool $googleConnected = false;

    public ?string $googleEmail = null;

    public int $retentionDays = 30;

    public function mount(GoogleDrive $googleDrive): void
    {
        $this->dailyBackupsEnabled = $googleDrive->scheduledBackupsEnabled();
        $this->googleConfigured = $googleDrive->isConfigured();
        $this->googleServiceAccount = $googleDrive->usesServiceAccount();
        $this->googleConnected = $googleDrive->isConnected();
        $this->googleEmail = $googleDrive->connectedEmail();
        $this->retentionDays = (int) config('services.google_drive.retention_days', 30);
    }

    public static function canAccess(): bool
    {
        return auth()->user()?->isAdmin() ?? false;
    }

    public function saveSchedule(GoogleDrive $googleDrive): void
    {
        if (! $googleDrive->isConfigured() || ! $googleDrive->isConnected()) {
            Notification::make()
                ->title('Connect Google Drive first')
                ->warning()
                ->send();

            return;
        }

        $this->validate([
            'dailyBackupsEnabled' => ['required', 'boolean'],
        ]);

        $googleDrive->setScheduledBackupsEnabled($this->dailyBackupsEnabled);

        app(ActivityLogger::class)->log(
            'backup.schedule',
            $this->dailyBackupsEnabled ? 'Enabled the daily Google Drive backup' : 'Disabled the daily Google Drive backup',
            ['enabled' => $this->dailyBackupsEnabled],
        );

        Notification::make()
            ->title($this->dailyBackupsEnabled ? 'Daily backups enabled' : 'Daily backups disabled')
            ->success()
            ->send();
    }

    public function requestBackup(
        GoogleDrive $googleDrive,
        GoogleDriveBackupRunner $backups,
    ): void {
        if (! $googleDrive->isConfigured() || ! $googleDrive->isConnected()) {
            Notification::make()
                ->title('Connect Google Drive first')
                ->warning()
                ->send();

            return;
        }

        $backups->request(auth()->user()?->email ?? 'Admin');

        Notification::make()
            ->title('Database backups queued')
            ->body('The server scheduler will upload them to Google Drive shortly.')
            ->success()
            ->send();
    }

    /**
     * @return Collection<int, GoogleDriveBackup>
     */
    public function recentBackups(): Collection
    {
        return GoogleDriveBackup::query()
            ->latest('id')
            ->limit(20)
            ->get();
    }
}
