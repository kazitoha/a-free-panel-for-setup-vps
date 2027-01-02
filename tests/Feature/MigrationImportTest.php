<?php

namespace Tests\Feature;

use App\Models\Domain;
use App\Services\Operations\MigrationImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MigrationImportTest extends TestCase
{
    use RefreshDatabase;

    public function test_csv_import_creates_inactive_domains_and_skips_invalid_rows(): void
    {
        Domain::factory()->create(['domain' => 'existing.example.com']);
        $csv = "domain,type,document_root,php_version,active\n"
            ."new.example.com,php,/var/www/new.example.com,8.4,0\n"
            ."existing.example.com,static,/var/www/existing.example.com,,0\n"
            ."bad domain,php,/var/www/bad,,0\n"
            ."badroot.example.com,php,/etc/passwd,8.4,0\n";

        $result = app(MigrationImporter::class)->importCsv($csv, 'admin@example.com');

        $this->assertSame(1, $result['imported']);
        $this->assertSame(3, $result['skipped']);
        $this->assertCount(2, $result['errors']);

        $domain = Domain::query()->where('domain', 'new.example.com')->firstOrFail();
        $this->assertFalse($domain->is_active);
        $this->assertSame('8.4', $domain->php_version);
    }

    public function test_ispconfig_sql_extractor_reads_domains_soa_and_rr_rows(): void
    {
        $sql = <<<'SQL'
INSERT INTO `web_domain` (`domain_id`, `domain`, `document_root`, `php`, `php_fpm_version`, `active`) VALUES
(1, 'alpha.example.com', '/var/www/alpha.example.com', 'php', '8.3', 'y'),
(2, 'beta.example.com', '/var/www/beta.example.com', 'no', NULL, 'n');
INSERT INTO `dns_soa` (`id`, `origin`, `ns`, `mbox`) VALUES (10, 'alpha.example.com.', 'ns1.alpha.example.com.', 'hostmaster.alpha.example.com.');
INSERT INTO `dns_rr` (`id`, `zone`, `name`, `type`, `data`, `aux`, `ttl`, `active`) VALUES
(5, 10, 'www', 'A', '203.0.113.10', 0, 3600, 'y'),
(6, 10, '@', 'MX', 'mail.alpha.example.com.', 10, 3600, 'y');
SQL;

        $parsed = app(MigrationImporter::class)->extractIspConfig($sql);

        $this->assertCount(2, $parsed['domains']);
        $this->assertSame('alpha.example.com', $parsed['domains'][0]['domain']);
        $this->assertSame('8.3', $parsed['domains'][0]['php_fpm_version']);
        $this->assertNull($parsed['domains'][1]['php_fpm_version']);
        $this->assertSame('alpha.example.com.', $parsed['soa'][0]['origin']);
        $this->assertCount(2, $parsed['rr']);
        $this->assertSame('203.0.113.10', $parsed['rr'][0]['data']);
    }

    public function test_ispconfig_import_creates_domains_inactive_without_powerdns(): void
    {
        config(['panel.pdns_api_url' => '', 'panel.pdns_api_key' => '']);

        $sql = "INSERT INTO `web_domain` (`domain_id`, `domain`, `document_root`, `php`, `active`) VALUES (1, 'alpha.example.com', '/var/www/alpha.example.com', 'php', 'y');";

        $result = app(MigrationImporter::class)->importIspConfigSql($sql, 'admin@example.com');

        $this->assertSame(1, $result['domains_imported']);
        $this->assertSame(0, $result['domains_skipped']);
        $this->assertContains('PowerDNS is not connected; DNS records were skipped.', $result['errors']);

        $domain = Domain::query()->where('domain', 'alpha.example.com')->firstOrFail();
        $this->assertFalse($domain->is_active);
        $this->assertSame(Domain::TYPE_PHP, $domain->type);
    }
}
