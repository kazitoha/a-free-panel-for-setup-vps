<?php

namespace App\Filament\Pages;

use App\Services\ActivityLogger;
use App\Services\DatabaseManager;
use App\Services\LocalBackupManager;
use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Throwable;
use UnitEnum;

class ManageDatabases extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCircleStack;

    protected static string|UnitEnum|null $navigationGroup = 'Server';

    protected static ?string $navigationLabel = 'Databases';

    protected static ?string $title = 'Databases';

    protected static ?string $slug = 'databases';

    protected static ?int $navigationSort = 0;

    protected string $view = 'filament.pages.manage-databases';

    /**
     * @var array{name: string, charset: string}
     */
    public array $newDatabase = ['name' => '', 'charset' => 'utf8mb4'];

    /**
     * @var array{username: string, password: string}
     */
    public array $newUser = ['username' => '', 'password' => ''];

    /**
     * @var array{user: string, database: string, privilege: string}
     */
    public array $grantForm = ['user' => '', 'database' => '', 'privilege' => 'ALL PRIVILEGES'];

    public ?string $passwordUser = null;

    public string $newPassword = '';

    public ?string $selectedUser = null;

    /**
     * @var array{label: string, user: string, password: string, database: ?string}|null
     */
    public ?array $credentials = null;

    public static function canAccess(): bool
    {
        return auth()->user()?->isAdmin() ?? false;
    }

    public function available(): bool
    {
        return app(DatabaseManager::class)->available();
    }

    public function phpMyAdminUrl(): string
    {
        $url = (string) config('panel.phpmyadmin_url', '/phpmyadmin/');

        return str_starts_with($url, 'http') ? $url : url($url);
    }

    /**
     * @return list<array{name: string, charset: string, collation: string, tables: int, bytes: int, protected: bool}>
     */
    public function databases(): array
    {
        return app(DatabaseManager::class)->databases();
    }

    /**
     * @return list<array{name: string, hosts: list<string>, protected: bool, grants: list<string>}>
     */
    public function users(): array
    {
        return app(DatabaseManager::class)->users();
    }

    /**
     * @return list<string>
     */
    public function grantsFor(string $username): array
    {
        return app(DatabaseManager::class)->grants($username);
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

    public function createUser(): void
    {
        $manager = app(DatabaseManager::class);

        try {
            $username = $manager->validateUsername((string) ($this->newUser['username'] ?? ''));
            $password = trim((string) ($this->newUser['password'] ?? ''));

            if ($password === '') {
                $password = $this->generatePassword();
            }

            $manager->createUser($username, $password);

            app(ActivityLogger::class)->log('database.user.create', "Created MySQL user {$username}", ['user' => $username]);

            $this->credentials = [
                'label' => 'MySQL user created',
                'user' => $username,
                'password' => $password,
                'database' => null,
            ];
            $this->newUser = ['username' => '', 'password' => ''];

            Notification::make()->title("MySQL user {$username} created")->body('The password is shown once below the forms.')->success()->send();
        } catch (Throwable $exception) {
            Notification::make()->title('Could not create the MySQL user')->body($exception->getMessage())->danger()->send();
        }
    }

    public function startPassword(string $username): void
    {
        $this->passwordUser = $username;
        $this->newPassword = '';
    }

    public function cancelPassword(): void
    {
        $this->passwordUser = null;
        $this->newPassword = '';
    }

    public function changePassword(): void
    {
        if ($this->passwordUser === null) {
            return;
        }

        try {
            $password = trim($this->newPassword) !== '' ? trim($this->newPassword) : $this->generatePassword();
            app(DatabaseManager::class)->setPassword($this->passwordUser, $password);

            app(ActivityLogger::class)->log('database.user.password', "Changed password for MySQL user {$this->passwordUser}", ['user' => $this->passwordUser]);

            $this->credentials = [
                'label' => 'Password changed for '.$this->passwordUser,
                'user' => $this->passwordUser,
                'password' => $password,
                'database' => null,
            ];

            Notification::make()->title('MySQL password updated')->body('The new password is shown once below the forms.')->success()->send();
            $this->cancelPassword();
        } catch (Throwable $exception) {
            Notification::make()->title('Could not change the password')->body($exception->getMessage())->danger()->send();
        }
    }

    public function grant(): void
    {
        try {
            $user = (string) ($this->grantForm['user'] ?? '');
            $database = (string) ($this->grantForm['database'] ?? '');
            $privilege = (string) ($this->grantForm['privilege'] ?? 'ALL PRIVILEGES');

            app(DatabaseManager::class)->grantPrivileges($user, $database, [$privilege]);

            app(ActivityLogger::class)->log('database.grant', "Granted {$privilege} on {$database} to {$user}", [
                'user' => $user,
                'database' => $database,
                'privilege' => $privilege,
            ]);

            Notification::make()->title('Privileges granted')->body("{$user} can now use {$database} ({$privilege}).")->success()->send();
            $this->selectedUser = $user;
        } catch (Throwable $exception) {
            Notification::make()->title('Could not grant privileges')->body($exception->getMessage())->danger()->send();
        }
    }

    public function revokeAll(string $username): void
    {
        try {
            app(DatabaseManager::class)->revokeAll($username);
            app(ActivityLogger::class)->log('database.revoke', "Revoked all privileges from {$username}", ['user' => $username]);

            Notification::make()->title('Privileges revoked')->body("All privileges were removed from {$username}.")->success()->send();
            $this->selectedUser = $username;
        } catch (Throwable $exception) {
            Notification::make()->title('Could not revoke privileges')->body($exception->getMessage())->danger()->send();
        }
    }

    public function dropUser(string $username): void
    {
        try {
            app(DatabaseManager::class)->dropUser($username);
            app(ActivityLogger::class)->log('database.user.drop', "Dropped MySQL user {$username}", ['user' => $username]);

            if ($this->selectedUser === $username) {
                $this->selectedUser = null;
            }

            if ($this->passwordUser === $username) {
                $this->cancelPassword();
            }

            Notification::make()->title("MySQL user {$username} dropped")->success()->send();
        } catch (Throwable $exception) {
            Notification::make()->title('Could not drop the MySQL user')->body($exception->getMessage())->danger()->send();
        }
    }

    public function dismissCredentials(): void
    {
        $this->credentials = null;
    }

    private function generatePassword(): string
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';
        $password = '';

        for ($i = 0; $i < 20; $i++) {
            $password .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        return $password;
    }
}
