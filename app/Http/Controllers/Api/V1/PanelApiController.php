<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Domain;
use App\Services\Databases\DatabaseManager;
use App\Services\Dns\DnsManager;
use App\Services\Dns\PowerDnsClient;
use App\Services\Domains\DomainBackupManager;
use App\Services\Domains\DomainDeployer;
use App\Services\Domains\DomainMetrics;
use App\Services\Hosting\SslInspector;
use App\Services\Support\ActivityLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

class PanelApiController extends Controller
{
    public function __construct(private ActivityLogger $activity) {}

    public function status(DomainMetrics $metrics): JsonResponse
    {
        $load = sys_getloadavg();

        return response()->json([
            'ok' => true,
            'app' => 'VPS Panel',
            'version' => trim((string) @file_get_contents(base_path('VERSION'))) ?: null,
            'php' => PHP_VERSION,
            'domains' => Domain::query()->count(),
            'active_domains' => Domain::query()->where('is_active', true)->count(),
            'load' => $load ? array_map(fn ($value) => round((float) $value, 2), $load) : null,
            'memory_used_mb' => (int) round(memory_get_usage(true) / 1048576),
            'metrics' => [
                'domains_updated_at' => Domain::query()->max('metrics_updated_at'),
                'over_quota' => Domain::query()->get()->filter(fn (Domain $domain): bool => $metrics->isOverQuota($domain))->pluck('domain')->values()->all(),
            ],
        ]);
    }

    public function domains(): JsonResponse
    {
        return response()->json([
            'ok' => true,
            'data' => Domain::query()->orderBy('domain')->get()->map(fn (Domain $domain): array => $this->domainPayload($domain))->all(),
        ]);
    }

    public function showDomain(Domain $domain): JsonResponse
    {
        return response()->json(['ok' => true, 'data' => $this->domainPayload($domain)]);
    }

    public function deploy(Request $request, Domain $domain, DomainDeployer $deployer): JsonResponse
    {
        if (trim((string) $domain->deploy_command) === '') {
            return response()->json(['ok' => false, 'message' => 'This domain has no deploy command configured.'], 422);
        }

        $actor = 'api:'.$this->tokenName($request);
        $deployer->request($domain, $actor, $this->activity);

        return response()->json(['ok' => true, 'message' => 'Deploy queued.', 'status' => 'queued'], 202);
    }

    public function dnsRecords(Domain $domain, DnsManager $dns): JsonResponse
    {
        if (! $dns->configured($domain)) {
            return response()->json(['ok' => false, 'message' => 'DNS provider is not configured for this domain.'], 409);
        }

        return response()->json([
            'ok' => true,
            'zone' => $dns->zone($domain),
            'provider' => $dns->isCloudflare($domain) ? 'cloudflare' : 'powerdns',
            'data' => $dns->records($domain),
        ]);
    }

    public function dnsStore(Request $request, Domain $domain, DnsManager $dns): JsonResponse
    {
        if (! $dns->configured($domain)) {
            return response()->json(['ok' => false, 'message' => 'DNS provider is not configured for this domain.'], 409);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:253'],
            'type' => ['required', 'string', 'in:'.implode(',', PowerDnsClient::RECORD_TYPES)],
            'content' => ['required', 'string', 'max:2000'],
            'ttl' => ['nullable', 'integer', 'min:60', 'max:86400'],
            'priority' => ['nullable', 'integer', 'min:0', 'max:65535'],
        ]);

