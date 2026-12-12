<?php

namespace App\Filament\Pages;

use App\Services\ActivityLogger;
use App\Services\Alerting\AlertService;
use App\Services\Alerting\AlertSettings;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\TimePicker;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

class ManageSettings extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCog;

    protected static string|UnitEnum|null $navigationGroup = 'Settings';

    protected static ?string $navigationLabel = 'Alert settings';

    protected static ?string $title = 'Alert settings';

    protected static ?string $slug = 'settings';

    protected static ?int $navigationSort = 1;

    protected string $view = 'filament.pages.manage-settings';

    /**
     * @var array<string, mixed>|null
     */
    public ?array $data = [];

    public function mount(): void
    {
        $channels = AlertSettings::channels();

        $this->form->fill([
            'telegram_enabled' => $channels['telegram']->is_active,
            'telegram_token' => '',
            'telegram_chat_id' => (string) data_get($channels['telegram']->config, 'chat_id', ''),
            'email_enabled' => $channels['email']->is_active,
            'email_to' => implode(', ', (array) data_get($channels['email']->config, 'to', [])),
            ...AlertSettings::rules(),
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
                Section::make('Telegram')
                    ->description('Create a bot with @BotFather, then send it a message so the chat id is known.')
                    ->schema([
                        Grid::make(2)->schema([
                            Toggle::make('telegram_enabled')
                                ->label('Enable Telegram alerts'),

                            TextInput::make('telegram_chat_id')
                                ->label('Chat ID')
                                ->maxLength(64)
                                ->placeholder('-1001234567890'),

                            TextInput::make('telegram_token')
                                ->label('Bot token')
                                ->password()
                                ->revealable()
                                ->maxLength(255)
                                ->helperText('Leave blank to keep the stored token.')
                                ->columnSpanFull(),
                        ]),
                    ]),

                Section::make('Email')
                    ->description('Requires a working MAIL_* configuration in .env on the server.')
                    ->schema([
                        Toggle::make('email_enabled')
                            ->label('Enable email alerts'),

                        TextInput::make('email_to')
                            ->label('Recipients')
                            ->helperText('Comma separated addresses, e.g. admin@smaitbd.com')
                            ->columnSpanFull(),
                    ]),

                Section::make('Alert rules')
                    ->description('Thresholds and noise control.')
                    ->schema([
                        Grid::make(3)->schema([
                            TextInput::make('ssl_warning_days')
                                ->label('SSL warning (days)')
                                ->numeric()
                                ->minValue(1)
                                ->maxValue(365)
                                ->required(),

                            TextInput::make('ssl_critical_days')
                                ->label('SSL critical (days)')
                                ->numeric()
                                ->minValue(1)
                                ->maxValue(365)
                                ->required(),

                            TextInput::make('disk_threshold_percent')
                                ->label('Disk threshold (%)')
                                ->numeric()
                                ->minValue(1)
                                ->maxValue(100)
                                ->required(),
                        ]),

                        Grid::make(3)->schema([
                            TextInput::make('cooldown_minutes')
                                ->label('Repeat alert every (min)')
                                ->helperText('0 = every check')
                                ->numeric()
                                ->minValue(0)
                                ->maxValue(1440)
                                ->required(),

                            TimePicker::make('quiet_hours_start')
                                ->label('Quiet hours start')
                                ->seconds(false),

                            TimePicker::make('quiet_hours_end')
                                ->label('Quiet hours end')
                                ->seconds(false),
                        ]),

                        TextInput::make('timezone')
                            ->label('Timezone')
                            ->helperText('Used for quiet hours, e.g. Asia/Dhaka')
                            ->required(),
                    ]),
            ])
            ->statePath('data');
    }

    public function content(Schema $schema): Schema
    {
        return $schema
            ->components([
                Form::make([EmbeddedSchema::make('form')])
                    ->id('settings-form')
                    ->livewireSubmitHandler('save')
                    ->footer([
                        Actions::make([
                            Action::make('save')
                                ->label('Save settings')
                                ->submit('save'),

                            Action::make('sendTest')
                                ->label('Save & send test')
                                ->color('gray')
                                ->action('sendTest'),
                        ]),
                    ]),
            ]);
    }

    public function save(): void
    {
        $this->persist();

        Notification::make()
            ->title('Settings saved')
            ->success()
            ->send();
    }

    public function sendTest(AlertService $alerts): void
    {
        $this->persist();

        $sent = $alerts->sendTest();

        if ($sent === 0) {
            Notification::make()
                ->title('No alert was delivered')
                ->body('Enable a channel and fill in its configuration (token/chat id or recipients), then try again.')
                ->warning()
                ->send();

            return;
        }

        Notification::make()
            ->title("Test alert sent to {$sent} channel(s)")
            ->success()
            ->send();
    }

    private function persist(): void
    {
        $state = $this->form->getState();

        $telegram = AlertSettings::channel('telegram');
        $telegramConfig = (array) $telegram->config;

        if (filled($state['telegram_token'] ?? null)) {
            $telegramConfig['bot_token'] = trim((string) $state['telegram_token']);
        }

        $telegramConfig['chat_id'] = trim((string) ($state['telegram_chat_id'] ?? ''));

        $telegram->update([
            'is_active' => (bool) ($state['telegram_enabled'] ?? false),
            'config' => $telegramConfig,
        ]);

        $email = AlertSettings::channel('email');

        $email->update([
            'is_active' => (bool) ($state['email_enabled'] ?? false),
            'config' => [
                'to' => collect(explode(',', (string) ($state['email_to'] ?? '')))
                    ->map(fn (string $address): string => trim($address))
                    ->filter()
                    ->values()
                    ->all(),
            ],
        ]);

        foreach ([
            'ssl_warning_days',
            'ssl_critical_days',
            'disk_threshold_percent',
            'cooldown_minutes',
            'quiet_hours_start',
            'quiet_hours_end',
            'timezone',
        ] as $key) {
            AlertSettings::put($key, $state[$key] ?? null);
        }

        app(ActivityLogger::class)->log(
            'settings.update',
            'Updated alert settings',
            [
                'telegram_enabled' => (bool) ($state['telegram_enabled'] ?? false),
                'email_enabled' => (bool) ($state['email_enabled'] ?? false),
                'ssl_warning_days' => $state['ssl_warning_days'] ?? null,
                'ssl_critical_days' => $state['ssl_critical_days'] ?? null,
                'disk_threshold_percent' => $state['disk_threshold_percent'] ?? null,
                'cooldown_minutes' => $state['cooldown_minutes'] ?? null,
                'quiet_hours_start' => $state['quiet_hours_start'] ?? null,
                'quiet_hours_end' => $state['quiet_hours_end'] ?? null,
            ],
        );
    }
}
