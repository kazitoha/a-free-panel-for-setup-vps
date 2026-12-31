<?php

namespace Tests\Unit\Services;

use App\Services\Operations\PackageUpdates;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PackageUpdatesTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = sys_get_temp_dir().'/panel-updates-'.bin2hex(random_bytes(6));
        mkdir($this->dir, 0755, true);

        Cache::flush();
    }

    protected function tearDown(): void
    {
        @unlink($this->dir.'/allowlist');
        @unlink($this->dir.'/agent');
        @unlink($this->dir.'/phpmyadmin/README');

        @rmdir($this->dir.'/phpmyadmin');
        @rmdir($this->dir);

        parent::tearDown();
    }

    public function test_it_parses_both_apt_upgradable_output_formats(): void
    {
        $service = $this->service();

        $packages = $service->parseUpgradable(<<<'TXT'
        Listing...
        base-files/noble-updates,noble-security,now 12ubuntu4.6 amd64 [upgradable from: 12ubuntu4.5]
        clamav-base/noble-security 1.5.5+dfsg-0ubuntu0.24.04.1 all [upgradable from: 1.5.4+dfsg-0ubuntu0.24.04.1]
        caddy/noble 2.9.0 amd64 [upgradable from: 2.8.4]
        some-package/noble 1.0 amd64 [installed,automatic]
        TXT);

        $this->assertSame([
            ['name' => 'base-files', 'source' => 'noble-updates', 'new' => '12ubuntu4.6', 'current' => '12ubuntu4.5'],
            ['name' => 'clamav-base', 'source' => 'noble-security', 'new' => '1.5.5+dfsg-0ubuntu0.24.04.1', 'current' => '1.5.4+dfsg-0ubuntu0.24.04.1'],
            ['name' => 'caddy', 'source' => 'noble', 'new' => '2.9.0', 'current' => '2.8.4'],
        ], $packages);
    }

    public function test_the_allowlist_ignores_comments_and_blank_lines(): void
    {
        $this->writeAllowlist(<<<'TXT'
        # panel upgrades
        caddy

        php8.4-*
        TXT);

        $service = $this->service();

        $this->assertSame(['caddy', 'php8.4-*'], $service->allowlistPatterns());
        $this->assertTrue($service->isAllowlisted('caddy'));
        $this->assertTrue($service->isAllowlisted('php8.4-fpm'));
        $this->assertFalse($service->isAllowlisted('nginx'));
    }

    public function test_a_missing_allowlist_allows_nothing(): void
    {
        config(['panel.upgrade_allowlist' => $this->dir.'/nope.allowlist']);

        $this->assertFalse($this->service()->isAllowlisted('caddy'));
    }

    public function test_the_installed_phpmyadmin_version_is_read_from_the_readme(): void
    {
        $this->writePhpMyAdmin('5.2.1');

        $this->assertSame('5.2.1', $this->service()->phpMyAdminVersion());
    }

    public function test_no_phpmyadmin_row_when_the_install_is_current(): void
    {
        $this->writePhpMyAdmin('5.2.3');
        $this->fakeVersionFeed('5.2.3');

        $this->assertSame([], $this->service()->phpMyAdminUpdate());
    }

    public function test_a_newer_phpmyadmin_release_becomes_an_upgradable_row(): void
    {
        $this->writePhpMyAdmin('5.2.1');
        $this->fakeVersionFeed('5.2.3');

        $this->assertSame([[
            'name' => 'phpmyadmin',
            'source' => 'tarball',
            'current' => '5.2.1',
            'new' => '5.2.3',
        ]], $this->service()->phpMyAdminUpdate());
    }

    public function test_phpmyadmin_upgrades_through_the_agent_with_the_latest_version(): void
    {
        $this->writePhpMyAdmin('5.2.1');
        $this->fakeVersionFeed('5.2.3');

        $this->assertSame(['phpmyadmin', '5.2.3'], $this->service()->agentArguments('phpmyadmin'));
    }

    public function test_allowlisted_packages_upgrade_through_apt(): void
    {
        $this->writeAllowlist("caddy\nmysql-server-*");

        $service = $this->service();

        $this->assertSame(['upgrade', 'caddy'], $service->agentArguments('caddy'));
        $this->assertSame(['upgrade', 'mysql-server-8.0'], $service->agentArguments('mysql-server-8.0'));
        $this->assertNull($service->agentArguments('nginx'));
        $this->assertNull($service->agentArguments('caddy; rm -rf /'));
    }

    public function test_packages_outside_the_allowlist_are_refused_before_the_agent_runs(): void
    {
        $this->writeAllowlist("caddy\nmysql-server-*");
        $this->writeAgent();

        $result = $this->service()->upgrade('nginx');

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('cannot be upgraded from the panel', $result['output']);
    }

    public function test_php_series_install_uses_the_agent(): void
    {
        $this->writeAgent();

        $this->assertTrue($this->service()->isAllowedPhpSeries('8.6'));
        $this->assertFalse($this->service()->isAllowedPhpSeries('8.6.1'));
        $this->assertTrue($this->service()->isAllowedPhpSeries('7.4'));
        $this->assertSame(['php-install', '8.6'], $this->service()->agentArguments('php8.6'));
        $this->assertSame(['php-install', '7.4'], $this->service()->agentArguments('php7.4'));
        $this->assertNull($this->service()->agentArguments('php7.4;id'));
    }

    public function test_php_series_uninstall_uses_a_strict_agent_command(): void
    {
        $this->writeAgent();

        $this->assertSame(['php-uninstall', '7.4'], $this->service()->agentArguments('php-uninstall-7.4'));
        $this->assertSame(['php-uninstall', '8.6'], $this->service()->agentArguments('php-uninstall-8.6'));
        $this->assertNull($this->service()->agentArguments('php-uninstall-7.4;id'));
    }

    public function test_it_parses_installed_php_versions(): void
    {
        $versions = $this->service()->parsePhpVersions("7.4\n8.3\n8.4\nnot-a-version\n8.2\n");

        $this->assertSame(['7.4', '8.2', '8.3', '8.4'], $versions);
    }

    public function test_php_input_is_normalized_to_a_series(): void
    {
        $service = $this->service();

        $this->assertSame('8.6', $service->normalizePhpSeries('8.6'));
        $this->assertSame('8.6', $service->normalizePhpSeries(' 8.6 '));
        $this->assertSame('8.6', $service->normalizePhpSeries('PHP 8.6'));
        $this->assertSame('8.6', $service->normalizePhpSeries('php8.6'));
        $this->assertSame('8.6', $service->normalizePhpSeries('8.6.1'));
        $this->assertSame('8.10', $service->normalizePhpSeries('8.10'));
        $this->assertSame('7.4', $service->normalizePhpSeries('7.4'));
        $this->assertSame('9.0', $service->normalizePhpSeries('9.0'));

        $this->assertNull($service->normalizePhpSeries(''));
        $this->assertNull($service->normalizePhpSeries('latest'));
    }

    public function test_php_availability_comes_from_the_cached_agent_output(): void
    {
        $this->writeAgent();

        Cache::flush();
        $this->assertNull($this->service()->availablePhpSeries());
        $this->assertNull($this->service()->phpSeriesAvailable('8.9'), 'Unknown availability must not block a valid request.');

        Cache::put('package.php.available', ['8.4', '8.5', '8.6']);

        $this->assertSame(['8.4', '8.5', '8.6'], $this->service()->availablePhpSeries());
        $this->assertTrue($this->service()->phpSeriesAvailable('8.6'));
        $this->assertFalse($this->service()->phpSeriesAvailable('8.9'));
    }

    private function service(): PackageUpdates
    {
        return app(PackageUpdates::class);
    }

    private function writeAgent(): void
    {
        $agent = $this->dir.'/agent';
        file_put_contents($agent, "#!/usr/bin/env bash\necho \"agent: $*\"\n");
        chmod($agent, 0755);

        config(['panel.upgrade_agent' => $agent]);
    }

    private function writeAllowlist(string $contents): void
    {
        file_put_contents($this->dir.'/allowlist', $contents."\n");

        config(['panel.upgrade_allowlist' => $this->dir.'/allowlist']);
    }

    private function writePhpMyAdmin(string $version): void
    {
        if (! is_dir($this->dir.'/phpmyadmin')) {
            mkdir($this->dir.'/phpmyadmin', 0755, true);
        }

        file_put_contents(
            $this->dir.'/phpmyadmin/README',
            "phpMyAdmin - Readme\n===================\n\nVersion {$version}\n\nA web interface for MySQL and MariaDB.\n",
        );

        config(['panel.phpmyadmin_path' => $this->dir.'/phpmyadmin']);
    }

    private function fakeVersionFeed(string $version): void
    {
        Http::fake([
            'www.phpmyadmin.net/*' => Http::response(['version' => $version]),
        ]);
    }
}
