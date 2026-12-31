<?php

namespace App\Filament\Pages;

use App\Filament\Pages\Concerns\InteractsWithPanelTabs;
use App\Models\FirewallRuleChange;
use App\Services\Security\FirewallManager;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Grid;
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
use Illuminate\Database\Eloquent\Collection;
use UnitEnum;

class ManagePorts extends Page implements HasTable
{
    use InteractsWithPanelTabs;
    use InteractsWithTable;

    private const TABS = ['firewall', 'listening', 'history'];

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedGlobeAlt;

    protected static string|UnitEnum|null $navigationGroup = 'Security';

    protected static ?string $navigationLabel = 'Firewall';

    protected static ?string $title = 'Firewall & ports';

    protected static ?string $slug = 'ports';

    protected static ?int $navigationSort = 3;

    protected string $view = 'filament.pages.manage-ports';

    /**
     * @var array<string, mixed>|null
     */
    public ?array $data = [];

    /**
     * @var array<string, mixed>
     */
    public array $snapshot = [];

    public function mount(FirewallManager $firewall): void
    {
        $this->initializePanelTab('firewall');
        $this->snapshot = $firewall->snapshot();
        $this->form->fill([
            'operation' => 'allow',
            'protocol' => 'tcp',
            'port' => null,
            'source' => null,
        ]);
    }

