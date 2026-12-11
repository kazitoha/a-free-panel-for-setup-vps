<?php

namespace App\Filament\Pages;

use App\Services\DatabaseInspector;
use BackedEnum;
use Filament\Pages\Page;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\UnorderedList;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use UnitEnum;

class ManageDatabaseHealth extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCircleStack;

    protected static string|UnitEnum|null $navigationGroup = 'Server';

    protected static ?string $navigationLabel = 'Database health';

    protected static ?string $title = 'Database health';

    protected static ?string $slug = 'database';

    protected static ?int $navigationSort = 3;

    protected string $view = 'filament.pages.manage-database-health';

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (): array => app(DatabaseInspector::class)->processList())
            ->columns([
                TextColumn::make('id')->label('ID'),
                TextColumn::make('user')->label('User'),
                TextColumn::make('db')->label('Database'),
                TextColumn::make('command')->label('Command')->badge()->color('gray'),
                TextColumn::make('time')->label('Time (s)'),
                TextColumn::make('state')->label('State')->limit(30),
                TextColumn::make('info')->label('Query')->limit(80),
            ])
            ->paginated(false)
            ->poll('15s')
            ->emptyStateHeading('No database processes')
            ->emptyStateDescription('The process list is empty, or the read-only user cannot see other sessions.')
            ->emptyStateIcon(Heroicon::OutlinedListBullet);
    }

    public function content(Schema $schema): Schema
    {
        $inspector = app(DatabaseInspector::class);

        if (! $inspector->supported()) {
            return $schema->components([
                $this->notConfiguredCallout(),
            ]);
        }

        return $schema
            ->components([
                Section::make('Server')
                    ->description('Read-only, from SHOW GLOBAL STATUS. The panel never writes to MySQL from these pages.')
                    ->schema([
                        UnorderedList::make($this->metricItems($inspector))
                            ->columns(2),
                    ]),

                Section::make('Top tables by size')
                    ->schema([
                        UnorderedList::make($this->topTableItems($inspector))
                            ->columns(2),
                    ]),

                Section::make('Slow queries')
                    ->description($this->slowQueryDescription())
                    ->schema([
                        UnorderedList::make($this->slowQueryItems($inspector))
                            ->columns(1),
                    ]),

                Section::make('Processes')
                    ->schema([
                        EmbeddedTable::make(),
                    ]),
            ]);
    }

    /**
     * @return list<Text>
     */
    private function metricItems(DatabaseInspector $inspector): array
    {
        return collect($inspector->status())
            ->map(fn (string $value, string $name): Text => Text::make("{$name}: {$value}"))
            ->values()
            ->all();
    }

    /**
     * @return list<Text>
     */
    private function topTableItems(DatabaseInspector $inspector): array
    {
        $tables = $inspector->topTables();

        if ($tables === []) {
            return [Text::make('No tables found.')->color('gray')];
        }

        return collect($tables)
            ->map(fn (array $table): Text => Text::make("{$table['name']} — {$inspector->size($table['bytes'])}"))
            ->all();
    }

    /**
     * @return list<Text>
     */
    private function slowQueryItems(DatabaseInspector $inspector): array
    {
        $queries = $inspector->slowQueries();

        if ($queries === []) {
            return [Text::make('No slow query entries are readable. Enable the table slow log (see the section description) and grant SELECT on mysql.slow_log.')->color('gray')];
        }

        return collect($queries)
            ->map(fn (array $query): Text => Text::make(sprintf(
                '%s — %.2fs — %s',
                $query['start_time'],
                $query['query_time'],
                $query['user_host'],
            ))->tooltip($query['sql_text']))
            ->all();
    }

    private function slowQueryDescription(): string
    {
        return 'Requires log_output to include TABLE and SELECT on mysql.slow_log: '
            ."SET GLOBAL log_output = 'TABLE'; SET GLOBAL slow_query_log = 'ON'; SET GLOBAL long_query_time = 1;";
    }

    private function notConfiguredCallout(): Callout
    {
        return Callout::make('Read-only database access is not configured')
            ->description('Add DB_READONLY_USERNAME and DB_READONLY_PASSWORD to .env on the server (a MySQL user with SELECT, SHOW VIEW and PROCESS). Without them the panel cannot inspect MySQL.')
            ->warning();
    }
}
