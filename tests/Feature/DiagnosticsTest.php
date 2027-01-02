<?php

namespace Tests\Feature;

use App\Models\Incident;
use App\Models\Site;
use App\Models\User;
use App\Services\Monitoring\DnsPropagationChecker;
use App\Services\Monitoring\NetworkDiagnostics;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class DiagnosticsTest extends TestCase
{
    use RefreshDatabase;

    public function test_dns_propagation_checker_compares_google_and_cloudflare_answers(): void
    {
        Http::fake(function (Request $request) {
            return Http::response([
                'Status' => 0,
                'Answer' => [['name' => 'example.com.', 'type' => 1, 'data' => '203.0.113.10']],
            ]);
        });

        $result = app(DnsPropagationChecker::class)->check('example.com', 'A');

        $this->assertTrue($result['consistent']);
        $this->assertCount(2, $result['resolvers']);
        $this->assertSame(['203.0.113.10'], $result['resolvers'][0]['records']);
    }

    public function test_dns_propagation_checker_flags_inconsistent_answers(): void
    {
        Http::fake(function (Request $request) {
            $data = str_contains($request->url(), 'cloudflare') ? '203.0.113.99' : '203.0.113.10';

            return Http::response(['Status' => 0, 'Answer' => [['data' => $data]]]);
        });

        $result = app(DnsPropagationChecker::class)->check('example.com', 'A');

        $this->assertFalse($result['consistent']);
    }

    public function test_diagnostics_validates_inputs(): void
    {
        $diagnostics = app(NetworkDiagnostics::class);

        $this->expectException(\RuntimeException::class);
        $diagnostics->port('not a host', 443);
    }

    public function test_port_checker_reports_an_open_local_port(): void
    {
        $server = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);

        if ($server === false) {
            $this->markTestSkipped('Could not open a local test socket.');
        }

        $name = stream_socket_get_name($server, false);
        $port = (int) substr((string) $name, strrpos((string) $name, ':') + 1);

        $result = app(NetworkDiagnostics::class)->port('127.0.0.1', $port);

        fclose($server);

        $this->assertTrue($result['open']);
        $this->assertNull($result['error']);
    }

    public function test_public_status_page_is_visible_without_login(): void
    {
        Site::query()->create(['name' => 'Main site', 'url' => 'https://example.test', 'type' => 'laravel', 'is_active' => true, 'last_check_ok' => true, 'last_checked_at' => now()]);
        Incident::query()->create([
            'key' => 'server:test',
            'type' => 'service',
            'severity' => 'warning',
            'title' => 'Test warning',
            'body' => 'secret internals',
            'started_at' => now(),
        ]);

        $this->get('/status')
            ->assertOk()
            ->assertSee('Main site')
            ->assertSee('Test warning')
            ->assertDontSee('secret internals');
    }

    public function test_admin_diagnostics_page_renders(): void
    {
        $this->actingAs(User::factory()->create());

        $this->get('/admin/diagnostics')->assertOk();
    }
}
