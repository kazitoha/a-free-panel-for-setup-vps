<?php

namespace Tests\Feature;

use App\Filament\Auth\Login;
use App\Filament\Pages\SecuritySettings;
use App\Models\ActivityLog;
use App\Models\User;
use App\Services\Security\PanelSecurity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;
use Tests\TestCase;

class AdminSecurityTest extends TestCase
{
    use RefreshDatabase;

    private function requestFrom(string $ip): self
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip]);
    }

    public function test_panel_responses_include_security_headers(): void
    {
        $this->get('/admin/login')
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
            ->assertHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=()')
            ->assertHeader('Content-Security-Policy', "frame-ancestors 'self'")
            ->assertHeaderMissing('Strict-Transport-Security');

        $this->get('https://localhost/admin/login')
            ->assertOk()
            ->assertHeader('Strict-Transport-Security', 'max-age=31536000');
    }

    public function test_every_ip_can_reach_the_login_page_when_the_allowlist_is_empty(): void
    {
        $this->requestFrom('198.51.100.7')
            ->get('/admin/login')
            ->assertOk();
    }

    public function test_an_unlisted_ip_is_blocked_from_the_panel(): void
    {
        app(PanelSecurity::class)->saveAllowedIps('203.0.113.5');

        $this->requestFrom('198.51.100.7')
            ->get('/admin/login')
            ->assertForbidden();

        $this->assertDatabaseHas('activity_logs', [
            'event' => 'security.ip_blocked',
            'ip_address' => '198.51.100.7',
        ]);
    }

    public function test_the_server_itself_can_reach_the_panel_while_the_allowlist_is_enabled(): void
    {
        app(PanelSecurity::class)->saveAllowedIps('203.0.113.5');

        $this->requestFrom('127.0.0.1')
            ->get('/admin/login')
            ->assertOk();

        $this->requestFrom('::1')
            ->get('/admin/login')
            ->assertOk();
    }

    public function test_a_listed_ip_can_reach_the_panel(): void
    {
        app(PanelSecurity::class)->saveAllowedIps("203.0.113.0/24\n2001:db8::/32");

        $this->requestFrom('203.0.113.42')
            ->get('/admin/login')
            ->assertOk();

        $this->requestFrom('2001:db8::1')
            ->get('/admin/login')
            ->assertOk();

        $this->requestFrom('203.0.114.42')
            ->get('/admin/login')
            ->assertForbidden();
    }

    public function test_saved_allowlist_rejects_invalid_entries(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        app(PanelSecurity::class)->saveAllowedIps("203.0.113.5\nnot-an-ip");
    }

    public function test_repeated_failed_sign_ins_are_throttled_and_audited(): void
    {
        User::factory()->create(['email' => 'admin@example.test']);

        for ($attempt = 0; $attempt < 5; $attempt++) {
            Livewire::test(Login::class)
                ->fillForm(['email' => 'admin@example.test', 'password' => 'wrong-password'])
                ->call('authenticate')
                ->assertHasErrors();
        }

        Livewire::test(Login::class)
            ->fillForm(['email' => 'admin@example.test', 'password' => 'wrong-password'])
            ->call('authenticate')
            ->assertNotified();

        $this->assertGreaterThan(0, ActivityLog::query()->where('event', 'auth.login_throttled')->count());
    }

    public function test_successful_sign_in_clears_the_failure_lockout(): void
    {
        User::factory()->create([
            'email' => 'admin@example.test',
            'password' => 'secret-password',
        ]);

        for ($attempt = 0; $attempt < 4; $attempt++) {
            Livewire::test(Login::class)
                ->fillForm(['email' => 'admin@example.test', 'password' => 'wrong-password'])
                ->call('authenticate')
                ->assertHasErrors();
        }

        Livewire::test(Login::class)
            ->fillForm(['email' => 'admin@example.test', 'password' => 'secret-password'])
            ->call('authenticate')
            ->assertHasNoErrors();

        $this->assertSame(0, RateLimiter::attempts(app(PanelSecurity::class)->loginLockoutKey()));
    }

    public function test_allow_ip_command_adds_removes_and_clears_entries(): void
    {
        $this->artisan('panel:allow-ip', ['ip' => '203.0.113.5'])->assertSuccessful();
        $this->assertSame(['203.0.113.5'], app(PanelSecurity::class)->allowedIps());

        $this->artisan('panel:allow-ip', ['ip' => '203.0.113.0/24'])->assertSuccessful();
        $this->assertSame(['203.0.113.5', '203.0.113.0/24'], app(PanelSecurity::class)->allowedIps());

        $this->artisan('panel:allow-ip', ['ip' => '203.0.113.5', '--remove' => true])->assertSuccessful();
        $this->assertSame(['203.0.113.0/24'], app(PanelSecurity::class)->allowedIps());

        $this->artisan('panel:allow-ip', ['--clear' => true])->assertSuccessful();
        $this->assertSame([], app(PanelSecurity::class)->allowedIps());
    }

    public function test_allow_ip_command_rejects_invalid_addresses(): void
    {
        $this->artisan('panel:allow-ip', ['ip' => 'nope'])->assertFailed();

        $this->assertSame([], app(PanelSecurity::class)->allowedIps());
    }

    public function test_operator_cannot_open_the_security_page(): void
    {
        $operator = User::factory()->operator()->create();

        $this->actingAs($operator)
            ->get('/admin/security')
            ->assertForbidden();
    }

    public function test_admin_can_open_the_security_page_and_store_settings(): void
    {
        $admin = User::factory()->create(['email' => 'admin@example.test']);
        $this->actingAs($admin);

        $this->get('/admin/security')
            ->assertOk()
            ->assertSee('IP allowlist');

        Livewire::test(SecuritySettings::class)
            ->set('data.allowed_ips', '203.0.113.5')
            ->set('data.login_max_attempts', 4)
            ->set('data.login_decay_seconds', 30)
            ->set('data.login_lockout_attempts', 8)
            ->set('data.login_lockout_minutes', 10)
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame(['203.0.113.5'], app(PanelSecurity::class)->allowedIps());
        $this->assertSame(4, app(PanelSecurity::class)->loginMaxAttempts());
        $this->assertDatabaseHas('activity_logs', ['event' => 'security.update']);
    }
}
