<?php

namespace App\Services\Domains;

use App\Models\CaddyConfigChange;
use App\Models\Domain;
use App\Services\Hosting\CaddyConfig;
use RuntimeException;

class DomainManager
{
    /**
     * The single Caddy fragment owned by the Domains page. It is imported by
     * the main Caddyfile and overwritten whenever a domain changes.
     */
    public const MANAGED_FILE = 'panel-domains.caddy';

    public const IMPORT_LINE = 'import panel-domains.caddy';

    public function __construct(private CaddyConfig $config) {}

    public function managedPath(): string
    {
        return $this->config->directory().DIRECTORY_SEPARATOR.self::MANAGED_FILE;
    }

    /**
     * Render the managed Caddy fragment for every active domain.
     */
    public function render(): string
    {
        $blocks = Domain::query()
            ->where('is_active', true)
            ->orderBy('domain')
            ->get()
            ->map(fn (Domain $domain): string => $this->block($domain))
            ->all();

        $header = "# Managed by the VPS Panel — Domains page.\n"
            ."# Do not edit by hand; changes are overwritten when a domain is saved.\n";

        if ($blocks === []) {
            return $header;
        }

        return $header."\n".implode("\n", $blocks)."\n";
    }

    public function block(Domain $domain): string
    {
        $host = (string) $domain->domain;

        if (preg_match('/^(?=.{1,253}$)(?!-)[a-z0-9-]{1,63}(?<!-)(\.(?!-)[a-z0-9-]{1,63}(?<!-))+$/', $host) !== 1) {
            throw new RuntimeException("Invalid domain name: {$host}");
        }

        $tlsLine = '';
        $logLines = $this->logLines($domain);

        if ($domain->usesCustomSsl()) {
            $tlsLine = "    tls /etc/caddy/certs/{$host}.crt /etc/caddy/certs/{$host}.key\n";
        }

        if ($domain->isProxy()) {
            $target = (string) $domain->proxy_target;

            if (preg_match('~^https?://[^\s{}"\'#;]+$~', $target) !== 1) {
                throw new RuntimeException("Invalid proxy target for {$host}.");
            }

            return <<<CADDY
{$host} {
    encode zstd gzip
{$tlsLine}    reverse_proxy {$target}
{$logLines}}
CADDY;
        }

        if (! $domain->hasValidDocumentRoot()) {
            throw new RuntimeException("Document root for {$host} must be under ".implode(', ', (array) config('panel.domain_roots', ['/var/www'])).'.');
        }

        $root = '/'.trim((string) $domain->document_root, '/');
        $lines = [
            "{$host} {",
            '    encode zstd gzip',
        ];

        if ($tlsLine !== '') {
            $lines[] = rtrim($tlsLine);
        }

        $lines[] = "    root * {$root}";

        if ($domain->usesPhp()) {
            $lines[] = '    php_fastcgi '.$domain->fpmSocket();
        }

        $lines[] = '    file_server';

        if ($logLines !== '') {
            $lines[] = rtrim($logLines);
        }

        $lines[] = '}';

        return implode("\n", $lines);
    }

    private function logLines(Domain $domain): string
    {
        if (! filter_var(config('panel.caddy_access_logs', true), FILTER_VALIDATE_BOOL)) {
            return '';
        }

        $host = (string) $domain->domain;

        if (preg_match('/^[a-z0-9.-]+$/', $host) !== 1) {
            return '';
        }

        $directory = rtrim((string) config('panel.caddy_log_dir', '/var/log/caddy'), '/');

        return "    log {\n"
            ."        output file {$directory}/{$host}.log {\n"
            ."            roll_size 10mb\n"
            ."            roll_keep 5\n"
            ."        }\n"
            ."        format json\n"
            ."    }\n";
    }

    /**
     * Queue the regenerated fragment and make sure the main Caddyfile imports
     * it. The managed fragment is queued first so the import line can only be
     * applied after the file exists.
     */
    public function sync(string $requestedBy): CaddyConfigChange
    {
        $change = $this->config->requestOrReplace(
            $this->managedPath(),
            $this->render(),
            $requestedBy,
        );

        $this->ensureImport($requestedBy);

        return $change;
    }

    private function ensureImport(string $requestedBy): void
    {
        $caddyfile = $this->config->validate($this->config->directory().DIRECTORY_SEPARATOR.'Caddyfile');

        $contents = $this->config->read($caddyfile);

        if (preg_match('/^[ \t]*import[ \t]+(?:\/etc\/caddy\/)?panel-domains\.caddy[ \t]*$/m', $contents) === 1) {
            return;
        }

        if ($this->config->pendingFor($caddyfile) !== null) {
            return;
        }

        $updated = rtrim($contents)
            ."\n\n# VPS Panel — managed domains\n"
            .self::IMPORT_LINE."\n";

        $this->config->request($caddyfile, $updated, $requestedBy);
    }
}
