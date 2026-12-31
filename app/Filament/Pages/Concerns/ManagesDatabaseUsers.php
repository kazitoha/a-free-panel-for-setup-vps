<?php

namespace App\Filament\Pages\Concerns;

use App\Services\Databases\DatabaseManager;
use App\Services\Support\ActivityLogger;
use Filament\Notifications\Notification;
use Throwable;

/**
 * MySQL user, password and privilege management actions for the Databases page.
 */
trait ManagesDatabaseUsers
{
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

    public function createUser(): void
    {
        $this->ensureAdmin();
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
        $this->ensureAdmin();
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
        $this->ensureAdmin();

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
        $this->ensureAdmin();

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
        $this->ensureAdmin();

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
        $this->ensureAdmin();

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
