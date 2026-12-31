<?php

namespace Tests\Feature;

use App\Services\Connect\ServerInventory;
use App\Services\Databases\DatabaseManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Mockery\MockInterface;
use Tests\TestCase;

class ConnectInventoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_compare_marks_matching_values_and_lists_missing_items(): void
    {
        $inventory = app(ServerInventory::class);

        $rows = $inventory->compare([
            'app_commit' => 'abc1234',
            'laravel' => '13.45.0',
            'php' => '8.4.29',
            'mysql' => '8.0.46',
            'os' => 'Ubuntu 24.04',
            'databases' => ['app_db', 'blog_db'],
            'folders' => ['/var/www/app'],
            'domains' => ['example.com'],
        ], [
            'app_commit' => 'abc1234',
            'laravel' => '13.45.0',
            'php' => '8.4.29',
            'mysql' => '8.0.46',
            'os' => 'Ubuntu 24.04',
            'databases' => ['app_db'],
            'folders' => ['/var/www/app'],
            'domains' => ['example.com'],
        ]);

        $byLabel = collect($rows)->keyBy('label');

        $this->assertSame('match', $byLabel['PHP']['status']);
        $this->assertSame('match', $byLabel['Panel version (git commit)']['status']);

        $databases = $byLabel['Databases'];
        $this->assertSame('diff', $databases['status']);
        $this->assertSame('app_db, blog_db', $databases['self']);
        $this->assertSame('app_db', $databases['peer']);
        $this->assertSame('Only on this server: blog_db', $databases['detail']);

        $folders = $byLabel['Shared folders'];
        $this->assertSame('match', $folders['status']);
        $this->assertSame('/var/www/app', $folders['self']);
    }

    public function test_compare_treats_missing_and_empty_values_as_differences(): void
    {
        $rows = app(ServerInventory::class)->compare(
            ['mysql' => null, 'databases' => [], 'folders' => [], 'domains' => []],
            ['mysql' => '8.0.46', 'databases' => ['app_db'], 'folders' => [], 'domains' => []],
        );

        $byLabel = collect($rows)->keyBy('label');

        $this->assertSame('—', $byLabel['MySQL']['self']);
        $this->assertSame('8.0.46', $byLabel['MySQL']['peer']);
        $this->assertSame('diff', $byLabel['MySQL']['status']);
        $this->assertSame('—', $byLabel['Databases']['self']);
        $this->assertSame('app_db', $byLabel['Databases']['peer']);
        $this->assertSame('diff', $byLabel['Databases']['status']);
        $this->assertSame('match', $byLabel['Shared folders']['status']);
    }

    public function test_inventory_build_lists_unprotected_databases_and_site_folders(): void
    {
        $base = sys_get_temp_dir().'/panel-connect-inventory-'.bin2hex(random_bytes(6));
        mkdir($base.'/site-a', 0755, true);
        mkdir($base.'/site-b', 0755, true);
        file_put_contents($base.'/readme.txt', 'not a folder');

        $this->mock(DatabaseManager::class, function (MockInterface $mock): void {
            $mock->shouldReceive('available')->andReturnTrue();
            $mock->shouldReceive('databases')->andReturn([
                ['name' => 'app_db', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'tables' => 4, 'bytes' => 1024, 'protected' => false],
                ['name' => 'vps_panel', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'tables' => 8, 'bytes' => 4096, 'protected' => true],
            ]);
        });

        config(['panel.domain_roots' => [$base]]);

        $inventory = app(ServerInventory::class)->build();

        $this->assertSame(['app_db'], $inventory['databases']);
        $this->assertSame([$base.'/site-a', $base.'/site-b'], $inventory['folders']);
        $this->assertSame(PHP_VERSION, $inventory['php']);
        $this->assertArrayHasKey('laravel', $inventory);
        $this->assertArrayHasKey('os', $inventory);

        File::deleteDirectory($base);
    }
}