        try {
            $status = $dns->ensureRecord(
                $domain,
                $validated['name'],
                $validated['type'],
                $validated['content'],
                (int) ($validated['ttl'] ?? 3600),
                isset($validated['priority']) ? (int) $validated['priority'] : null,
            );

            $this->activity->log('api.dns.create', "API added {$validated['type']} record to {$domain->domain}", [
                'name' => $validated['name'],
                'type' => $validated['type'],
            ], subject: $domain, actor: 'api:'.$this->tokenName($request));

            return response()->json(['ok' => true, 'status' => $status], $status === 'created' ? 201 : 200);
        } catch (Throwable $exception) {
            return response()->json(['ok' => false, 'message' => $exception->getMessage()], 422);
        }
    }

    public function dnsDestroy(Request $request, Domain $domain, DnsManager $dns, PowerDnsClient $powerDns): JsonResponse
    {
        if ($dns->isCloudflare($domain)) {
            return response()->json(['ok' => false, 'message' => 'Deleting Cloudflare records from the API is not supported yet.'], 422);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:253'],
            'type' => ['required', 'string', 'in:'.implode(',', PowerDnsClient::RECORD_TYPES)],
            'content' => ['required', 'string', 'max:2000'],
        ]);

        if ($validated['type'] === 'SOA') {
            return response()->json(['ok' => false, 'message' => 'The SOA record cannot be deleted.'], 422);
        }

        try {
            $powerDns->deleteRecord($dns->zone($domain), $validated['name'], $validated['type'], $validated['content']);

            $this->activity->log('api.dns.delete', "API deleted {$validated['type']} record from {$domain->domain}", [
                'name' => $validated['name'],
                'type' => $validated['type'],
            ], subject: $domain, actor: 'api:'.$this->tokenName($request));

            return response()->json(['ok' => true]);
        } catch (Throwable $exception) {
            return response()->json(['ok' => false, 'message' => $exception->getMessage()], 422);
        }
    }

    public function databases(DatabaseManager $databases): JsonResponse
    {
        if (! $databases->available()) {
            return response()->json(['ok' => false, 'message' => 'MySQL admin access is not configured.'], 409);
        }

        return response()->json([
            'ok' => true,
            'data' => array_map(fn (array $db): array => [
                'name' => $db['name'],
                'charset' => $db['charset'],
                'tables' => $db['tables'],
                'bytes' => $db['bytes'],
                'protected' => $db['protected'],
            ], $databases->databases()),
        ]);
    }

    public function storeDatabase(Request $request, DatabaseManager $databases): JsonResponse
    {
        if (! $databases->available()) {
            return response()->json(['ok' => false, 'message' => 'MySQL admin access is not configured.'], 409);
        }

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9_]+$/'],
            'charset' => ['nullable', 'string', 'in:'.implode(',', array_keys(DatabaseManager::COLLATIONS))],
        ]);

        try {
            $databases->createDatabase($validated['name'], (string) ($validated['charset'] ?? 'utf8mb4'));

            $this->activity->log('api.database.create', "API created database {$validated['name']}", [
                'database' => $validated['name'],
            ], actor: 'api:'.$this->tokenName($request));

            return response()->json(['ok' => true, 'database' => $validated['name']], 201);
        } catch (Throwable $exception) {
            return response()->json(['ok' => false, 'message' => $exception->getMessage()], 422);
        }
    }

    public function ssl(Domain $domain, SslInspector $inspector): JsonResponse
    {
        $result = $inspector->inspectDomain((string) $domain->domain);

        return response()->json([
            'ok' => true,
            'domain' => $domain->domain,
            'mode' => $domain->ssl_mode,
            'data' => $result,
        ]);
    }

    public function backup(Request $request, Domain $domain, DomainBackupManager $backups): JsonResponse
    {
        try {
            $backup = $backups->request($domain, 'api:'.$this->tokenName($request));

            return response()->json(['ok' => true, 'id' => $backup->getKey(), 'status' => $backup->status], 202);
        } catch (Throwable $exception) {
            return response()->json(['ok' => false, 'message' => $exception->getMessage()], 422);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function domainPayload(Domain $domain): array
    {
        $metrics = app(DomainMetrics::class);

        return [
            'domain' => $domain->domain,
            'type' => $domain->type,
            'is_active' => $domain->is_active,
            'document_root' => $domain->document_root,
            'app_root' => $domain->app_root,
            'php_version' => $domain->php_version,
            'proxy_target' => $domain->proxy_target,
            'dns_provider' => $domain->dns_provider,
            'dns_zone' => $domain->dns_zone,
            'ssl_mode' => $domain->ssl_mode,
            'database' => $domain->database_name,
            'deploy_status' => $domain->deploy_status,
            'disk_used_bytes' => $domain->disk_used_bytes,
            'disk_quota_mb' => $domain->disk_quota_mb,
            'traffic_used_bytes' => $domain->traffic_used_bytes,
            'traffic_quota_mb' => $domain->traffic_quota_mb,
            'over_quota' => $metrics->isOverQuota($domain),
        ];
    }

    private function tokenName(Request $request): string
    {
        $token = $request->attributes->get('api_token');

        return $token?->name ? (string) $token->name : 'token';
    }
}
