<?php

namespace Tests\Feature;

use App\Models\Incident;
use App\Models\Site;
use App\Services\Alerting\AlertService;
use App\Services\Monitoring\SiteChecker;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MonitoringDepthTest extends TestCase
{
    use RefreshDatabase;

    private function site(array $attributes = []): Site
    {
        return Site::query()->create(array_merge([
            'name' => 'Example',
            'url' => 'https://example.com',
            'type' => 'laravel',
            'server' => 'vps-1',
            'is_active' => true,
            'notifications_enabled' => false,
        ], $attributes));
    }

    public function test_http_check_sends_custom_method_headers_and_body(): void
    {
        Http::fake([
            'https://example.com/api' => Http::response('{"status":"ok"}', 201),
        ]);

        $site = $this->site([
            'url' => 'https://example.com/api',
            'method' => 'POST',
            'expected_status' => 201,
            'keyword' => 'status',
            'request_headers' => ['Authorization' => 'Bearer abc', 'X-Test' => '1'],
            'request_body' => '{"ping":true}',
        ]);

        $result = app(SiteChecker::class)->checkSite($site);

        $this->assertTrue($result['ok']);
        $this->assertSame(201, $result['code']);

        Http::assertSent(function ($request): bool {
            return $request->method() === 'POST'
                && $request->url() === 'https://example.com/api'
                && $request->hasHeader('Authorization', 'Bearer abc')
                && $request->hasHeader('X-Test', '1')
                && $request->body() === '{"ping":true}';
        });
    }

    public function test_keyword_missing_or_present_marks_the_check_failed(): void
    {
        Http::fake([
            '*' => Http::response('<html>Maintenance</html>', 200),
        ]);

        $checker = app(SiteChecker::class);

        $missing = $checker->checkSite($this->site(['keyword' => 'Welcome']));
        $this->assertFalse($missing['ok']);
        $this->assertStringContainsString('was not found', (string) $missing['error']);

        $absentFound = $checker->checkSite($this->site(['keyword' => 'Maintenance', 'keyword_absent' => true]));
        $this->assertFalse($absentFound['ok']);

        $absentOk = $checker->checkSite($this->site(['keyword' => 'Welcome', 'keyword_absent' => true]));
        $this->assertTrue($absentOk['ok']);
    }

    public function test_expected_status_must_match_exactly(): void
    {
        Http::fake([
            '*' => Http::response('ok', 503),
        ]);

        $checker = app(SiteChecker::class);

        $this->assertFalse($checker->checkSite($this->site())['ok']);
        $this->assertTrue($checker->checkSite($this->site(['expected_status' => 503]))['ok']);
    }

    public function test_tcp_check_succeeds_against_a_listening_socket(): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);

        $this->assertNotFalse($server, $errstr ?: 'could not open test socket');

        $address = stream_socket_get_name($server, false);
        $port = (int) substr((string) $address, strrpos((string) $address, ':') + 1);

        try {
            $site = $this->site([
                'url' => '127.0.0.1',
                'check_type' => Site::CHECK_TCP,
                'port' => $port,
            ]);

            $result = app(SiteChecker::class)->checkSite($site);

            $this->assertTrue($result['ok']);
            $this->assertSame(200, $result['code']);
            $this->assertNull($result['error']);
        } finally {
            fclose($server);
        }
    }

    public function test_tcp_check_fails_when_nothing_is_listening(): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        $address = stream_socket_get_name($server, false);
        $port = (int) substr((string) $address, strrpos((string) $address, ':') + 1);
        fclose($server);

        $site = $this->site([
            'url' => '127.0.0.1',
            'check_type' => Site::CHECK_TCP,
            'port' => $port,
        ]);

        $result = app(SiteChecker::class)->checkSite($site);

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('TCP 127.0.0.1:', (string) $result['error']);
    }

    public function test_slow_site_raises_and_resolves_a_warning_incident(): void
    {
        $alerts = app(AlertService::class);
        $site = $this->site(['response_threshold_ms' => 500, 'notifications_enabled' => true]);

        $alerts->siteChecked($site, true, [
            'code' => 200,
            'ms' => 900,
            'error' => null,
            'ssl' => null,
            'ok' => true,
        ]);

        $incident = Incident::query()->where('key', "site:{$site->id}:slow")->sole();
        $this->assertTrue($incident->isOpen());
        $this->assertSame('warning', $incident->severity);

        $alerts->siteChecked($site, true, [
            'code' => 200,
            'ms' => 200,
            'error' => null,
            'ssl' => null,
            'ok' => true,
        ]);

        $this->assertFalse($incident->refresh()->isOpen());
    }

    public function test_sites_check_command_stores_keyword_failure_state(): void
    {
        Http::fake([
            'https://example.com/*' => Http::response('nothing here', 200),
        ]);

        $site = $this->site(['keyword' => 'expected text', 'url' => 'https://example.com/check']);

        $this->artisan('sites:check')->assertSuccessful();

        $site->refresh();

        $this->assertFalse($site->last_check_ok);
        $this->assertFalse($site->isUp());
        $this->assertSame(200, $site->last_status_code);
        $this->assertStringContainsString('expected text', (string) $site->last_error);
    }
}
