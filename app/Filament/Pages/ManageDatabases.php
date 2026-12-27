<?php

namespace App\Filament\Pages;

use App\Services\ActivityLogger;
use App\Services\DatabaseInspector;
use App\Services\DatabaseManager;
use App\Services\LocalBackupManager;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use Livewire\Attributes\Url;
use Throwable;
use UnitEnum;

class ManageDatabases extends Page implements HasTable
{
    use InteractsWithTable;

    /**
     * @var list<string>
     */
    private const TABS = ['manage', 'health', 'browse'];

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCircleStack;

    protected static string|UnitEnum|null $navigationGroup = 'Server';

    protected static ?string $navigationLabel = 'Databases';

    protected static ?string $title = 'Databases';

    protected static ?string $slug = 'databases';

    protected static ?int $navigationSort = 1;

    protected string $view = 'filament.pages.manage-databases';

    #[Url(as: 'tab')]
    public string $tab = 'manage';

    public ?string $database = null;

    public ?string $tableName = null;

    /**
     * @var list<array<string, mixed>>
     */
    public array $explainRows = [];

    public ?string $explainSql = null;

    public ?string $explainError = null;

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

    public function mount(): void
    {
        if (! in_array($this->tab, self::TABS, true)) {
            $this->tab = 'manage';
        }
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

    public function explainSlowQuery(int $index): void
    {
        $this->explainRows = [];
        $this->explainSql = null;
        $this->explainError = null;

        $query = app(DatabaseInspector::class)->slowQueries()[$index] ?? null;

        if ($query === null) {
            return;
        }

        $this->explainSql = (string) $query['sql_text'];

        try {
            $this->explainRows = app(DatabaseInspector::class)->explain((string) $query['sql_text']);
        } catch (Throwable $exception) {
            $this->explainError = $exception->getMessage();
        }
    }

    public function closeExplain(): void
    {
        $this->explainRows = [];
        $this->explainSql = null;
        $this->explainError = null;
    }

    public function setTab(string $tab): void
    {
        if (in_array($tab, self::TABS, true)) {
            $this->tab = $tab;
        }
    }

    public function table(Table $table): Table
    {
        $inspector = app(DatabaseInspector::class);

        if (! $inspector->supported()) {
            return $this->emptyTable($table);
        }

        return match (true) {
            $this->tableName !== null => $this->rowsTable($table, $inspector),
            $this->database !== null => $this->tablesTable($table, $inspector),
            default => $this->databasesTable($table, $inspector),
        };
    }

    public function openDatabase(string $database): void
    {
        if (! in_array($database, array_column(app(DatabaseInspector::class)->databases(), 'name'), true)) {
            return;
        }

        $this->database = $database;
        $this->tableName = null;

        $this->resetTable();
    }

    public function openTable(string $table): void
    {
        if (! in_array($table, array_column(app(DatabaseInspector::class)->tables((string) $this->database), 'name'), true)) {
            return;
        }

        $this->tableName = $table;

        $this->resetTable();
    }

    public function back(): void
    {
        if ($this->tableName !== null) {
            $this->tableName = null;
        } else {
            $this->database = null;
        }

        $this->resetTable();
    }

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('back')
                ->label(fn (): string => $this->tableName !== null ? 'Back to tables' : 'Back to databases')
                ->icon(Heroicon::OutlinedArrowLeft)
                ->color('gray')
                ->visible(fn (): bool => $this->tab === 'browse' && $this->database !== null)
                ->action('back'),
        ];
    }

    private function databasesTable(Table $table, DatabaseInspector $inspector): Table
    {
        return $table
            ->heading($this->sectionTitle())
            ->description($this->sectionDescription())
            ->records(fn (): array => $inspector->databases())
            ->columns([
                TextColumn::make('name')
                    ->label('Database')
                    ->weight(FontWeight::Medium),
                TextColumn::make('charset')
                    ->label('Charset')
                    ->badge()
                    ->color('gray'),
                TextColumn::make('tables')
                    ->label('Tables'),
                TextColumn::make('bytes')
                    ->label('Size')
                    ->state(fn (array $record): string => $inspector->size($record['bytes'])),
            ])
            ->actions([
                Action::make('open')
                    ->label('Open')
                    ->icon(Heroicon::OutlinedFolderOpen)
                    ->action(fn (array $record) => $this->openDatabase($record['name'])),
            ])
            ->paginated(false)
            ->emptyStateHeading('No databases')
            ->emptyStateDescription('The read-only user cannot see any database.')
            ->emptyStateIcon(Heroicon::OutlinedCircleStack);
    }

    private function tablesTable(Table $table, DatabaseInspector $inspector): Table
    {
        return $table
            ->heading($this->sectionTitle())
            ->description($this->sectionDescription())
            ->records(fn (): array => $inspector->tables((string) $this->database))
            ->columns([
                TextColumn::make('name')
                    ->label('Table')
                    ->weight(FontWeight::Medium),
                TextColumn::make('rows')
                    ->label('Rows (approx.)'),
                TextColumn::make('engine')
                    ->label('Engine')
                    ->badge()
                    ->color('gray'),
                TextColumn::make('bytes')
                    ->label('Size')
                    ->state(fn (array $record): string => $inspector->size($record['bytes'])),
                TextColumn::make('updated_at')
                    ->label('Updated')
                    ->placeholder('—'),
            ])
            ->actions([
                Action::make('browse')
                    ->label('Browse')
                    ->icon(Heroicon::OutlinedTableCells)
                    ->action(fn (array $record) => $this->openTable($record['name'])),
            ])
            ->paginated(false)
            ->emptyStateHeading('No tables')
            ->emptyStateDescription('This database has no tables.')
            ->emptyStateIcon(Heroicon::OutlinedTableCells);
    }

    private function rowsTable(Table $table, DatabaseInspector $inspector): Table
    {
        $columns = collect($inspector->columns((string) $this->database, (string) $this->tableName))
            ->take(12)
            ->map(fn (array $column): TextColumn => TextColumn::make($column['name'])
                ->label($column['name'])
                ->state(fn (array $record) => $record[$column['name']] ?? null)
                ->limit(60))
            ->values()
            ->all();

        return $table
            ->heading($this->sectionTitle())
            ->description($this->sectionDescription())
            ->records(fn (): array => $inspector->rows((string) $this->database, (string) $this->tableName))
            ->columns($columns)
            ->paginated(false)
            ->emptyStateHeading('No rows')
            ->emptyStateDescription('This table is empty.')
            ->emptyStateIcon(Heroicon::OutlinedTableCells);
    }

    private function emptyTable(Table $table): Table
    {
        return $table
            ->records(fn (): array => [])
            ->columns([
                TextColumn::make('name')->label('Name'),
            ])
            ->paginated(false)
            ->emptyStateHeading('Read-only access not configured')
            ->emptyStateIcon(Heroicon::OutlinedCircleStack);
    }

    private function sectionTitle(): string
    {
        return match (true) {
            $this->tableName !== null => "{$this->database}.{$this->tableName}",
            $this->database !== null => (string) $this->database,
            default => 'Databases',
        };
    }

    private function sectionDescription(): string
    {
        return match (true) {
            $this->tableName !== null => 'Read-only preview of the first 50 rows. Column identifiers are validated against information_schema before use.',
            $this->database !== null => 'Read-only list of tables. Row counts are approximate for InnoDB.',
            default => 'Read-only. Only databases the DB_READONLY user can see are listed.',
        };
    }

    private function ensureAdmin(): void
    {
        abort_unless(auth()->user()?->isAdmin() ?? false, 403);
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
