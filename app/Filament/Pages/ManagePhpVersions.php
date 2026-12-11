<?php

namespace App\Filament\Pages;

use App\Models\PackageUpdate;
use App\Services\PackageUpdates;
use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\UnorderedList;
use Filament\Schemas\Schema;
use Filament\Support\Colors\Color;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Table;
use UnitEnum;

class ManagePhpVersions extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCommandLine;

    protected static string|UnitEnum|null $navigationGroup = 'Maintenance';

    protected static ?string $navigationLabel = 'PHP versions';

    protected static ?string $title = 'PHP versions';

    protected static ?string $slug = 'php-versions';

    protected static ?int $navigationSort = 2;

    protected string $view = 'filament.pages.manage-php-versions';

    public string $installVersion = '';

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (): array => $this->records())
            ->columns([
                TextColumn::make('version')
                    ->label('PHP')
                    ->weight(FontWeight::Medium)
                    ->formatStateUsing(fn (string $state): string => "PHP {$state}")
                    ->description(fn (array $record): ?string => $record['current']
                        ? 'This is the PHP version running the panel right now.'
                        : 'Installed on this server.'),
                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->state(fn (array $record): string => $record['current'] ? 'Current' : 'Installed')
                    ->color(fn (array $record): string => $record['current'] ? 'success' : 'gray'),
            ])
            ->paginated(false)
            ->emptyStateHeading('No PHP versions detected')
            ->emptyStateDescription('The panel could not detect installed PHP versions on this server.')
            ->emptyStateIcon(Heroicon::OutlinedCommandLine);
    }

    /**
     * @return list<array{version: string, current: bool}>
     */
    public function records(): array
    {
        $service = app(PackageUpdates::class);
        $current = $service->currentPhpSeries();

        return array_map(
            fn (string $version): array => [
                'version' => $version,
                'current' => $version === $current,
            ],
            $service->phpVersions(),
        );
    }

    /**
     * PHP series the apt repositories carry that are not installed yet.
     *
     * @return list<string>
     */
    public function installableSeries(): array
    {
        $service = app(PackageUpdates::class);
        $available = $service->availablePhpSeries();

        if ($available === null) {
            return [];
        }

        return array_values(array_diff($available, $service->phpVersions()));
    }

    public function useVersion(string $version): void
    {
        $this->installVersion = $version;
    }

    public function content(Schema $schema): Schema
    {
        $service = app(PackageUpdates::class);

        return $schema
            ->components([
                ...($service->agentAvailable()
                    ? []
                    : [
                        Callout::make('Agent not installed')
                            ->description('The panel-upgrade agent is missing on this server, so PHP versions cannot be installed from here. See deploy/README.md in the repo for installation steps.')
                            ->danger(),
                    ]),
                Section::make('Installed PHP versions')
                    ->description('Detected PHP series on this server. The running panel version is marked Current.')
                    ->schema([
                        EmbeddedTable::make(),
                    ]),
                Section::make('Recent PHP install jobs')
                    ->description('Installs are queued and run by the server scheduler (updates:run) within a minute.')
                    ->schema([
                        UnorderedList::make($this->historyItems())
                            ->columns(1),
                    ]),
            ]);
    }

    public function queueInstall(): void
    {
        $input = trim($this->installVersion);
        $service = app(PackageUpdates::class);
        $version = $service->normalizePhpSeries($input);

        if ($version === null) {
            Notification::make()
                ->title($input === '' ? 'Enter a PHP version' : "Not a PHP 8.x version: {$input}")
                ->body('Use the series only, for example 8.5 or 8.6.')
                ->danger()
                ->send();

            return;
        }

        $result = $service->queuePhpInstall($version, auth()->user()?->email ?? 'unknown');

        match ($result) {
            'queued' => Notification::make()
                ->title("PHP {$version} install queued")
                ->body('The server scheduler runs it within a minute. Watch the history below / Package updates history for output.')
                ->success()
                ->send(),
            'pending' => Notification::make()
                ->title("PHP {$version} is already queued/running")
                ->warning()
                ->send(),
            'unavailable' => Notification::make()
                ->title("PHP {$version} is not in the apt repositories yet")
                ->body('The server cannot install this series until its packages are published. '
                    .'Run "Update all" on Package updates (or apt-get update) to refresh the package index, then try again.')
                ->danger()
                ->send(),
            default => Notification::make()
                ->title("PHP {$version} cannot be installed")
                ->body('The panel did not queue this version.')
                ->danger()
                ->send(),
        };

        if ($result === 'queued') {
            $this->installVersion = '';
        }
    }

    /**
     * @return list<Text>
     */
    private function historyItems(): array
    {
        $updates = PackageUpdate::query()
            ->where('package', 'like', 'php8.%')
            ->where('package', 'not like', 'php8.%-%')
            ->latest()
            ->limit(10)
            ->get()
            ->filter(fn (PackageUpdate $u): bool => (bool) preg_match('/^php8\.\d+$/', $u->package))
            ->values();

        if ($updates->isEmpty()) {
            return [Text::make('No PHP install jobs yet.')->color('gray')];
        }

        return $updates
            ->map(function (PackageUpdate $update): Text {
                [$color, $status] = match ($update->status) {
                    'success' => [Color::Green, 'installed'],
                    'failed' => [Color::Red, 'failed'],
                    'running' => [Color::Amber, 'running'],
                    default => [Color::Gray, 'queued'],
                };

                return Text::make(sprintf(
                    '%s — %s · %s · requested by %s',
                    strtoupper($update->package),
                    $status,
                    $update->created_at?->timezone(config('app.timezone'))->diffForHumans(),
                    $update->requested_by,
                ))->color($color);
            })
            ->all();
    }
}
