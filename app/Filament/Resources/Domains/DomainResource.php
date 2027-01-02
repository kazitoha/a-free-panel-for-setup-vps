<?php

namespace App\Filament\Resources\Domains;

use App\Filament\Resources\Domains\Pages\CreateDomain;
use App\Filament\Resources\Domains\Pages\EditDomain;
use App\Filament\Resources\Domains\Pages\ListDomains;
use App\Filament\Resources\Domains\Schemas\DomainForm;
use App\Filament\Resources\Domains\Tables\DomainsTable;
use App\Models\Domain;
use App\Models\DomainDeploy;
use App\Models\User;
use App\Services\Domains\DomainDeployer;
use App\Services\Domains\DomainManager;
use App\Services\Domains\DomainProvisioner;
use App\Services\Operations\PackageUpdates;
use App\Services\Support\ActivityLogger;
use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Throwable;
use UnitEnum;

class DomainResource extends Resource
{
    protected static ?string $model = Domain::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedGlobeAlt;

    protected static string|UnitEnum|null $navigationGroup = 'Sites';

    protected static ?string $navigationLabel = 'Domains';

    protected static ?int $navigationSort = 2;

    protected static ?string $recordTitleAttribute = 'domain';

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery();
        $user = auth()->user();

        if ($user instanceof User && $user->isClient()) {
            $query->where('client_id', $user->client_id ?? 0);
        }