    public static function canAccess(): bool
    {
        return auth()->user()?->isAdmin() ?? false;
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Grid::make(4)
                    ->schema([
                        Select::make('operation')
                            ->label('Rule')
                            ->options([
                                'allow' => 'Allow incoming',
                                'deny' => 'Deny incoming',
                            ])
                            ->required(),

                        TextInput::make('port')
                            ->numeric()
                            ->minValue(1)
                            ->maxValue(65535)
                            ->required(),

                        Select::make('protocol')
                            ->options([
                                'tcp' => 'TCP',
                                'udp' => 'UDP',
                            ])
                            ->required(),

                        TextInput::make('source')
                            ->label('Source IP (optional)')
                            ->ip()
                            ->helperText('Leave blank to apply to every IP address.'),
                    ]),
            ])
            ->statePath('data');
    }

    public function table(Table $table): Table
    {
        return $table
            ->records(fn (): array => $this->snapshot['rules'] ?? [])
            ->columns([
                TextColumn::make('target')
                    ->label('Port')
                    ->weight(FontWeight::Medium),
                TextColumn::make('action')
                    ->badge()
                    ->color(fn (?string $state): string => match ($state) {
                        'allow' => 'success',
                        'deny' => 'danger',
                        default => 'gray',
                    }),
                TextColumn::make('source')
                    ->label('Source IP'),
                TextColumn::make('count')
                    ->label('Rules')
                    ->visible(fn (?array $record): bool => ($record['count'] ?? 0) > 1),
                TextColumn::make('protected_reason')
                    ->label('Safety')
                    ->placeholder('—'),
            ])
            ->actions([
                Action::make('remove')
                    ->label('Remove')
                    ->icon(Heroicon::OutlinedTrash)
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading(fn (array $record): string => "Remove {$record['target']} {$record['action']} rule?")
                    ->modalDescription('The server will verify that the rule has not changed before removing it.')
                    ->visible(fn (?array $record): bool => is_array($record)
                        && $record['manageable']
                        && ! $record['protected'])
                    ->action(fn (array $record, FirewallManager $firewall) => $this->requestDeletion(
                        $record['rule_key'],
                        $firewall,
                    )),
            ])
            ->paginated([10, 25, 50])
            ->emptyStateHeading('No manageable port rules')
            ->emptyStateDescription('Fail2Ban, annotated, and non-port rules are kept read-only.')
            ->emptyStateIcon(Heroicon::OutlinedShieldCheck);
    }

    public function content(Schema $schema): Schema
    {
        $components = [];

        if (! ($this->snapshot['available'] ?? false)) {
            $components[] = Callout::make('Firewall helper is not ready')
                ->description($this->snapshot['error'] ?? 'Waiting for the first scheduled status check.')
                ->warning();
        } elseif (! ($this->snapshot['active'] ?? false)) {
            $components[] = Callout::make('UFW is inactive')
                ->description('No changes can be queued while the firewall is inactive. Enable it from a trusted VPS console after checking the SSH rule.')
                ->danger();
        }

        if ($this->tab === 'firewall') {
            $components[] = Section::make('UFW firewall')
                ->description($this->firewallDescription())
                ->schema([
                    EmbeddedTable::make(),
                ]);

            $components[] = Section::make('Add or deny a port')
                ->description('SSH is protected. A blank source applies to all IP addresses. Changes are queued and processed by the server scheduler.')
                ->schema([
                    Form::make([EmbeddedSchema::make('form')])
                        ->id('firewall-rule-form')
                        ->livewireSubmitHandler('requestRule')
                        ->footer([
                            Actions::make([
                                Action::make('requestRule')
                                    ->label('Queue firewall change')
                                    ->requiresConfirmation()
                                    ->modalHeading('Queue this firewall change?')
                                    ->modalDescription('Review the port and source. Blank source means the rule applies to all IP addresses.')
                                    ->submit('requestRule')
                                    ->disabled(! ($this->snapshot['available'] ?? false) || ! ($this->snapshot['active'] ?? false)),
                            ]),
                        ]),
                ]);
        }

        if ($this->tab === 'listening') {
            $components[] = Section::make('Listening services')
                ->description('These are local sockets, not firewall rules. A service bound to localhost is not made public by opening its firewall port.')
                ->schema([
                    UnorderedList::make($this->listenerItems())
                        ->columns(1),
                ]);
        }

        if ($this->tab === 'history') {
            $components[] = Section::make('Recent firewall changes')
                ->schema([
                    UnorderedList::make($this->historyItems())
                        ->columns(1),
                ]);
        }

        return $schema->components($components);
    }

    public function refreshSnapshot(FirewallManager $firewall): void
    {
        $this->snapshot = $firewall->snapshot();
    }

    public function requestRule(FirewallManager $firewall): void
    {
        $state = $this->form->getState();

        try {
            $firewall->requestRule(
                (string) $state['operation'],
                (int) $state['port'],
                (string) $state['protocol'],
                filled($state['source'] ?? null) ? trim((string) $state['source']) : null,
                auth()->user()?->email ?? 'Admin',
            );
        } catch (\InvalidArgumentException $exception) {
            Notification::make()
                ->title($exception->getMessage())
                ->danger()
                ->send();

            return;
        }

        Notification::make()
            ->title('Firewall change queued')
            ->body('The scheduler will apply it shortly; the active SSH port cannot be changed here.')
            ->success()
            ->send();

        $this->form->fill([
            'operation' => 'allow',
            'protocol' => 'tcp',
            'port' => null,
            'source' => null,
        ]);
    }

    /**
     * @return Collection<int, FirewallRuleChange>
     */
    public function recentChanges(): Collection
    {
        return FirewallRuleChange::query()
            ->latest('id')
            ->limit(20)
            ->get();
    }

    private function requestDeletion(string $ruleKey, FirewallManager $firewall): void
    {
        try {
            $firewall->requestDeletion(
                $ruleKey,
                auth()->user()?->email ?? 'Admin',
            );
        } catch (\InvalidArgumentException $exception) {
            Notification::make()
                ->title($exception->getMessage())
                ->danger()
                ->send();

            return;
        }

        Notification::make()
            ->title('Firewall rule removal queued')
            ->body('The server will verify the current rule before removing it.')
            ->success()
            ->send();
    }

    private function firewallDescription(): string
    {
        if (! ($this->snapshot['available'] ?? false)) {
            return 'Waiting for a status snapshot from the restricted server helper.';
        }

        return sprintf(
            'Incoming: %s · outgoing: %s · SSH ports protected: %s · Fail2Ban entries hidden: %d · other read-only rules: %d',
            $this->snapshot['default_incoming'] ?? 'unknown',
            $this->snapshot['default_outgoing'] ?? 'unknown',
            implode(', ', $this->snapshot['ssh_ports'] ?? []) ?: 'unknown',
            $this->snapshot['fail2ban_rules'] ?? 0,
            $this->snapshot['unmanaged_rules'] ?? 0,
        );
    }

    /**
     * @return list<Text>
     */
    private function listenerItems(): array
    {
        $listeners = $this->snapshot['listeners'] ?? [];

        if ($listeners === []) {
            return [Text::make('No listening sockets found.')->color('gray')];
        }

        return collect($listeners)
            ->map(fn (array $listener): Text => Text::make(sprintf(
                '%s · %s:%d · %s',
                strtoupper($listener['protocol']),
                $listener['address'],
                $listener['port'],
                $listener['process'],
            )))
            ->all();
    }

    /**
     * @return list<Text>
     */
    private function historyItems(): array
    {
        $changes = $this->recentChanges();

        if ($changes->isEmpty()) {
            return [Text::make('No firewall changes yet.')->color('gray')];
        }

        return $changes
            ->map(function (FirewallRuleChange $change): Text {
                [$color, $status] = match ($change->status) {
                    'success' => [Color::Green, 'applied'],
                    'failed' => [Color::Red, 'failed'],
                    'running' => [Color::Amber, 'running'],
                    default => [Color::Gray, 'queued'],
                };
                $target = $change->port
                    ? "{$change->port}/".($change->protocol ?? 'any')
                    : 'selected rule';

                return Text::make(sprintf(
                    '%s %s — %s · %s · requested by %s%s',
                    ucfirst($change->operation),
                    $target,
                    $status,
                    $change->created_at?->timezone(config('app.timezone'))->diffForHumans(),
                    $change->requested_by,
                    $change->message ? " · {$change->message}" : '',
                ))->color($color);
            })
            ->all();
    }
}
