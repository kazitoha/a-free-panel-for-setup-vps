<?php

namespace Tests\Feature;

use App\Models\Domain;
use App\Services\Domains\DomainMetrics;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class DomainMetricsTest extends TestCase
{
    use RefreshDatabase;

    private string $base;

    protected function setUp(): void
    {
        parent::setUp();

        $this->base = sys_get_temp_dir().'/panel-metrics-'.bin2hex(random_bytes(5));
        mkdir($this->base.'/www/example.com', 0755, true);
        mkdir($this->base.'/logs', 0755, true);

        config([
            'panel.domain_roots' => [$this->base.'/www'],
            'panel.caddy_log_dir' => $this->base.'/logs',
        ]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->base);
        parent::tearDown();
    }

    public function test_disk_usage_sums_files_in_the_site_directory(): void
    {
        file_put_contents($this->base.'/www/example.com/a.txt', str_repeat('a', 1000));
        file_put_contents($this->base.'/www/example.com/b.txt', str_repeat('b', 500));

        $domain = Domain::factory()->create([
            'domain' => 'example.com',
            'type' => Domain::TYPE_STATIC,
            'document_root' => $this->base.'/www/example.com',
        ]);

        $this->assertSame(1500, app(DomainMetrics::class)->diskUsage($domain));
    }

    public function test_traffic_usage_parses_caddy_json_log_lines_for_the_domain(): void
    {
        $log = [
            json_encode(['request' => ['host' => 'example.com'], 'size' => 1200]),
            json_encode(['request' => ['host' => 'www.example.com'], 'size' => 300]),
            json_encode(['request' => ['host' => 'other.com'], 'size' => 9999]),
            'not-json',
        ];

        file_put_contents($this->base.'/logs/example.com.log', implode("\n", $log)."\n");

        $domain = Domain::factory()->create(['domain' => 'example.com']);

        $this->assertSame(1500, app(DomainMetrics::class)->trafficUsage($domain));
    }

    public function test_refresh_updates_usage_and_raises_quota_incident(): void
    {
        file_put_contents($this->base.'/www/example.com/big.bin', str_repeat('x', 1024 * 1024 + 10));

        $domain = Domain::factory()->create([
            'domain' => 'example.com',
            'type' => Domain::TYPE_STATIC,
            'document_root' => $this->base.'/www/example.com',
            'disk_quota_mb' => 1,
        ]);

        $metrics = app(DomainMetrics::class);
        $metrics->refresh($domain);
        $domain->refresh();

        $this->assertGreaterThan(0, $domain->disk_used_bytes);
        $this->assertTrue($metrics->isOverQuota($domain));
        $this->assertDatabaseHas('incidents', ['key' => 'domain:'.$domain->getKey().':quota', 'type' => 'domain_quota']);
    }
}
