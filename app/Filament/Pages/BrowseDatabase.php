<?php

namespace App\Filament\Pages;

use App\Services\DatabaseInspector;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use UnitEnum;

class BrowseDatabase extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTableCells;

    protected static string|UnitEnum|null $navigationGroup = 'Server';

    protected static ?string $navigationLabel = 'SQL browser';

    protected static ?string $title = 'SQL browser';

    protected static ?string $slug = 'database/browse';

    protected static ?int $navigationSort = 4;

    protected string $view = 'filament.pages.browse-database';

    public ?string $database = null;

    public ?string $tableName = null;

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

    public function content(Schema $schema): Schema
    {
        $inspector = app(DatabaseInspector::class);

        if (! $inspector->supported()) {
            return $schema->components([
                Callout::make('Read-only database access is not configured')
                    ->description('Add DB_READONLY_USERNAME and DB_READONLY_PASSWORD to .env on the server (a MySQL user with SELECT, SHOW VIEW and PROCESS). Without them the panel cannot browse MySQL.')
                    ->warning(),
            ]);
        }

        return $schema->components([
            Section::make($this->sectionTitle())
                ->description($this->sectionDescription())
                ->schema([
                    EmbeddedTable::make(),
                ]),
        ]);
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
                ->visible(fn (): bool => $this->database !== null)
                ->action('back'),
        ];
    }

    private function databasesTable(Table $table, DatabaseInspector $inspector): Table
    {
        return $table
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
}
