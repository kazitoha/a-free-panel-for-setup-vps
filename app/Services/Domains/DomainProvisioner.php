<?php

namespace App\Services\Domains;

use App\Models\Domain;
use App\Services\Databases\DatabaseManager;
use App\Services\Dns\CloudflareClient;
use App\Services\Dns\PowerDnsClient;
use App\Services\Support\ActivityLogger;
use RuntimeException;

/**
 * One-click domain provisioning: document root, PowerDNS zone and MySQL
 * database + user. Every step is optional and safe to re-run.
 */
class DomainProvisioner
{
    public function __construct(
        private PowerDnsClient $dns,
        private CloudflareClient $cloudflare,
        private DatabaseManager $databases,
        private ActivityLogger $activity,
    ) {}

    public function dnsAvailable(): bool
    {
        return $this->dns->configured();
    }

    public function databasesAvailable(): bool
    {
        return $this->databases->available();
    }

    public function createDocumentRoot(Domain $domain): string
    {
        if ($domain->isProxy()) {
            throw new RuntimeException('Proxy domains do not have a document root.');
        }

        if (! $domain->hasValidDocumentRoot()) {
            throw new RuntimeException('The document root must be under '.implode(', ', (array) config('panel.domain_roots', ['/var/www'])).'.');
        }

        $path = '/'.trim((string) $domain->document_root, '/');
        $existed = is_dir($path);
        $hadFiles = $existed && (scandir($path) ?: []) !== ['.', '..'];

        if (! $existed && ! @mkdir($path, 0755, true) && ! is_dir($path)) {
            throw new RuntimeException("Could not create the document root: {$path}");
        }

        if (! $hadFiles && ! $domain->isProxy()) {
            if ($domain->type === Domain::TYPE_STATIC) {
                @file_put_contents($path.'/index.html', '<!doctype html><html><head><meta charset="utf-8"><title>'.e($domain->domain).'</title></head><body><h1>'.e($domain->domain).'</h1><p>It works!</p></body></html>');
            } elseif ($domain->type === Domain::TYPE_PHP) {
                @file_put_contents($path.'/index.php', "<?php\necho '<h1>'.htmlspecialchars('".addslashes($domain->domain)."', ENT_QUOTES).'</h1>';\n");
            }
        }

        $message = $hadFiles
            ? "Document root already exists: {$path}"
            : "Document root ready: {$path}";

        $this->activity->log('domain.docroot', $message, ['domain' => $domain->domain, 'path' => $path], subject: $domain);

        return $message;
    }

    /**
     * Provision DNS through the domain's selected provider.
     *
     * @return array{created: bool, message: string, zone: string}
     */
    public function provisionDns(Domain $domain): array
    {
        if ($domain->usesCloudflareDns()) {
            return $this->provisionCloudflareDns($domain);
        }

        return $this->createDnsZone($domain);
    }

    /**
     * Create or update the default A records through the Cloudflare API.
     * Without a token, return the manual records the admin must add.
     *
     * @return array{created: bool, message: string, zone: string}
     */
    public function provisionCloudflareDns(Domain $domain): array
    {
        $zone = $domain->domain;
        $ip = $this->serverIp();

        if (! $this->cloudflare->configured($domain->cloudflare_api_token)) {
            $message = $this->cloudflareInstructions($domain);

            $this->activity->log('domain.dns', 'Cloudflare DNS selected; API token missing, manual records required for '.$zone, [
                'domain' => $domain->domain,
                'provider' => Domain::DNS_PROVIDER_CLOUDFLARE,
                'server_ip' => $ip,
            ], subject: $domain);

            return ['created' => false, 'message' => $message, 'zone' => $zone];
        }

        if ($ip === null) {
            $message = "Cloudflare DNS for {$zone} is ready, but PANEL_SERVER_IP is not set so no A records were created.";

            return ['created' => false, 'message' => $message, 'zone' => $zone];
        }

        $result = $this->cloudflare->syncDomainRecords(
            $domain,
            $ip,
            (bool) $domain->cloudflare_proxied,
            $domain->cloudflare_api_token,
        );

        $domain->update(['cloudflare_zone_id' => $result['zone_id']]);

        $changes = array_merge(
            array_map(fn (string $name): string => "created {$name}", $result['created']),
            array_map(fn (string $name): string => "updated {$name}", $result['updated']),
        );

        $message = sprintf(
            'Cloudflare DNS zone %s %s%s → %s.',
            $result['zone_name'],
            $changes === [] ? 'already up to date' : implode(', ', $changes),
            $domain->cloudflare_proxied ? ' (proxied)' : ' (DNS only)',
            $ip,
        );

        $this->activity->log('domain.dns', $message, [
            'domain' => $domain->domain,
            'zone' => $result['zone_id'],
            'provider' => Domain::DNS_PROVIDER_CLOUDFLARE,
            'created' => $result['created'],
            'updated' => $result['updated'],
            'unchanged' => $result['unchanged'],
        ], subject: $domain);

        return ['created' => $changes !== [], 'message' => $message, 'zone' => $result['zone_name']];
    }

