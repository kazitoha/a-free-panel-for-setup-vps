<?php

namespace App\Filament\Pages;

use App\Models\PackageUpdate;
use App\Services\PackageUpdates;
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

class ManageUpdates extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowPath;

    protected static string|UnitEnum|null $navigationGroup = 'Maintenance';

    protected static ?string $navigationLabel = 'Package updates';

    protected static ?string $title = 'Package updates';

    protected static ?string $slug = 'updates';

    protected static ?int $navigationSort = 1;

    protected string $view = 'filament.pages.manage-updates';

    public static function getNavigationBadge(): ?string
    {
        $pending = app(PackageUpdates::class)->pendingCount();

        return $pending > 0 ? (string) $pending : null;
    }

    public static function getNavigationBadgeColor(): string|array|null
    {
        return 'warning';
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
                            : 'System package (not managed by panel) — upgrade via SSH / unattended-upgrades';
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
                    ->label('Update everything')
                    ->icon(Heroicon::OutlinedBolt)
                    ->requiresConfirmation()
                    ->modalHeading('Upgrade every listed package?')
                    ->modalDescription('Each allowlisted package above is queued and upgraded one by one. MySQL, PHP-FPM and Caddy restart their services when they do.')
                    ->visible(fn (): bool => $this->agentAvailable() && $this->updatableCount() > 1)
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
     * Queue every package on the page that the panel is allowed to upgrade.
     */
    public function requestAllUpgrades(): void
    {
        $queued = 0;

        foreach ($this->records() as $record) {
            if (! $this->isUpdatable($record['name'])) {
                continue;
            }

            $queued += $this->queue($record['name']) ? 1 : 0;
        }

        Notification::make()
            ->title($queued === 1 ? '1 upgrade queued' : "{$queued} upgrades queued")
            ->body('The server scheduler runs them within a minute. Check the upgrade history for the results.')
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

                Section::make('Upgrade history')
                    ->description('Queued upgrades are executed by the server scheduler (CLI) within a minute.')
                    ->schema([
                        UnorderedList::make($this->historyItems())
                            ->columns(1),
                    ]),
            ]);
    }

    /**
     * Queue an upgrade for one package. The scheduler (CLI) runs it within
     * a minute through the restricted agent; the browser never shells out.
     */
    public function requestUpgrade(string $package): void
    {
        match ($this->queue($package)) {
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
        if (! preg_match('/^[a-z0-9][a-z0-9+.-]*$/', $package)) {
            return 'invalid';
        }

        $pending = PackageUpdate::query()
            ->whereIn('status', ['requested', 'running'])
            ->where('package', $package)
            ->exists();

        if ($pending) {
            return 'pending';
        }

        PackageUpdate::create([
            'package' => $package,
            'requested_by' => auth()->user()?->email ?? 'unknown',
            'status' => 'requested',
        ]);

        return 'queued';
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

    private function indexDescription(): string
    {
        $checkedAt = app(PackageUpdates::class)->lastCheckedAt();
        $count = count($this->records());
        $managed = $this->updatableCount();

        $summary = $count === 0
            ? 'No apt or phpMyAdmin updates found.'
            : "{$count} update(s) available ({$managed} can be upgraded from this panel).";

        $detail = 'Shows all available apt package updates on this server, including Linux system packages. '
            .'Only allowlisted/managed packages (Caddy, PHP, MySQL, phpMyAdmin) can be upgraded here; '
            .'other system packages are shown for visibility and should be upgraded from SSH.';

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