        return $query;
    }

    public static function form(Schema $schema): Schema
    {
        return DomainForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return DomainsTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListDomains::route('/'),
            'create' => CreateDomain::route('/create'),
            'edit' => EditDomain::route('/{record}/edit'),
        ];
    }

    /**
     * Queue the regenerated Caddy fragment after a domain change and report
     * whether the change was queued or why it failed.
     */
    public static function queueSync(): void
    {
        try {
            $change = app(DomainManager::class)->sync((string) (auth()->user()?->email ?? 'panel'));
        } catch (Throwable $exception) {
            Notification::make()
                ->title('Domain saved, but the Caddy change could not be queued')
                ->body($exception->getMessage())
                ->danger()
                ->send();

            return;
        }

        Notification::make()
            ->title('Caddy configuration queued')
            ->body('Change #'.$change->getKey().' is applied by the scheduler within a minute: validate → backup → reload.')
            ->success()
            ->send();
    }

    /**
     * Run the optional one-click provisioning steps selected on the form.
     *
     * @param  array{document_root?: bool, dns?: bool, database?: bool}  $options
     */
    public static function provision(Domain $domain, array $options): void
    {
        $provisioner = app(DomainProvisioner::class);
        $messages = [];
        $errors = [];

        if (! empty($options['document_root'])) {
            try {
                $messages[] = $provisioner->createDocumentRoot($domain);
            } catch (Throwable $exception) {
                $errors[] = $exception->getMessage();
            }
        }

        if (! empty($options['dns'])) {
            try {
                if (! $domain->usesCloudflareDns() && ! $provisioner->dnsAvailable()) {
                    throw new \RuntimeException('PowerDNS is not connected yet. Open Setup and run the PowerDNS install again, or re-run deploy/install.sh on the server.');
                }

                $messages[] = $provisioner->provisionDns($domain)['message'];
            } catch (Throwable $exception) {
                $errors[] = $exception->getMessage();
            }
        }

        if (! empty($options['database'])) {
            try {
                if (! $provisioner->databasesAvailable()) {
                    throw new \RuntimeException('MySQL admin access is not configured (DB_ADMIN_USERNAME / DB_ADMIN_PASSWORD).');
                }

                $result = $provisioner->createDatabase($domain);

                if ($result['created']) {
                    $messages[] = "Database: {$result['database']} · User: {$result['user']} · Password: {$result['password']} (copy it now; it is not stored in plain text)";
                } else {
                    $messages[] = $result['message'];
                }
            } catch (Throwable $exception) {
                $errors[] = $exception->getMessage();
            }
        }

        if ($messages !== []) {
            Notification::make()
                ->title('Domain provisioning finished')
                ->body(implode("\n", $messages))
                ->success()
                ->send();
        }

        if ($errors !== []) {
            Notification::make()
                ->title('Some provisioning steps failed')
                ->body(implode("\n", $errors))
                ->danger()
                ->send();
        }
    }

    /**
     * @return list<string>
     */
    public static function phpVersionOptions(): array
    {
        $service = app(PackageUpdates::class);
        $versions = $service->phpVersions();
        $current = $service->currentPhpSeries();

        if ($versions === [] && $current !== null) {
            $versions = [$current];
        }

        return array_values($versions);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function normalizeData(array $data): array
    {
        $type = (string) ($data['type'] ?? Domain::TYPE_LARAVEL);

        $data['domain'] = Str::lower(trim((string) ($data['domain'] ?? '')));

        $appRoot = trim((string) ($data['app_root'] ?? ''));

        $data['app_root'] = $appRoot === '' ? null : '/'.trim($appRoot, '/');

        foreach (['deploy_command', 'pre_deploy_command', 'post_deploy_command', 'rollback_command'] as $field) {
            $value = trim((string) ($data[$field] ?? ''));
            $data[$field] = $value === '' ? null : $value;
        }

        $healthUrl = trim((string) ($data['health_check_url'] ?? ''));
        $data['health_check_url'] = $healthUrl === '' ? null : $healthUrl;

        foreach (['disk_quota_mb', 'traffic_quota_mb'] as $limitField) {
            $limit = $data[$limitField] ?? null;
            $data[$limitField] = $limit === null || $limit === '' ? null : max(1, (int) $limit);
        }

        $data['auto_deploy_enabled'] = (bool) ($data['auto_deploy_enabled'] ?? false);
        $deployBranch = trim((string) ($data['deploy_branch'] ?? ''));
        $data['deploy_branch'] = $deployBranch === '' ? null : $deployBranch;

        $strategy = (string) ($data['release_strategy'] ?? Domain::RELEASE_STRATEGY_IN_PLACE);
        $data['release_strategy'] = array_key_exists($strategy, Domain::releaseStrategies())
            ? $strategy
            : Domain::RELEASE_STRATEGY_IN_PLACE;

        $data['scheduler_enabled'] = $type === Domain::TYPE_LARAVEL && (bool) ($data['scheduler_enabled'] ?? false);

        $data['queue_worker_enabled'] = $type === Domain::TYPE_LARAVEL && (bool) ($data['queue_worker_enabled'] ?? false);

        $provider = (string) ($data['dns_provider'] ?? Domain::DNS_PROVIDER_LOCAL);
        $data['dns_provider'] = array_key_exists($provider, Domain::dnsProviders())
            ? $provider
            : Domain::DNS_PROVIDER_LOCAL;

        $data['cloudflare_proxied'] = $data['dns_provider'] === Domain::DNS_PROVIDER_CLOUDFLARE
            && (bool) ($data['cloudflare_proxied'] ?? false);

        $cloudflareZoneId = trim((string) ($data['cloudflare_zone_id'] ?? ''));
        $data['cloudflare_zone_id'] = $cloudflareZoneId === '' ? null : $cloudflareZoneId;

        $cloudflareToken = trim((string) ($data['cloudflare_api_token'] ?? ''));
        unset($data['cloudflare_api_token']);

        if ($cloudflareToken !== '') {
            $data['cloudflare_api_token'] = $cloudflareToken;
        }

        if ($type === Domain::TYPE_PROXY) {
            $data['document_root'] = null;
            $data['php_version'] = null;
            $data['proxy_target'] = trim((string) ($data['proxy_target'] ?? '')) ?: null;
        } else {
            $data['proxy_target'] = null;
            $data['document_root'] = '/'.trim((string) ($data['document_root'] ?? ''), '/');

            if (! in_array($type, [Domain::TYPE_LARAVEL, Domain::TYPE_PHP], true)) {
                $data['php_version'] = null;
            }
        }

        return $data;
    }

    public static function queueDeploy(Domain $domain): void
    {
        app(DomainDeployer::class)->request(
            $domain,
            (string) (auth()->user()?->email ?? 'panel'),
            app(ActivityLogger::class),
        );

        Notification::make()
            ->title('Deploy queued')
            ->body('The scheduler runs the deploy command within a minute and records the output on this domain.')
            ->success()
            ->send();
    }

    public static function queueRollback(Domain $domain, DomainDeploy $deploy): void
    {
        try {
            app(DomainDeployer::class)->requestRollback(
                $domain,
                $deploy,
                (string) (auth()->user()?->email ?? 'panel'),
                app(ActivityLogger::class),
            );
        } catch (Throwable $exception) {
            Notification::make()
                ->title('Rollback could not be queued')
                ->body($exception->getMessage())
                ->danger()
                ->send();

            return;
        }

        Notification::make()
            ->title('Rollback queued')
            ->body('The scheduler rolls back '.$domain->domain.' within a minute and records the output.')
            ->success()
            ->send();
    }
}
