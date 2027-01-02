<?php

namespace App\Filament\Pages;

use App\Services\Databases\PostgresManager;
use App\Services\Support\ActivityLogger;
use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Str;
use Throwable;
use UnitEnum;

class PostgresDatabases extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCircleStack;

    protected static string|UnitEnum|null $navigationGroup = 'Server';

    protected static ?string $navigationLabel = 'PostgreSQL';

    protected static ?string $title = 'PostgreSQL';

    protected static ?string $slug = 'postgres';

    protected static ?int $navigationSort = 2;

    protected string $view = 'filament.pages.postgres';

    public string $databaseName = '';

    public string $databaseOwner = '';

    public string $userName = '';

    public string $userPassword = '';

    /**
     * @var array{grant_user: string, grant_database: string}
     */
    public array $grantForm = ['grant_user' => '', 'grant_database' => ''];

    /**
     * @var array{label: string, user: string, password: string}|null
     */
    public ?array $credentials = null;

    public ?string $error = null;

    public static function canAccess(): bool
    {
        return auth()->user()?->isAdmin() ?? false;
    }

    public function manager(): PostgresManager
    {
        return app(PostgresManager::class);
    }

    public function connected(): bool
    {
        return $this->manager()->connected();
    }

    /**
     * @return list<array{name: string, owner: string, bytes: int, protected: bool}>
     */
    public function databases(): array
    {
        return $this->manager()->databases();
    }

    /**
     * @return list<array{name: string, can_login: bool, protected: bool}>
     */
    public function users(): array
    {
        return $this->manager()->users();
    }

    public function humanBytes(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $value = (float) $bytes;
        $index = 0;

        while ($value >= 1024 && $index < count($units) - 1) {
            $value /= 1024;
            $index++;
        }

        return $index === 0 ? $bytes.' B' : number_format($value, 1).' '.$units[$index];
    }

    public function createDatabase(): void
    {
        $this->error = null;

        try {
            $this->manager()->createDatabase($this->databaseName, $this->databaseOwner ?: null);
            app(ActivityLogger::class)->log('postgres.database.create', "Created PostgreSQL database {$this->databaseName}", ['database' => $this->databaseName]);
            Notification::make()->title("PostgreSQL database {$this->databaseName} created")->success()->send();
            $this->databaseName = '';
        } catch (Throwable $exception) {
            $this->error = $exception->getMessage();
            Notification::make()->title('Could not create the database')->body($exception->getMessage())->danger()->send();
        }
    }

    public function dropDatabase(string $name): void
    {
        try {
            $this->manager()->dropDatabase($name);
            app(ActivityLogger::class)->log('postgres.database.drop', "Dropped PostgreSQL database {$name}", ['database' => $name]);
            Notification::make()->title("PostgreSQL database {$name} dropped")->success()->send();
        } catch (Throwable $exception) {
            Notification::make()->title('Could not drop the database')->body($exception->getMessage())->danger()->send();
        }
    }

    public function createUser(): void
    {
        $this->error = null;

        try {
            $password = trim($this->userPassword) !== '' ? trim($this->userPassword) : Str::password(20, symbols: false);
            $this->manager()->createUser($this->userName, $password);
            app(ActivityLogger::class)->log('postgres.user.create', "Created PostgreSQL role {$this->userName}", ['user' => $this->userName]);
            $this->credentials = ['label' => 'PostgreSQL role created', 'user' => $this->userName, 'password' => $password];
            $this->userName = '';
            $this->userPassword = '';
            Notification::make()->title('PostgreSQL role created')->body('The password is shown once above the tables.')->success()->send();
        } catch (Throwable $exception) {
            $this->error = $exception->getMessage();
            Notification::make()->title('Could not create the role')->body($exception->getMessage())->danger()->send();
        }
    }

    public function resetPassword(string $name): void
    {
        try {
            $password = Str::password(20, symbols: false);
            $this->manager()->setPassword($name, $password);
            app(ActivityLogger::class)->log('postgres.user.password', "Reset the PostgreSQL password for {$name}", ['user' => $name]);
            $this->credentials = ['label' => 'Password reset', 'user' => $name, 'password' => $password];
            Notification::make()->title('PostgreSQL password updated')->success()->send();
        } catch (Throwable $exception) {
            Notification::make()->title('Could not change the password')->body($exception->getMessage())->danger()->send();
        }
    }

    public function dropUser(string $name): void
    {
        try {
            $this->manager()->dropUser($name);
            app(ActivityLogger::class)->log('postgres.user.drop', "Dropped PostgreSQL role {$name}", ['user' => $name]);
            Notification::make()->title("PostgreSQL role {$name} dropped")->success()->send();
        } catch (Throwable $exception) {
            Notification::make()->title('Could not drop the role')->body($exception->getMessage())->danger()->send();
        }
    }

    public function grant(): void
    {
        try {
            $this->manager()->grantPrivileges($this->grantForm['grant_user'], $this->grantForm['grant_database']);
            app(ActivityLogger::class)->log('postgres.grant', "Granted PostgreSQL privileges on {$this->grantForm['grant_database']} to {$this->grantForm['grant_user']}", $this->grantForm);
            Notification::make()->title('Privileges granted')->success()->send();
        } catch (Throwable $exception) {
            Notification::make()->title('Could not grant privileges')->body($exception->getMessage())->danger()->send();
        }
    }

    public function dismissCredentials(): void
    {
        $this->credentials = null;
    }
}
