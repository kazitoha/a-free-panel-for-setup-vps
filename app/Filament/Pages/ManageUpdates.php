<?php

namespace App\Filament\Pages;

use App\Filament\Pages\Concerns\InteractsWithPanelTabs;
use App\Models\PackageUpdate;
use App\Models\PanelUpdateRun;
use App\Services\Operations\PackageUpdates;
use App\Services\Operations\PanelUpdater;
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
use RuntimeException;
use UnitEnum;

class ManageUpdates extends Page implements HasTable
{
    use InteractsWithPanelTabs;
    use InteractsWithTable;

    private const TABS = ['panel', 'packages', 'history'];

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowPath;

    protected static string|UnitEnum|null $navigationGroup = 'Maintenance';

    protected static ?string $navigationLabel = 'Package updates';

    protected static ?string $title = 'Package updates';

    protected static ?string $slug = 'updates';

    protected static ?int $navigationSort = 2;

    protected string $view = 'filament.pages.manage-updates';

    public function mount(): void
    {
        $this->initializePanelTab('panel');
    }

    public static function getNavigationBadge(): ?string
    {
        $pending = app(PackageUpdates::class)->pendingCount();

        return $pending > 0 ? (string) $pending : null;
    }

    public static function getNavigationBadgeColor(): string|array|null
    {
        return 'warning';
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
                TextColumn::make('name')
                    ->label('Package')
                    ->weight(FontWeight::Medium)
                    ->description(function (array $record): ?string {
                        if ($this->isUpdatable($record['name'])) {
                            return null;
                        }

                        if (! app(PackageUpdates::class)->agentAvailable()) {
                            return 'The panel-upgrade agent is not installed on this server';
                        }

                        return $record['name'] === 'phpmyadmin'
                            ? 'Update agent cannot reach the phpMyAdmin release feed'
                            : 'System package (no one-click row action) — use Update all, or upgrade via SSH';
                    }),
                TextColumn::make('version')
                    ->label('Version')
                    ->state(fn (array $record): string => "{$record['current']} → {$record['new']}"),
                TextColumn::make('managed')
                    ->label('Type')
                    ->badge()
                    ->state(fn (array $record): string => $this->isUpdatable($record['name']) ? 'Managed' : 'System')
                    ->color(fn (array $record): string => $this->isUpdatable($record['name']) ? 'success' : 'gray'),
                TextColumn::make('source')
                    ->label('Source')
                    ->badge()
                    ->color(fn (array $record): string => $record['name'] === 'phpmyadmin' ? 'info' : 'gray'),
            ])
            ->actions([
                Action::make('update')
                    ->label('Update')
                    ->button()
                    ->requiresConfirmation()
                    ->modalHeading(fn (array $record): string => "Upgrade {$record['name']}?")
                    ->modalDescription(fn (array $record): string => $this->confirmationText($record))
                    ->disabled(fn (array $record): bool => ! $this->isUpdatable($record['name']))
                    ->visible(fn (): bool => $this->agentAvailable())
                    ->action(fn (array $record) => $this->requestUpgrade($record['name'])),
            ])
            ->headerActions([
                Action::make('updateAll')
                    ->label('Update all')
                    ->icon(Heroicon::OutlinedBolt)
                    ->requiresConfirmation()
                    ->modalHeading(fn (): string => 'Upgrade all '.count($this->records()).' packages?')
                    ->modalDescription(fn (): string => 'The scheduler runs apt-get upgrade for every package on the server'
                        .(collect($this->records())->contains('name', 'phpmyadmin') ? ', then updates phpMyAdmin separately' : '')
                        .'. MySQL, PHP-FPM, Caddy and other services may restart. This can take several minutes.')
                    ->visible(fn (): bool => $this->agentAvailable() && count($this->records()) > 0)
                    ->action(fn () => $this->requestAllUpgrades()),
            ])
            ->paginated(false)
            ->emptyStateHeading('No updates available')
            ->emptyStateDescription('All system and managed packages are up to date.')
            ->emptyStateIcon(Heroicon::OutlinedCheckCircle);
    }

    /**
     * Upgradable apt packages plus the phpMyAdmin tarball when a new release
     * exists.
     *
     * @return list<array{name: string, source: string, new: string, current: string}>
     */
    public function records(): array
    {
        return [
            ...app(PackageUpdates::class)->phpMyAdminUpdate(),
            ...app(PackageUpdates::class)->upgradable(),
        ];
    }

    /**
     * Queue one system-wide apt upgrade plus the phpMyAdmin tarball update
     * when a new release is available.
     */
    public function requestAllUpgrades(): void
    {
        $records = $this->records();
        $queued = 0;

        $hasAptPackages = collect($records)->contains(
            fn (array $record): bool => $record['name'] !== 'phpmyadmin',
        );

        if ($hasAptPackages) {
            $queued += $this->queue(PackageUpdates::SYSTEM_PACKAGE) === 'queued' ? 1 : 0;
        }

        if (collect($records)->contains('name', 'phpmyadmin') && $this->isUpdatable('phpmyadmin')) {
            $queued += $this->queue('phpmyadmin') === 'queued' ? 1 : 0;
        }

        if ($queued === 0) {
            Notification::make()
                ->title('Upgrades are already queued')
                ->body('Wait for the scheduler to finish the current run, then check the upgrade history.')
                ->warning()
                ->send();

            return;
        }

        app(ActivityLogger::class)->log(
            'update.request_all',
            'Queued an update of every package on the server',
            ['queued' => $queued],
        );

        Notification::make()
            ->title('Upgrade of all packages queued')
            ->body('The server scheduler runs apt-get upgrade within a minute. Check the upgrade history for the result.')
            ->success()
            ->send();
    }

    public function updatableCount(): int
    {
        return count(array_filter(
            $this->records(),
            fn (array $record): bool => $this->isUpdatable($record['name']),
        ));
    }

    public function isUpdatable(string $package): bool
    {
        return app(PackageUpdates::class)->canUpgrade($package);
    }

    public function content(Schema $schema): Schema
    {
        if ($this->tab === 'packages') {
            return $schema
                ->components([
                    ...($this->agentAvailable()
                        ? []
                        : [
                            Callout::make('Agent not installed')
                                ->description('The panel-upgrade agent is missing on this server, so upgrades cannot run. See deploy/README.md in the repo for installation steps.')
                                ->danger(),
                        ]),

                    Section::make('Upgradable packages')
                        ->description($this->indexDescription())
                        ->schema([
                            EmbeddedTable::make(),
                        ]),
                ]);
        }

        if ($this->tab === 'history') {
            return $schema
                ->components([
                    Section::make('Upgrade history')
                        ->description('Queued upgrades are executed by the server scheduler (CLI) within a minute.')
                        ->schema([
                            UnorderedList::make($this->historyItems())
                                ->columns(1),
                        ]),
                ]);
        }

        return $schema->components([]);
    }

    /**
     * Queue an upgrade for one package. The scheduler (CLI) runs it within
     * a minute through the restricted agent; the browser never shells out.
     */
    public function requestUpgrade(string $package): void
    {
        $result = $this->queue($package);

        if ($result === 'queued') {
            app(ActivityLogger::class)->log(
                'update.request',
                'Queued an upgrade of '.$package,
                ['package' => $package],
            );
        }

        match ($result) {
            'queued' => Notification::make()
                ->title("Upgrade of {$package} queued")
                ->body('The server scheduler runs it within a minute. Check the upgrade history for the result.')
                ->success()
                ->send(),
            'pending' => Notification::make()
                ->title("{$package} is already queued")
                ->warning()
                ->send(),
            default => Notification::make()
                ->title("Invalid package name: {$package}")
                ->danger()
                ->send(),
        };
    }

    /**
     * @return 'queued'|'pending'|'invalid'
     */
    private function queue(string $package): string
    {
        return app(PackageUpdates::class)->queueUpgrade(
            $package,
            auth()->user()?->email ?? 'unknown',
        );
    }

    private function confirmationText(array $record): string
    {
        if ($record['name'] === 'phpmyadmin') {
            return "phpMyAdmin {$record['current']} is replaced with {$record['new']}. "
                .'config.inc.php is kept, php-fpm is reloaded and the previous install stays as a backup.';
        }

        if (preg_match('/^php(8\.(?:[0-9]|[1-9][0-9]))$/', (string) $record['name'], $m)) {
            return "PHP {$m[1]} will be installed with common extensions and php{$m[1]}-fpm will be enabled. Existing sites keep their current PHP config until you switch them.";
        }

        return "{$record['name']} will be upgraded to {$record['new']}. The related service may restart.";
    }

    public function agentAvailable(): bool
    {
        return app(PackageUpdates::class)->agentAvailable();
    }

    public function checkPanelUpdate(PanelUpdater $updater): void
    {
        $this->ensureAdmin();

        $result = $updater->checkForUpdate();

        if (($result['ok'] ?? false) !== true) {
            Notification::make()
                ->title('Could not check for updates')
                ->body((string) ($result['error'] ?? 'GitHub is unreachable right now. Try again in a moment.'))
                ->warning()
                ->send();

            return;
        }

        if (($result['available'] ?? false) === true) {
            Notification::make()
                ->title('Panel update available')
                ->body('Latest commit '.($result['remote']['short'] ?? '').'. Click Update panel now to apply it.')
                ->success()
                ->send();

            return;
        }

        Notification::make()
            ->title('Panel is up to date')
            ->body('No newer commits on the '.$updater->branch().' branch.')
            ->success()
            ->send();
    }

    public function requestPanelUpdate(PanelUpdater $updater): void
    {
        $this->ensureAdmin();

        try {
            $updater->request((string) auth()->user()?->email);
        } catch (RuntimeException $exception) {
            Notification::make()
                ->title('Could not queue the panel update')
                ->body($exception->getMessage())
                ->danger()
                ->send();

            return;
        }

        Notification::make()
            ->title('Panel update queued')
            ->body('The scheduler starts within a minute: database backup, GitHub update, composer/npm, migrate, caches and PHP-FPM reload. Progress is shown below.')
            ->success()
            ->send();
    }

    /**
     * @return array<string, mixed>
     */
    public function panelUpdateInfo(): array
    {
        $updater = app(PanelUpdater::class);
        $active = $updater->activeRun();
        $latest = $updater->latestRun();

        return [
            'current_short' => $updater->currentShort(),
            'branch' => $updater->branch(),
            'repo' => $updater->repo(),
            'remote' => $updater->cachedRemote(),
            'check_error' => $updater->checkError(),
            'update_available' => $updater->updateAvailable(),
            'agent_available' => $updater->agentAvailable(),
            'active' => $active,
            'latest' => $latest,
            'history' => $updater->recentRuns(5),
        ];
    }

    public function panelStepLabel(?string $step): string
    {
        return match ($step) {
            'backup' => 'Backing up the panel database',
            'pull' => 'Pulling files from GitHub',
            'composer' => 'Installing Composer dependencies',
            'assets' => 'Building front-end assets',
            'migrate' => 'Running database migrations',
            'finalize' => 'Publishing assets and rebuilding caches',
            'reload' => 'Reloading PHP-FPM',
            'done' => 'Done',
            'failed' => 'Failed',
            default => $step !== null && $step !== '' ? $step : 'Preparing',
        };
    }

    public function panelRunBadgeClass(?PanelUpdateRun $run): string
    {
        return match ($run?->status) {
            PanelUpdateRun::STATUS_SUCCESS => 'panel-badge--ok',
            PanelUpdateRun::STATUS_FAILED => 'panel-badge--bad',
            PanelUpdateRun::STATUS_RUNNING, PanelUpdateRun::STATUS_REQUESTED => 'panel-badge--warn',
            default => 'panel-badge--gray',
        };
    }

    public function panelRunStatusLabel(?PanelUpdateRun $run): string
    {
        return match ($run?->status) {
            PanelUpdateRun::STATUS_REQUESTED => 'Queued',
            PanelUpdateRun::STATUS_RUNNING => 'Running',
            PanelUpdateRun::STATUS_SUCCESS => 'Updated',
            PanelUpdateRun::STATUS_FAILED => 'Failed',
            default => 'Pending',
        };
    }

    private function ensureAdmin(): void
    {
        abort_unless(auth()->user()?->isAdmin() ?? false, 403);
    }

    private function indexDescription(): string
    {
        $checkedAt = app(PackageUpdates::class)->lastCheckedAt();
        $count = count($this->records());
        $managed = $this->updatableCount();

        $summary = $checkedAt === null
            ? 'Waiting for the first apt check — the scheduler refreshes it every 15 minutes.'
            : ($count === 0
                ? 'No apt or phpMyAdmin updates found.'
                : "{$count} update(s) available ({$managed} have a one-click row action).");

        $detail = 'Shows every available apt package update on this server, including Linux system packages. '
            .'"Update all" runs apt-get upgrade for the whole server and updates phpMyAdmin separately; '
            .'the per-row buttons upgrade allowlisted packages (Caddy, PHP, MySQL) and phpMyAdmin on their own.';

        $checked = $checkedAt
            ? "Apt index checked at {$checkedAt->format('H:i')}, refreshes every 15 minutes."
            : 'The apt index has not been checked yet — the scheduler refreshes it every 15 minutes.';

        return "{$summary} {$detail} {$checked}";
    }

    /**
     * @return list<Text>
     */
    private function historyItems(): array
    {
        $updates = PackageUpdate::query()->latest()->limit(20)->get();

        if ($updates->isEmpty()) {
            return [
                Text::make('No upgrades yet.')
                    ->color('gray'),
            ];
        }

        return $updates
            ->map(function (PackageUpdate $update): Text {
                [$color, $status] = match ($update->status) {
                    'success' => [Color::Green, 'upgraded'],
                    'failed' => [Color::Red, 'failed'],
                    'running' => [Color::Amber, 'running'],
                    default => [Color::Gray, 'queued'],
                };

                return Text::make(sprintf(
                    '%s — %s · %s · requested by %s',
                    $update->package,
                    $status,
                    $update->created_at?->timezone(config('app.timezone'))->diffForHumans(),
                    $update->requested_by,
                ))->color($color);
            })
            ->all();
    }
}
