<?php

namespace App\Filament\Pages;

use App\Filament\Pages\Concerns\InteractsWithPanelTabs;
use App\Models\BackupRestore;
use App\Models\GoogleDriveBackup;
use App\Models\LocalBackup;
use App\Services\Alerting\AlertService;
use App\Services\Backups\BackupRestoreManager;
use App\Services\Backups\BackupVerifier;
use App\Services\Backups\GoogleDrive;
use App\Services\Backups\GoogleDriveBackupRunner;
use App\Services\Backups\LocalBackupManager;
use App\Services\Backups\OffsiteBackupManager;
use App\Services\Databases\DatabaseManager;
use App\Services\Support\ActivityLogger;
use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;
use UnitEnum;

class ManageBackups extends Page
{
    use InteractsWithPanelTabs;

    private const TABS = ['local', 'google'];

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArchiveBox;

    protected static string|UnitEnum|null $navigationGroup = 'Maintenance';

    protected static ?string $navigationLabel = 'Backups';

    protected static ?string $title = 'Database backups';

    protected static ?string $slug = 'backups';

    protected static ?int $navigationSort = 1;

    protected string $view = 'filament.pages.manage-backups';

    public bool $dailyBackupsEnabled = false;

    public bool $googleConfigured = false;

    public bool $googleServiceAccount = false;

    public bool $googleConnected = false;

    public ?string $googleEmail = null;

    public int $retentionDays = 30;

    public string $localDatabase = '';

    public string $localDirectory = '';

    public bool $offsiteConfigured = false;

    public string $offsiteBucket = '';

    public string $offsiteEndpoint = '';

