<?php

namespace App\Filament\Pages;

use App\Filament\Pages\Concerns\InteractsWithPanelTabs;
use App\Models\Domain;
use App\Models\PackageUpdate;
use App\Services\Operations\PackageUpdates;
use App\Services\Support\ActivityLogger;
use BackedEnum;
use Filament\Actions\Action;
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
    use InteractsWithPanelTabs;
    use InteractsWithTable;

    private const TABS = ['installed', 'install', 'jobs'];

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCommandLine;

    protected static string|UnitEnum|null $navigationGroup = 'Maintenance';

    protected static ?string $navigationLabel = 'PHP versions';

    protected static ?string $title = 'PHP versions';

    protected static ?string $slug = 'php-versions';

    protected static ?int $navigationSort = 6;

    protected string $view = 'filament.pages.manage-php-versions';

    public string $installVersion = '';

    public function mount(): void
    {
        $this->initializePanelTab('installed');
    }

    public static function canAccess(): bool
    {
        return auth()->user()?->isAdmin() ?? false;
    }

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
                TextColumn::make('updates')
                    ->label('Patch updates')
                    ->badge()
                    ->state(fn (array $record): string => match (true) {
                        $record['updates'] === [] => 'Up to date',
                        $record['pending'] > 0 => 'Queued',
                        default => count($record['updates']).' available',
                    })
                    ->color(fn (array $record): string => match (true) {
                        $record['updates'] === [] => 'gray',
                        $record['pending'] > 0 => 'warning',
                        default => 'info',
                    })
                    ->tooltip(fn (array $record): ?string => $record['updates'] === []
                        ? null
                        : implode(', ', array_column($record['updates'], 'name'))),
            ])
            ->actions([
                Action::make('updateSeries')
                    ->label(fn (array $record): string => 'Update '.count($record['updates']))
                    ->icon(Heroicon::OutlinedArrowPath)
                    ->button()
                    ->requiresConfirmation()
                    ->modalHeading(fn (array $record): string => "Update PHP {$record['version']}?")
                    ->modalDescription(fn (array $record): string => 'Queues these patch upgrades: '
                        .implode(', ', array_column($record['updates'], 'name'))
                        .'. The scheduler runs them through the restricted agent within a minute, and php-fpm reloads when it is done. Sites keep the same PHP series.')
                    ->visible(fn (array $record): bool => $record['updates'] !== [] && $this->agentAvailable())
                    ->disabled(fn (array $record): bool => $record['pending'] > 0 || $record['uninstall_pending'])
                    ->tooltip(fn (array $record): ?string => $record['uninstall_pending']
                        ? 'This PHP uninstall is already queued.'
                        : ($record['pending'] > 0 ? 'These PHP updates are already queued.' : null))
                    ->action(fn (array $record) => $this->updateSeries($record['version'])),
                Action::make('uninstallSeries')
                    ->label('Uninstall')
                    ->icon(Heroicon::OutlinedTrash)
                    ->color('danger')
                    ->button()
                    ->requiresConfirmation()
                    ->modalHeading(fn (array $record): string => "Uninstall PHP {$record['version']}?")
                    ->modalDescription(fn (array $record): string => "This permanently removes PHP {$record['version']} and its package configuration. Switch or remove any manually configured sites using this version first.")
                    ->visible(fn (array $record): bool => ! $record['current'] && $this->agentAvailable())
                    ->disabled(fn (array $record): bool => $record['in_use'] || $record['pending'] > 0 || $record['uninstall_pending'])
                    ->tooltip(fn (array $record): ?string => match (true) {
                        $record['in_use'] => 'A Laravel or PHP domain is configured to use this version.',
                        $record['pending'] > 0 => 'Wait for the queued PHP updates to finish.',
                        $record['uninstall_pending'] => 'This PHP uninstall is already queued.',
                        default => null,
                    })
                    ->action(fn (array $record) => $this->uninstallSeries($record['version'])),
            ])
            ->paginated(false)
            ->emptyStateHeading('No PHP versions detected')
            ->emptyStateDescription('The panel could not detect installed PHP versions on this server.')
            ->emptyStateIcon(Heroicon::OutlinedCommandLine);
    }

    /**
     * @return list<array{version: string, current: bool, updates: list<array<string, string>>, pending: int, in_use: bool, uninstall_pending: bool}>
     */
    public function records(): array
    {
        $service = app(PackageUpdates::class);
        $current = $service->currentPhpSeries();
        $pending = $this->queuedPackages();
        $inUse = Domain::query()
            ->whereIn('type', [Domain::TYPE_LARAVEL, Domain::TYPE_PHP])
            ->whereNotNull('php_version')
            ->distinct()
            ->pluck('php_version')
            ->all();

        return array_map(function (string $version) use ($service, $current, $pending, $inUse): array {
            $updates = $service->phpSeriesUpdates($version);

            return [
                'version' => $version,
                'current' => $version === $current,
                'updates' => $updates,
                'pending' => count(array_intersect(array_column($updates, 'name'), $pending)),
                'in_use' => in_array($version, $inUse, true),
                'uninstall_pending' => in_array('php-uninstall-'.$version, $pending, true),
            ];
        }, $service->phpVersions());
    }

    /**
     * Packages that already wait for the scheduler, so a row can show "Queued"
     * instead of offering the same upgrade twice.
     *
     * @return list<string>
     */
    private function queuedPackages(): array
    {
        return PackageUpdate::query()
            ->whereIn('status', ['requested', 'running'])
            ->pluck('package')
            ->all();
    }

    public function agentAvailable(): bool
    {
        return app(PackageUpdates::class)->agentAvailable();
    }

    public function updateSeries(string $version): void
    {
        $result = app(PackageUpdates::class)->queuePhpSeriesUpgrades(
            $version,
            auth()->user()?->email ?? 'unknown',
        );

        if ($result['queued'] === 0) {
            Notification::make()
                ->title("No new PHP {$version} upgrades to queue")
                ->body('A PHP package operation is already queued or running, or every listed patch package is already in progress. Check the background jobs menu for progress.')
                ->warning()
                ->send();

            return;
        }

        app(ActivityLogger::class)->log(
            'php.update',
            "Queued {$result['queued']} patch upgrade(s) for PHP {$version}",
            ['version' => $version, 'queued' => $result['queued']],
        );

        Notification::make()
            ->title($result['queued'] === 1
                ? "1 PHP {$version} upgrade queued"
                : "{$result['queued']} PHP {$version} upgrades queued")
            ->body('The scheduler runs them within a minute. Progress shows in the topbar background jobs menu.')
            ->success()
            ->send();
    }

    /**
     * Every PHP series the page should offer: installed series plus everything
     * the apt repositories currently carry, sorted naturally. Installed series
     * stay visible but disabled and labelled.
     *
     * @return list<array{version: string, label: string, installed: bool}>
     */
    public function phpVersionOptions(): array
    {
        $service = app(PackageUpdates::class);
        $installed = $service->phpVersions();
        $available = $service->availablePhpSeries() ?? [];
        $versions = array_values(array_unique([...$installed, ...$available]));
        sort($versions, SORT_NATURAL);

        return array_map(function (string $version) use ($installed): array {
            $isInstalled = in_array($version, $installed, true);

            return [
                'version' => $version,
                'label' => $isInstalled ? "PHP {$version} — Installed" : "PHP {$version}",
                'installed' => $isInstalled,
            ];
        }, $versions);
    }

    public function content(Schema $schema): Schema
    {
        $service = app(PackageUpdates::class);

        if ($this->tab === 'installed') {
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
                ]);
        }

        if ($this->tab === 'jobs') {
            return $schema
                ->components([
                    Section::make('Recent PHP jobs')
                        ->description('PHP installs and uninstalls are queued and run by the server scheduler within a minute.')
                        ->schema([
                            UnorderedList::make($this->historyItems())
                                ->columns(1),
                        ]),
                ]);
        }

        return $schema->components([]);
    }

    public function queueInstall(): void
    {
        $input = trim($this->installVersion);
        $service = app(PackageUpdates::class);
        $version = $service->normalizePhpSeries($input);

        if ($version === null) {
            Notification::make()
                ->title($input === '' ? 'Enter a PHP version' : "Invalid PHP version: {$input}")
                ->body('Use the series only, for example 7.4 or 8.6.')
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
            'installed' => Notification::make()
                ->title("PHP {$version} is already installed")
                ->body('Installed versions are disabled in the list. Choose another PHP series to install.')
                ->info()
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

            app(ActivityLogger::class)->log(
                'php.install',
                "Queued the installation of PHP {$version}",
                ['version' => $version],
            );
        }
    }

    public function uninstallSeries(string $version): void
    {
        $result = app(PackageUpdates::class)->queuePhpUninstall(
            $version,
            auth()->user()?->email ?? 'unknown',
        );

        match ($result) {
            'queued' => Notification::make()
                ->title("PHP {$version} uninstall queued")
                ->body('The scheduler will remove the PHP packages within a minute. Package configuration is purged.')
                ->success()
                ->send(),
            'pending' => Notification::make()
                ->title("PHP {$version} already has a queued package operation")
                ->warning()
                ->send(),
            'current' => Notification::make()
                ->title("Cannot uninstall PHP {$version}")
                ->body('This PHP version is running the panel.')
                ->danger()
                ->send(),
            'in_use' => Notification::make()
                ->title("Cannot uninstall PHP {$version}")
                ->body('A Laravel or PHP domain is configured to use this version. Change its PHP version first.')
                ->danger()
                ->send(),
            'not_installed' => Notification::make()
                ->title("PHP {$version} is not installed")
                ->warning()
                ->send(),
            default => Notification::make()
                ->title("PHP {$version} cannot be uninstalled")
                ->body('The panel did not queue this version.')
                ->danger()
                ->send(),
        };

        if ($result === 'queued') {
            app(ActivityLogger::class)->log(
                'php.uninstall',
                "Queued the uninstall of PHP {$version}",
                ['version' => $version],
            );
        }
    }

    /**
     * @return list<Text>
     */
    private function historyItems(): array
    {
        $updates = PackageUpdate::query()
            ->where(function ($query): void {
                $query
                    ->where(function ($query): void {
                        $query
                            ->where('package', 'like', 'php%.%')
                            ->where('package', 'not like', 'php%.%-%');
                    })
                    ->orWhere('package', 'like', 'php-uninstall-%');
            })
            ->latest()
            ->limit(10)
            ->get()
            ->filter(fn (PackageUpdate $u): bool => (bool) preg_match('/^(?:php[0-9]+\.[0-9]+|php-uninstall-[0-9]+\.[0-9]+)$/', $u->package))
            ->values();

        if ($updates->isEmpty()) {
            return [Text::make('No PHP jobs yet.')->color('gray')];
        }

        return $updates
            ->map(function (PackageUpdate $update): Text {
                preg_match('/^php-uninstall-([0-9]+\.[0-9]+)$/', $update->package, $matches);
                $isUninstall = isset($matches[1]);
                $label = $isUninstall ? "PHP {$matches[1]}" : strtoupper($update->package);

                [$color, $status] = match ($update->status) {
                    'success' => [Color::Green, $isUninstall ? 'uninstalled' : 'installed'],
                    'failed' => [Color::Red, 'failed'],
                    'running' => [Color::Amber, 'running'],
                    default => [Color::Gray, 'queued'],
                };

                return Text::make(sprintf(
                    '%s — %s · %s · requested by %s',
                    $label,
                    $status,
                    $update->created_at?->timezone(config('app.timezone'))->diffForHumans(),
                    $update->requested_by,
                ))->color($color);
            })
            ->all();
    }
}
