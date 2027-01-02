<?php

namespace App\Filament\Resources\Domains\Schemas;

use App\Filament\Resources\Domains\DomainResource;
use App\Models\Client;
use App\Models\Domain;
use App\Services\Operations\PackageUpdates;
use Closure;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;

class DomainForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Site')
                    ->schema([
                        Grid::make(2)->schema([
                            TextInput::make('domain')
                                ->label('Domain')
                                ->required()
                                ->maxLength(253)
                                ->regex('/^(?=.{1,253}$)(?!-)[a-z0-9-]{1,63}(?<!-)(\.(?!-)[a-z0-9-]{1,63}(?<!-))+$/')
                                ->unique(ignoreRecord: true)
                                ->placeholder('example.com')
                                ->helperText('Lowercase hostname only, no https://. Point its DNS A record at this server before saving so Caddy can issue the certificate.')
                                ->columnSpanFull(),

                            Select::make('type')
                                ->label('Site type')
                                ->options(Domain::types())
                                ->required()
                                ->default(Domain::TYPE_LARAVEL)
                                ->live(),

                            Select::make('php_version')
                                ->label('PHP version')
                                ->options(fn (): array => collect(DomainResource::phpVersionOptions())
                                    ->mapWithKeys(fn (string $version): array => [$version => "PHP {$version}"])
                                    ->all())
                                ->default(fn (): ?string => app(PackageUpdates::class)->currentPhpSeries())
                                ->visible(fn (Get $get): bool => in_array($get('type'), [Domain::TYPE_LARAVEL, Domain::TYPE_PHP], true))
                                ->required(fn (Get $get): bool => in_array($get('type'), [Domain::TYPE_LARAVEL, Domain::TYPE_PHP], true))
                                ->in(fn (): array => DomainResource::phpVersionOptions()),

                            TextInput::make('document_root')
                                ->label('Document root')
                                ->placeholder('/var/www/example.com/public')
                                ->helperText('Absolute path under '.implode(', ', (array) config('panel.domain_roots', ['/var/www'])).'. For Laravel, point it at the public/ directory.')
                                ->visible(fn (Get $get): bool => $get('type') !== Domain::TYPE_PROXY)
                                ->required(fn (Get $get): bool => $get('type') !== Domain::TYPE_PROXY)
                                ->rules([
                                    fn (Get $get): array => $get('type') === Domain::TYPE_PROXY ? [] : [
                                        function (string $attribute, mixed $value, Closure $fail): void {
                                            if (! Domain::isValidDocumentRoot(is_string($value) ? $value : null)) {
                                                $fail('The document root must be an absolute path under '.implode(', ', (array) config('panel.domain_roots', ['/var/www'])).'.');
                                            }
                                        },
                                    ],
                                ]),

                            TextInput::make('app_root')
                                ->label('Application root')
                                ->placeholder('/var/www/example.com')
                                ->helperText('Optional. Working directory for the deploy command and artisan runtime. Defaults to the parent of public/ for Laravel sites; required for reverse-proxy apps that use a deploy command.')
                                ->rules([
                                    fn (): array => [
                                        function (string $attribute, mixed $value, Closure $fail): void {
                                            if ($value === null || trim((string) $value) === '') {
                                                return;
                                            }

                                            if (! Domain::isValidDocumentRoot(is_string($value) ? $value : null)) {
                                                $fail('The application root must be an absolute path under '.implode(', ', (array) config('panel.domain_roots', ['/var/www'])).'.');
                                            }
                                        },
                                    ],
                                ])
                                ->required(fn (Get $get): bool => $get('type') === Domain::TYPE_PROXY && filled($get('deploy_command'))),

                            TextInput::make('proxy_target')
                                ->label('Proxy target')
                                ->placeholder('http://127.0.0.1:3000')
                                ->helperText('The upstream URL Caddy forwards requests to.')
                                ->visible(fn (Get $get): bool => $get('type') === Domain::TYPE_PROXY)
                                ->required(fn (Get $get): bool => $get('type') === Domain::TYPE_PROXY)
                                ->rules([
                                    fn (Get $get): array => $get('type') === Domain::TYPE_PROXY ? [
                                        'string',
                                        'max:255',
                                        'regex:~^https?://[^\s{}"\'#;]+$~',
                                    ] : [],
                                ]),
                        ]),

                        Select::make('client_id')
                            ->label('Client')
                            ->options(fn (): array => Client::query()->orderBy('name')->pluck('name', 'id')->all())
                            ->searchable()
                            ->preload()
                            ->nullable()
                            ->visible(fn (): bool => auth()->user()?->isAdmin() ?? false)
                            ->disabled(fn (): bool => ! (auth()->user()?->isAdmin() ?? false))
                            ->helperText('Optional client account that owns this domain.'),

                        Toggle::make('is_active')
                            ->label('Active in Caddy config')
                            ->helperText('When off, the domain block is removed from the generated Caddy config on the next apply.')
                            ->default(true)
                            ->required(),

                        Textarea::make('notes')
                            ->rows(3)
                            ->columnSpanFull(),
                    ]),

                Section::make('Laravel runtime')
                    ->description('Runs every minute by the CLI scheduler as www-data, so each Laravel app gets its own scheduler and queue worker without a long-running daemon.')
                    ->visible(fn (Get $get): bool => $get('type') === Domain::TYPE_LARAVEL)
                    ->schema([
                        Toggle::make('scheduler_enabled')
                            ->label('Run schedule:run every minute')
                            ->helperText('Runs php artisan schedule:run in the application root.')
                            ->default(false),

                        Toggle::make('queue_worker_enabled')
                            ->label('Run a queue worker')
                            ->helperText('Drains the queue every minute with queue:work --stop-when-empty --max-time=25. A long-running worker is not kept resident.')
                            ->default(false),
                    ])
                    ->columns(2),

                Section::make('Deploy')
                    ->description('Queued deploy command. The CLI scheduler runs it as www-data inside the application root (10 minute timeout) and stores the output here. Pre/post hooks, rollback, queue restart and health checks run around it; a failed health check automatically restores the previous release.')
                    ->schema([
                        Textarea::make('deploy_command')
                            ->label('Deploy command')
                            ->rows(3)
                            ->columnSpanFull()
                            ->helperText('Example: git pull --ff-only && composer install --no-dev --optimize-autoloader && php artisan migrate --force && php artisan optimize. The command is shell-interpreted, so only paste commands you trust.')
                            ->nullable(),

                        Textarea::make('pre_deploy_command')
                            ->label('Pre-deploy hook (optional)')
                            ->rows(2)
                            ->helperText('Runs before the deploy command, for example enabling maintenance mode or taking a database snapshot. A non-zero exit aborts the deploy.')
                            ->nullable(),

                        Textarea::make('post_deploy_command')
                            ->label('Post-deploy hook (optional)')
                            ->rows(2)
                            ->helperText('Runs after a successful deploy command, for example warming caches. A non-zero exit fails the deploy.')
                            ->nullable(),

                        Textarea::make('rollback_command')
                            ->label('Rollback command (optional)')
                            ->rows(2)
                            ->helperText('Runs instead of git reset --hard when rolling back. Leave blank to reset the git checkout to the previous commit automatically.')
                            ->nullable(),

                        TextInput::make('health_check_url')
                            ->label('Health check URL (optional)')
                            ->placeholder('https://example.com/up')
                            ->url()
                            ->helperText('Checked up to '.max(1, (int) config('panel.deploy_health_attempts', 3)).' times after deploy. A non-2xx/3xx response triggers automatic rollback and an incident.'),

                        Select::make('release_strategy')
                            ->label('Release strategy')
                            ->options(Domain::releaseStrategies())
                            ->default(Domain::RELEASE_STRATEGY_IN_PLACE)
                            ->required()
                            ->helperText('Atomic symlink releases expect the app root to be a current symlink (for example /var/www/site/current).'),

                        Toggle::make('auto_deploy_enabled')
                            ->label('Auto-deploy from webhook')
                            ->helperText('When on, a push to the webhook URL queues the deploy command. The secret URL is under More actions → Deploy webhook.')
                            ->default(false),

                        TextInput::make('deploy_branch')
                            ->label('Deploy branch (optional)')
                            ->maxLength(120)
                            ->placeholder('main')
                            ->helperText('Only trigger the webhook for pushes to this branch. Leave blank for any branch.'),
                    ])
                    ->columns(2),

                Section::make('Limits')
                    ->description('Optional per-domain limits. Usage is refreshed by the scheduler every ten minutes; exceeding a limit raises a warning incident.')
                    ->schema([
                        TextInput::make('disk_quota_mb')
                            ->label('Disk quota (MB)')
                            ->numeric()
                            ->minValue(1)
                            ->maxValue(1048576)
                            ->placeholder('No limit')
                            ->helperText('Total size of the application/document root. Leave blank for unlimited.'),

                        TextInput::make('traffic_quota_mb')
                            ->label('Monthly traffic quota (MB)')
                            ->numeric()
                            ->minValue(1)
                            ->maxValue(10485760)
                            ->placeholder('No limit')
                            ->helperText('Estimated from the Caddy access log for this domain. Leave blank for unlimited.'),
                    ])
                    ->columns(2)
                    ->collapsible()
                    ->collapsed(),

                Section::make('DNS setup')
                    ->description('Choose where this domain\'s DNS lives. Direct domains use the PowerDNS server on this VPS; Cloudflare domains are updated through the Cloudflare API.')
                    ->schema([
                        Select::make('dns_provider')
                            ->label('DNS provider')
                            ->options(Domain::dnsProviders())
                            ->default(Domain::DNS_PROVIDER_LOCAL)
                            ->required()
                            ->live(),

                        TextInput::make('cloudflare_api_token')
                            ->label('Cloudflare API token')
                            ->password()
                            ->revealable()
                            ->maxLength(255)
                            ->placeholder('Leave blank to use CLOUDFLARE_API_TOKEN from .env')
                            ->helperText('Needs Zone:DNS:Edit permission for the domain. Leave blank on edit to keep the saved token.')
                            ->visible(fn (Get $get): bool => $get('dns_provider') === Domain::DNS_PROVIDER_CLOUDFLARE),

                        TextInput::make('cloudflare_zone_id')
                            ->label('Cloudflare zone ID (optional)')
                            ->maxLength(64)
                            ->placeholder('Auto-detected from the domain name')
                            ->helperText('Leave blank and the panel finds the zone automatically (example.com for app.example.com).')
                            ->visible(fn (Get $get): bool => $get('dns_provider') === Domain::DNS_PROVIDER_CLOUDFLARE),

                        Toggle::make('cloudflare_proxied')
                            ->label('Proxy through Cloudflare (orange cloud)')
                            ->helperText('Leave off (DNS only) so Caddy can issue a Let\'s Encrypt certificate automatically. Orange cloud needs Cloudflare SSL mode Full (strict) and an origin certificate.')
                            ->default(false)
                            ->visible(fn (Get $get): bool => $get('dns_provider') === Domain::DNS_PROVIDER_CLOUDFLARE)
                            ->columnSpanFull(),
                    ])
                    ->columns(2)
                    ->collapsible(),

                Section::make('Provisioning')
                    ->description('Optional one-click setup steps that run right after the domain is saved.')
                    ->schema([
                        Toggle::make('provision_document_root')
                            ->label('Create document root')
                            ->helperText('Create the directory (and a starter index file) if it does not exist yet.')
                            ->visible(fn (Get $get): bool => $get('type') !== Domain::TYPE_PROXY)
                            ->default(false),

                        Toggle::make('provision_dns')
                            ->label(fn (Get $get): string => $get('dns_provider') === Domain::DNS_PROVIDER_CLOUDFLARE
                                ? 'Create/update Cloudflare DNS records'
                                : 'Create DNS zone (PowerDNS)')
                            ->helperText(fn (Get $get): string => $get('dns_provider') === Domain::DNS_PROVIDER_CLOUDFLARE
                                ? 'Creates or updates A records for the domain (and www for an apex domain) via the Cloudflare API. Without a token, manual instructions are shown.'
                                : 'Create a PowerDNS zone with default A records when DNS management is configured.')
                            ->default(false),

                        Toggle::make('provision_database')
                            ->label('Create database & user')
                            ->helperText('Create a MySQL database and user with ALL privileges (password is shown once).')
                            ->default(false),
                    ])
                    ->columns(2),
            ]);
    }
}
