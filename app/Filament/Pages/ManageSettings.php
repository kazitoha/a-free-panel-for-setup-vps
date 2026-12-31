<?php

namespace App\Filament\Pages;

use App\Models\AlertDelivery;
use App\Services\Alerting\AlertService;
use App\Services\Alerting\AlertSettings;
use App\Services\Monitoring\Heartbeat;
use App\Services\Support\ActivityLogger;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\TimePicker;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\UnorderedList;
use Filament\Schemas\Schema;
use Filament\Support\Colors\Color;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Str;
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
            'slack_enabled' => $channels['slack']->is_active,
            'slack_webhook_url' => (string) data_get($channels['slack']->config, 'webhook_url', ''),
            'discord_enabled' => $channels['discord']->is_active,
            'discord_webhook_url' => (string) data_get($channels['discord']->config, 'webhook_url', ''),
            'webhook_enabled' => $channels['webhook']->is_active,
            'webhook_url' => (string) data_get($channels['webhook']->config, 'url', ''),
            'webhook_token' => '',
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

                Section::make('Slack')
                    ->description('Incoming webhook URL (https://hooks.slack.com/services/...).')
                    ->schema([
                        Grid::make(2)->schema([
                            Toggle::make('slack_enabled')
                                ->label('Enable Slack alerts'),

                            TextInput::make('slack_webhook_url')
                                ->label('Webhook URL')
                                ->url()
                                ->maxLength(500)
                                ->password()
                                ->revealable(),
                        ]),
                    ]),

                Section::make('Discord')
                    ->description('Channel webhook URL (https://discord.com/api/webhooks/...).')
                    ->schema([
                        Grid::make(2)->schema([
                            Toggle::make('discord_enabled')
                                ->label('Enable Discord alerts'),

                            TextInput::make('discord_webhook_url')
                                ->label('Webhook URL')
                                ->url()
                                ->maxLength(500)
                                ->password()
                                ->revealable(),
                        ]),
                    ]),

                Section::make('Generic webhook')
                    ->description('POSTs JSON {title, body, source, timestamp} to your URL. Add a bearer token if the receiver requires one.')
                    ->schema([
                        Grid::make(2)->schema([
                            Toggle::make('webhook_enabled')
                                ->label('Enable webhook alerts'),

                            TextInput::make('webhook_url')
                                ->label('URL')
                                ->url()
                                ->maxLength(500)
                                ->placeholder('https://example.com/hooks/panel'),

                            TextInput::make('webhook_token')
                                ->label('Bearer token')
                                ->password()
                                ->revealable()
                                ->maxLength(500)
                                ->helperText('Optional. Leave blank to keep the stored token.')
                                ->columnSpanFull(),
                        ]),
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

                Section::make('Maintenance window')
                    ->description('Planned work: incidents are still recorded, but no Telegram or email message is sent while the window is open.')
                    ->schema([
                        Grid::make(2)->schema([
                            DateTimePicker::make('maintenance_from')
                                ->label('From')
                                ->seconds(false)
                                ->helperText('Leave both blank to disable the window.'),

                            DateTimePicker::make('maintenance_to')
                                ->label('Until')
                                ->seconds(false)
                                ->after('maintenance_from'),
                        ]),

                        TextInput::make('maintenance_note')
                            ->label('Note')
                            ->placeholder('Deploying the school app')
                            ->maxLength(190)
                            ->columnSpanFull(),
                    ]),

                Section::make('Daily heartbeat')
                    ->description('One summary message per day so you notice when the panel itself stops running.')
                    ->schema([
                        Toggle::make('heartbeat_enabled')
                            ->label('Send a daily "panel is alive" message'),

                        TimePicker::make('heartbeat_time')
                            ->label('Send at')
                            ->seconds(false)
                            ->helperText('Uses the timezone above. Requires an active Telegram or email channel.'),
                    ]),
            ])
            ->statePath('data');
    }

    public function content(Schema $schema): Schema
    {
        $components = [];

        if (AlertSettings::maintenanceActive()) {
            $components[] = Callout::make('Maintenance window is open')
                ->description((AlertSettings::maintenanceDescription() ?? '').' Alerts are muted; incidents are still recorded.')
                ->warning();
        }

        $components[] = Form::make([EmbeddedSchema::make('form')])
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

                    Action::make('sendHeartbeat')
                        ->label('Send heartbeat now')
                        ->icon(Heroicon::OutlinedPaperAirplane)
                        ->color('gray')
                        ->requiresConfirmation()
                        ->modalDescription('Sends the daily summary immediately, even if the heartbeat schedule is disabled.')
                        ->action('sendHeartbeat'),
                ]),
            ]);

        $components[] = Section::make('Recent alert deliveries')
            ->description('Every Telegram and email attempt, including retries and muted messages.')
            ->schema([
                UnorderedList::make($this->deliveryItems())
                    ->columns(1),
            ]);

        return $schema->components($components);
    }

    /**
     * @return list<Text>
     */
    private function deliveryItems(): array
    {
        $deliveries = AlertDelivery::query()->latest('id')->limit(20)->get();

        if ($deliveries->isEmpty()) {
            return [Text::make('No alerts have been sent yet.')->color('gray')];
        }

        return $deliveries->map(function (AlertDelivery $delivery): Text {
            $color = match ($delivery->color()) {
                'success' => Color::Green,
                'danger' => Color::Red,
                'warning' => Color::Amber,
                default => Color::Gray,
            };

            $detail = $delivery->status === AlertDelivery::STATUS_FAILED
                ? ' · attempts '.$delivery->attempts.'/'.AlertDelivery::MAX_ATTEMPTS.($delivery->error ? ' · '.Str::limit($delivery->error, 90) : '')
                : ($delivery->error ? ' · '.Str::limit($delivery->error, 90) : '');

            return Text::make(sprintf(
                '%s · %s · %s%s — %s',
                strtoupper($delivery->channel_type),
                $delivery->label(),
                $delivery->created_at?->timezone(config('app.timezone'))->diffForHumans() ?? '',
                $detail,
                $delivery->title,
            ))->color($color);
        })->all();
    }

    public function sendHeartbeat(ActivityLogger $activity): void
    {
        $result = app(Heartbeat::class)->run(forceHeartbeat: true);

        $activity->log('settings.update', 'Sent the panel heartbeat manually', ['sent' => $result['heartbeat_sent']]);

        Notification::make()
            ->title($result['heartbeat_sent'] ? 'Heartbeat sent' : 'Heartbeat recorded')
            ->body($result['heartbeat_sent']
                ? 'Check the delivery history below for every channel.'
                : 'No active alert channel, so nothing was delivered.')
            ->success()
            ->send();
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

        $slack = AlertSettings::channel('slack');
        $slack->update([
            'is_active' => (bool) ($state['slack_enabled'] ?? false),
            'config' => ['webhook_url' => trim((string) ($state['slack_webhook_url'] ?? ''))],
        ]);

        $discord = AlertSettings::channel('discord');
        $discord->update([
            'is_active' => (bool) ($state['discord_enabled'] ?? false),
            'config' => ['webhook_url' => trim((string) ($state['discord_webhook_url'] ?? ''))],
        ]);

        $webhook = AlertSettings::channel('webhook');
        $webhookConfig = (array) $webhook->config;

        if (filled($state['webhook_token'] ?? null)) {
            $webhookConfig['token'] = trim((string) $state['webhook_token']);
        }

        $webhookConfig['url'] = trim((string) ($state['webhook_url'] ?? ''));

        $webhook->update([
            'is_active' => (bool) ($state['webhook_enabled'] ?? false),
            'config' => $webhookConfig,
        ]);

        foreach ([
            'ssl_warning_days',
            'ssl_critical_days',
            'disk_threshold_percent',
            'cooldown_minutes',
            'quiet_hours_start',
            'quiet_hours_end',
            'timezone',
            'maintenance_from',
            'maintenance_to',
            'maintenance_note',
            'heartbeat_time',
        ] as $key) {
            AlertSettings::put($key, $state[$key] ?? null);
        }

        AlertSettings::put('heartbeat_enabled', ($state['heartbeat_enabled'] ?? false) ? '1' : '0');

        app(ActivityLogger::class)->log(
            'settings.update',
            'Updated alert settings',
            [
                'telegram_enabled' => (bool) ($state['telegram_enabled'] ?? false),
                'email_enabled' => (bool) ($state['email_enabled'] ?? false),
                'slack_enabled' => (bool) ($state['slack_enabled'] ?? false),
                'discord_enabled' => (bool) ($state['discord_enabled'] ?? false),
                'webhook_enabled' => (bool) ($state['webhook_enabled'] ?? false),
                'ssl_warning_days' => $state['ssl_warning_days'] ?? null,
                'ssl_critical_days' => $state['ssl_critical_days'] ?? null,
                'disk_threshold_percent' => $state['disk_threshold_percent'] ?? null,
                'cooldown_minutes' => $state['cooldown_minutes'] ?? null,
                'quiet_hours_start' => $state['quiet_hours_start'] ?? null,
                'quiet_hours_end' => $state['quiet_hours_end'] ?? null,
                'maintenance_from' => $state['maintenance_from'] ?? null,
                'maintenance_to' => $state['maintenance_to'] ?? null,
                'heartbeat_enabled' => (bool) ($state['heartbeat_enabled'] ?? false),
            ],
        );
    }
}