    public function mount(GoogleDrive $googleDrive): void
    {
        $this->initializePanelTab('local');
        $this->dailyBackupsEnabled = $googleDrive->scheduledBackupsEnabled();
        $this->googleConfigured = $googleDrive->isConfigured();
        $this->googleServiceAccount = $googleDrive->usesServiceAccount();
        $this->googleConnected = $googleDrive->isConnected();
        $this->googleEmail = $googleDrive->connectedEmail();
        $this->retentionDays = (int) config('services.google_drive.retention_days', 30);
        $offsite = app(OffsiteBackupManager::class);
        $this->offsiteConfigured = $offsite->configured();
        $this->offsiteBucket = (string) config('panel.offsite_backup.bucket', '');
        $this->offsiteEndpoint = (string) config('panel.offsite_backup.endpoint', '');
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

    /**
     * @return Collection<int, LocalBackup>
     */
    public function recentLocalBackups(): Collection
    {
        return LocalBackup::query()
            ->latest('id')
            ->limit(25)
            ->get();
    }

    /**
     * @return list<string>
     */
    public function databaseTargets(): array
    {
        $manager = app(DatabaseManager::class);

        if ($manager->available()) {
            try {
                return array_values(array_map(
                    fn (array $database): string => $database['name'],
                    $manager->databases(),
                ));
            } catch (Throwable) {
                // Fall through to the read-only inspector.
            }
        }

        $default = basename((string) DB::connection()->getDatabaseName());

        return $default !== '' && $default !== ':memory:' ? [$default] : [];
    }

    /**
     * @return list<string>
     */
    public function directoryTargets(): array
    {
        $directories = [];

        foreach ((array) config('panel.domain_roots', ['/var/www']) as $root) {
            $root = rtrim((string) $root, '/');

            if ($root === '' || ! is_dir($root)) {
                continue;
            }

            foreach (scandir($root) ?: [] as $entry) {
                if ($entry === '.' || $entry === '..' || str_starts_with($entry, '.')) {
                    continue;
                }

                $path = $root.'/'.$entry;

                if (is_dir($path) && ! is_link($path)) {
                    $directories[] = $path;
                }
            }
        }

        $directories[] = base_path();
        $directories = array_values(array_unique($directories));
        sort($directories);

        return $directories;
    }

    public function requestLocalDatabaseBackup(LocalBackupManager $backups): void
    {
        $database = trim($this->localDatabase);

        if ($database === '') {
            Notification::make()->title('Choose a database first')->warning()->send();

            return;
        }

        try {
            $backups->requestDatabase($database, auth()->user()?->email ?? 'Admin');
            $this->localDatabase = '';

            Notification::make()
                ->title('Local database backup queued')
                ->body('The server scheduler will create the backup within a minute.')
                ->success()
                ->send();
        } catch (Throwable $exception) {
            Notification::make()->title('Could not queue the backup')->body($exception->getMessage())->danger()->send();
        }
    }

    public function requestLocalFileBackup(LocalBackupManager $backups): void
    {
        $directory = trim($this->localDirectory);

        if ($directory === '') {
            Notification::make()->title('Choose a directory first')->warning()->send();

            return;
        }

        try {
            $backups->requestFiles($directory, auth()->user()?->email ?? 'Admin');
            $this->localDirectory = '';

            Notification::make()
                ->title('Local file backup queued')
                ->body('The server scheduler will archive the directory within a minute.')
                ->success()
                ->send();
        } catch (Throwable $exception) {
            Notification::make()->title('Could not queue the backup')->body($exception->getMessage())->danger()->send();
        }
    }

    /**
     * @return Collection<int, BackupRestore>
     */
    public function recentRestores(): Collection
    {
        return BackupRestore::query()->latest('id')->limit(10)->get();
    }

    public function restoreLocalBackup(int $id, BackupRestoreManager $restores): void
    {
        $backup = LocalBackup::query()->find($id);

        if ($backup === null) {
            return;
        }

        try {
            $restores->request($backup, (string) (auth()->user()?->email ?? 'Admin'));

            Notification::make()
                ->title('Restore queued')
                ->body('The scheduler creates a pre-restore safety backup and then restores this backup within a minute.')
                ->success()
                ->send();

            $this->dispatch('$refresh');
        } catch (Throwable $exception) {
            Notification::make()->title('Could not queue the restore')->body($exception->getMessage())->danger()->send();
        }
    }

    public function deleteLocalBackup(int $id, LocalBackupManager $backups): void
    {
        $backup = LocalBackup::query()->find($id);

        if ($backup === null) {
            return;
        }

        try {
            $backups->delete($backup);
            Notification::make()->title('Local backup deleted')->success()->send();
        } catch (Throwable $exception) {
            Notification::make()->title('Could not delete the backup')->body($exception->getMessage())->danger()->send();
        }
    }

    public function uploadLocalBackup(int $id, OffsiteBackupManager $offsite): void
    {
        $backup = LocalBackup::query()->find($id);

        if ($backup === null) {
            return;
        }

        try {
            $offsite->upload($backup);
            Notification::make()->title('Encrypted offsite copy uploaded')->body($backup->file_name.' is stored in '.config('panel.offsite_backup.bucket').'.')->success()->send();
        } catch (Throwable $exception) {
            Notification::make()->title('Offsite upload failed')->body($exception->getMessage())->danger()->send();
        }

        $this->dispatch('$refresh');
    }

    public function runOffsiteDrill(OffsiteBackupManager $offsite): void
    {
        $result = $offsite->runDrill();

        $notification = Notification::make()
            ->title($result['ok'] ? 'Restore drill passed' : 'Restore drill failed')
            ->body($result['message']);

        $result['ok'] ? $notification->success() : $notification->danger();
        $notification->send();

        $this->dispatch('$refresh');
    }

    public function verifyBackup(
        int $id,
        BackupVerifier $verifier,
        AlertService $alerts,
        ActivityLogger $activity,
    ): void {
        $backup = GoogleDriveBackup::query()->find($id);

        if ($backup === null) {
            return;
        }

        if ($backup->status !== 'success' || blank($backup->drive_file_id)) {
            Notification::make()
                ->title('Nothing to verify yet')
                ->body('The backup must finish uploading to Google Drive first.')
                ->warning()
                ->send();

            return;
        }

        $result = $verifier->verify($backup);
        $database = (string) ($backup->database_name ?? 'database');

        $activity->log(
            'backup.verify',
            'Verified the '.$database.' backup: '.($result['ok'] ? 'passed' : 'failed'),
            ['backup_id' => $backup->getKey(), 'ok' => $result['ok']],
            subject: $backup,
        );

        if ($result['ok']) {
            $alerts->resolve(
                key: 'backup:verify:'.$database,
                title: 'Backup verified: '.$database,
                body: $result['message'],
            );
        } else {
            $alerts->raise(
                key: 'backup:verify:'.$database,
                type: 'backup',
                severity: 'critical',
                title: 'Backup verification failed: '.$database,
                body: $result['message'].' The stored backup may not be restorable.',
            );
        }

        $notification = Notification::make()
            ->title($result['ok'] ? 'Backup verified' : 'Backup verification failed')
            ->body($result['message']);

        $result['ok'] ? $notification->success() : $notification->danger();

        $notification->send();

        $this->dispatch('$refresh');
    }
}
