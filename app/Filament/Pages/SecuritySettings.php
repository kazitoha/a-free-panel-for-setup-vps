<?php

namespace App\Filament\Pages;

use App\Models\Setting;
use App\Services\Files\TerminalSettings;
use App\Services\Security\PanelSecurity;
use App\Services\Support\ActivityLogger;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use InvalidArgumentException;
use UnitEnum;

class SecuritySettings extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShieldCheck;

    protected static string|UnitEnum|null $navigationGroup = 'Security';

    protected static ?string $navigationLabel = 'Access & throttling';

    protected static ?string $title = 'Access & sign-in security';

    protected static ?string $slug = 'security';

    protected static ?int $navigationSort = 1;

    protected string $view = 'filament.pages.security-settings';

    /**
     * @var array<string, mixed>|null
     */
    public ?array $data = [];

    public function mount(PanelSecurity $security, TerminalSettings $terminalSettings): void
    {
        $this->form->fill([
            'allowed_ips' => implode("\n", $security->allowedIps()),
            'login_max_attempts' => $security->loginMaxAttempts(),
            'login_decay_seconds' => $security->loginDecaySeconds(),
            'login_lockout_attempts' => $security->loginLockoutAttempts(),
            'login_lockout_minutes' => $security->loginLockoutMinutes(),
            'terminal_timeout_seconds' => $terminalSettings->timeoutSeconds(),
            'terminal_max_concurrency' => $terminalSettings->maxConcurrency(),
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
                Section::make('IP allowlist')
                    ->description('Leave empty to allow every IP address. When entries exist, only requests from these addresses can reach /admin.')
                    ->schema([
                        Textarea::make('allowed_ips')
                            ->label('Allowed IP addresses and CIDR ranges')
                            ->rows(6)
                            ->helperText('One per line, e.g. 203.0.113.5 or 203.0.113.0/24. Comments after # are ignored.')
                            ->columnSpanFull(),
                    ]),

                Section::make('Sign-in throttling')
                    ->description('Failed sign-ins are limited per IP address. The lockout is longer than the short window, so repeated guessing stays blocked.')
                    ->schema([
                        Grid::make(2)->schema([
                            TextInput::make('login_max_attempts')
                                ->label('Attempts per window')
                                ->numeric()
                                ->minValue(1)
                                ->maxValue(60)
                                ->required(),

                            TextInput::make('login_decay_seconds')
                                ->label('Window (seconds)')
                                ->numeric()
                                ->minValue(10)
                                ->maxValue(3600)
                                ->required(),

                            TextInput::make('login_lockout_attempts')
                                ->label('Lockout after (failed attempts)')
                                ->numeric()
                                ->minValue(2)
                                ->maxValue(100)
                                ->required(),

                            TextInput::make('login_lockout_minutes')
                                ->label('Lockout duration (minutes)')
                                ->numeric()
                                ->minValue(1)
                                ->maxValue(1440)
                                ->required(),
                        ]),
                    ]),

                Section::make('File manager terminal guardrails')
                    ->description('Controls how long a terminal command may run and how many can run at the same time. Destructive commands already require confirmation in the UI.')
                    ->schema([
                        Grid::make(2)->schema([
                            TextInput::make('terminal_timeout_seconds')
                                ->label('Command timeout (seconds)')
                                ->numeric()
                                ->minValue(5)
                                ->maxValue(1800)
                                ->required(),

                            TextInput::make('terminal_max_concurrency')
                                ->label('Maximum concurrent commands')
                                ->numeric()
                                ->minValue(1)
                                ->maxValue(10)
                                ->required(),
                        ]),
                    ]),
            ])
            ->statePath('data');
    }

    public function content(Schema $schema): Schema
    {
        $security = app(PanelSecurity::class);
        $currentIp = request()->ip();
        $allowed = $security->isAllowed($currentIp);
        $count = count($security->allowedIps());

        return $schema
            ->components([
                Callout::make($count === 0 ? 'IP restriction is off' : 'IP restriction is on')
                    ->description($count === 0
                        ? 'Every IP address can open /admin. Add your addresses above once you know them; you can also use "php artisan panel:allow-ip <ip>" on the server.'
                        : $count.' entr'.($count === 1 ? 'y' : 'ies').' can reach /admin. You are connecting from '.$currentIp.' and that address is '.($allowed ? 'allowed' : 'blocked').'.')
                    ->color($count === 0 ? 'warning' : ($allowed ? 'success' : 'danger')),

                Section::make('This session')
                    ->schema([
                        Text::make('Current IP address: '.($currentIp ?: 'unknown')),
                        Text::make('Access: '.($allowed ? 'allowed' : 'blocked by the allowlist')),
                        Text::make('Recovery if you lock yourself out: run "php artisan panel:allow-ip 203.0.113.5" (or "php artisan panel:allow-ip --clear") on the server.'),
                    ]),

                Form::make([EmbeddedSchema::make('form')])
                    ->id('security-form')
                    ->livewireSubmitHandler('save')
                    ->footer([
                        Actions::make([
                            Action::make('save')
                                ->label('Save security settings')
                                ->submit('save'),
                        ]),
                    ]),
            ]);
    }

    public function save(PanelSecurity $security): void
    {
        $this->form->validate();

        $state = $this->form->getState();

        try {
            $security->saveAllowedIps((string) ($state['allowed_ips'] ?? ''));
        } catch (InvalidArgumentException $exception) {
            Notification::make()
                ->title('Allowlist not saved')
                ->body($exception->getMessage())
                ->danger()
                ->send();

            return;
        }

        foreach ([
            PanelSecurity::KEY_LOGIN_MAX_ATTEMPTS => 'login_max_attempts',
            PanelSecurity::KEY_LOGIN_DECAY_SECONDS => 'login_decay_seconds',
            PanelSecurity::KEY_LOGIN_LOCKOUT_ATTEMPTS => 'login_lockout_attempts',
            PanelSecurity::KEY_LOGIN_LOCKOUT_MINUTES => 'login_lockout_minutes',
        ] as $key => $field) {
            Setting::query()->updateOrCreate(['key' => $key], ['value' => (string) (int) $state[$field]]);
        }

        app(TerminalSettings::class)->save(
            (int) ($state['terminal_timeout_seconds'] ?? 120),
            (int) ($state['terminal_max_concurrency'] ?? 2),
        );

        $allowed = $security->allowedIps();

        app(ActivityLogger::class)->log(
            'security.update',
            'Updated access control: '.($allowed === []
                ? 'IP restriction disabled'
                : 'allowlist with '.count($allowed).' entr'.(count($allowed) === 1 ? 'y' : 'ies')),
            [
                'allowed_ips' => $allowed,
                'login_max_attempts' => (int) $state['login_max_attempts'],
                'login_lockout_attempts' => (int) $state['login_lockout_attempts'],
                'terminal_timeout_seconds' => (int) ($state['terminal_timeout_seconds'] ?? 120),
                'terminal_max_concurrency' => (int) ($state['terminal_max_concurrency'] ?? 2),
            ],
        );

        Notification::make()
            ->title('Security settings saved')
            ->body($allowed === []
                ? 'Every IP address can reach the panel again.'
                : 'Only '.count($allowed).' allowlisted entr'.(count($allowed) === 1 ? 'y' : 'ies').' can reach the panel.')
            ->success()
            ->send();
    }
}
