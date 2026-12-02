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

    protected static string|UnitEnum|null $navigationGroup = 'Server';

    protected static ?string $navigationLabel = 'Package updates';

    protected static ?string $title = 'Package updates';

    protected static ?string $slug = 'updates';

    protected string $view = 'filament.pages.manage-updates';

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (): array => app(PackageUpdates::class)->upgradable())
            ->columns([
                TextColumn::make('name')
                    ->label('Package')
                    ->weight(FontWeight::Medium),
                TextColumn::make('version')
                    ->label('Version')
                    ->state(fn (array $record): string => "{$record['current']} → {$record['new']}"),
                TextColumn::make('source')
                    ->label('Repository')
                    ->badge()
                    ->color('gray'),
            ])
            ->actions([
                Action::make('update')
                    ->label('Update')
                    ->button()
                    ->requiresConfirmation()
                    ->modalHeading(fn (array $record): string => "Upgrade {$record['name']}?")
                    ->modalDescription(fn (array $record): string => "{$record['name']} will be upgraded to {$record['new']}. The related service may restart.")
                    ->visible(fn (): bool => app(PackageUpdates::class)->agentAvailable())
                    ->action(fn (array $record) => $this->requestUpgrade($record['name'])),
            ])
            ->paginated(false)
            ->emptyStateHeading('Nothing to upgrade')
            ->emptyStateDescription('All managed packages are up to date.')
            ->emptyStateIcon(Heroicon::OutlinedCheckCircle);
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
        if (! preg_match('/^[a-z0-9][a-z0-9+.-]*$/', $package)) {
            Notification::make()->title("Invalid package name: {$package}")->danger()->send();

            return;
        }

        $pending = PackageUpdate::query()
            ->whereIn('status', ['requested', 'running'])
            ->where('package', $package)
            ->exists();

        if ($pending) {
            Notification::make()->title("{$package} is already queued")->warning()->send();

            return;
        }

        PackageUpdate::create([
            'package' => $package,
            'requested_by' => auth()->user()?->email ?? 'unknown',
            'status' => 'requested',
        ]);

        Notification::make()
            ->title("Upgrade of {$package} queued")
            ->body('The server scheduler runs it within a minute. Check the upgrade history for the result.')
            ->success()
            ->send();
    }

    public function agentAvailable(): bool
    {
        return app(PackageUpdates::class)->agentAvailable();
    }

    private function indexDescription(): string
    {
        $checkedAt = app(PackageUpdates::class)->lastCheckedAt();

        return $checkedAt
            ? "Security and minor updates for the packages this panel manages (Caddy, PHP 8.4). Apt index checked at {$checkedAt->format('H:i')}, refreshes every 15 minutes."
            : 'Security and minor updates for the packages this panel manages (Caddy, PHP 8.4). The apt index has not been checked yet — the scheduler refreshes it every 15 minutes.';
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
