<?php

namespace Tests\Unit;

use App\Services\Operations\PackageUpdates;
use PHPUnit\Framework\TestCase;

class PackageUpdatesTest extends TestCase
{
    public function test_it_parses_upgradable_lines(): void
    {
        $raw = <<<'TXT'
            Listing...
            base-files/noble-updates,noble-security,now 12ubuntu4.6 amd64 [upgradable from: 12ubuntu4.5]
            caddy/noble,now 2.10.0 amd64 [upgradable from: 2.9.1]
            php8.4-cli/noble-updates,now 8.4.28-1 amd64 [upgradable from: 8.4.27-1]

            TXT;

        $packages = (new PackageUpdates)->parseUpgradable($raw);

        $this->assertSame([
            [
                'name' => 'base-files',
                'source' => 'noble-updates',
                'new' => '12ubuntu4.6',
                'current' => '12ubuntu4.5',
            ],
            [
                'name' => 'caddy',
                'source' => 'noble',
                'new' => '2.10.0',
                'current' => '2.9.1',
            ],
            [
                'name' => 'php8.4-cli',
                'source' => 'noble-updates',
                'new' => '8.4.28-1',
                'current' => '8.4.27-1',
            ],
        ], $packages);
    }

    public function test_it_returns_nothing_for_empty_output(): void
    {
        $this->assertSame([], (new PackageUpdates)->parseUpgradable("Listing...\n"));
    }

    public function test_it_rejects_bad_package_names(): void
    {
        $result = (new PackageUpdates)->upgrade('caddy; rm -rf /');

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('Invalid package name', $result['output']);
    }
}