    public function cloudflareInstructions(Domain $domain): string
    {
        $ip = $this->serverIp() ?? 'this server IP';
        $records = "A @ → {$ip} and A www → {$ip}";

        if (! str_contains($domain->domain, '.')) {
            $records = "A → {$ip}";
        }

        return "Cloudflare DNS token is not configured for {$domain->domain}. Add these records in Cloudflare: {$records}, "
            .'use SSL/TLS mode Full (strict), or add a Cloudflare API token on the domain (or set CLOUDFLARE_API_TOKEN in .env) and run DNS setup again.';
    }

    /**
     * Create the PowerDNS zone and the default A records (apex + www).
     *
     * @return array{created: bool, message: string, zone: string}
     */
    public function createDnsZone(Domain $domain): array
    {
        $zone = $domain->domain;
        $existing = $this->dns->findZone($zone);

        if ($existing !== null) {
            $domain->update(['dns_zone' => $zone]);

            return ['created' => false, 'message' => "DNS zone {$zone} already exists.", 'zone' => $zone];
        }

        $this->dns->createZone($zone);

        $ip = $this->serverIp();

        if ($ip !== null) {
            $this->dns->addRecord($zone, '@', 'A', $ip, 3600);
            $this->dns->addRecord($zone, 'www', 'A', $ip, 3600);
        }

        $domain->update(['dns_zone' => $zone]);

        $message = $ip !== null
            ? "DNS zone {$zone} created with @ and www A records → {$ip}."
            : "DNS zone {$zone} created. Set PANEL_SERVER_IP in .env to add the default A records.";

        $this->activity->log('domain.dns', $message, ['domain' => $domain->domain, 'zone' => $zone], subject: $domain);

        return ['created' => true, 'message' => $message, 'zone' => $zone];
    }

    /**
     * Create a database and user, grant ALL on that database, and remember
     * the generated names on the domain. The password is returned once.
     *
     * @return array{created: bool, message: string, database: ?string, user: ?string, password: ?string}
     */
    public function createDatabase(Domain $domain): array
    {
        if ($domain->client_id !== null) {
            $client = $domain->client;

            if ($client !== null && ! $client->canAddDatabase()) {
                throw new RuntimeException("The client {$client->name} has reached its database limit.");
            }
        }

        if (! $this->databases->available()) {
            return [
                'created' => false,
                'message' => 'MySQL admin access is not configured (DB_ADMIN_USERNAME / DB_ADMIN_PASSWORD).',
                'database' => null,
                'user' => null,
                'password' => null,
            ];
        }

        $existingDatabases = array_column($this->databases->databases(), 'name');
        $existingUsers = array_column($this->databases->users(), 'name');

        $base = trim((string) preg_replace('/[^a-z0-9]+/', '_', strtolower($domain->domain)), '_');
        $database = 'db_'.substr($base, 0, 60);
        $user = 'usr_'.substr($base, 0, 28);

        $suffix = 1;

        while (in_array($database, $existingDatabases, true) || $this->databases->isProtectedDatabase($database)) {
            $database = 'db_'.substr($base, 0, 56).'_'.$suffix++;
        }

        $suffix = 1;

        while (in_array($user, $existingUsers, true) || $this->databases->isProtectedUser($user)) {
            $user = 'usr_'.substr($base, 0, 24).'_'.$suffix++;
        }

        $password = $this->generatePassword();

        $this->databases->createDatabase($database);
        $this->databases->createUser($user, $password);
        $this->databases->grantPrivileges($user, $database, ['ALL PRIVILEGES']);

        $domain->update([
            'database_name' => $database,
            'database_user' => $user,
        ]);

        $message = "Database {$database} and user {$user} created.";

        $this->activity->log('domain.database', $message, [
            'domain' => $domain->domain,
            'database' => $database,
            'user' => $user,
        ], subject: $domain);

        return [
            'created' => true,
            'message' => $message,
            'database' => $database,
            'user' => $user,
            'password' => $password,
        ];
    }

    public function serverIp(): ?string
    {
        $configured = trim((string) config('panel.server_ip'));

        if (filter_var($configured, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return $configured;
        }

        return null;
    }

    public function generatePassword(): string
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';
        $password = '';

        for ($i = 0; $i < 20; $i++) {
            $password .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        return $password;
    }
}
