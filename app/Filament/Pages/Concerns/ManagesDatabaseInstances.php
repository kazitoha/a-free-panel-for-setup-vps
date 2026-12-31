<?php

namespace App\Filament\Pages\Concerns;

use App\Services\Backups\LocalBackupManager;
use App\Services\Databases\DatabaseManager;
use App\Services\Support\ActivityLogger;
use Filament\Notifications\Notification;
use Throwable;

/**
 * Database create/backup/drop actions for the Databases page.
 */
trait ManagesDatabaseInstances
{
    /**
     * @var array{name: string, charset: string}
     */
    public array $newDatabase = ['name' => '', 'charset' => 'utf8mb4'];

    /**
     * @return list<array{name: string, charset: string, collation: string, tables: int, bytes: int, protected: bool}>
     */
    public function databases(): array
    {
        return app(DatabaseManager::class)->databases();
    }

    public function humanSize(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $index = 0;
        $value = (float) $bytes;

        while ($value >= 1024 && $index < count($units) - 1) {
            $value /= 1024;
            $index++;
        }

        return $index === 0 ? $bytes.' B' : number_format($value, 1).' '.$units[$index];
    }

    public function createDatabase(): void
    {
        $this->ensureAdmin();
        $manager = app(DatabaseManager::class);

        try {
            $name = $manager->validateIdentifier((string) ($this->newDatabase['name'] ?? ''), 64, 'database');
            $charset = (string) ($this->newDatabase['charset'] ?? 'utf8mb4');

            if (! array_key_exists($charset, DatabaseManager::COLLATIONS)) {
                throw new \RuntimeException('Unsupported character set.');
            }

            $manager->createDatabase($name, $charset);

            app(ActivityLogger::class)->log('database.create', "Created database {$name}", ['database' => $name, 'charset' => $charset]);

            Notification::make()->title("Database {$name} created")->success()->send();
            $this->newDatabase['name'] = '';
        } catch (Throwable $exception) {
            Notification::make()->title('Could not create the database')->body($exception->getMessage())->danger()->send();
        }
    }

    public function backupDatabase(string $name, LocalBackupManager $backups): void
    {
        $this->ensureAdmin();

        try {
            $backups->requestDatabase($name, (string) (auth()->user()?->email ?? 'Admin'));

            Notification::make()
                ->title("Backup queued for {$name}")
                ->body('The scheduler writes a local backup within a minute. See Backups for download and restore.')
                ->success()
                ->send();
        } catch (Throwable $exception) {
            Notification::make()->title('Could not queue the backup')->body($exception->getMessage())->danger()->send();
        }
    }

    public function dropDatabase(string $name): void
    {
        $this->ensureAdmin();

        try {
            app(DatabaseManager::class)->dropDatabase($name);
            app(ActivityLogger::class)->log('database.drop', "Dropped database {$name}", ['database' => $name]);

            if ($this->grantForm['database'] === $name) {
                $this->grantForm['database'] = '';
            }

            Notification::make()->title("Database {$name} dropped")->success()->send();
        } catch (Throwable $exception) {
            Notification::make()->title('Could not drop the database')->body($exception->getMessage())->danger()->send();
        }
    }
}
