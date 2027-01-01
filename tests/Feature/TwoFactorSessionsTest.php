<?php

namespace Tests\Feature;

use App\Filament\Pages\ActiveSessions;
use App\Http\Middleware\TrackPanelSession;
use App\Models\PanelSession;
use App\Models\User;
use App\Services\Security\ActiveSessions as ActiveSessionsService;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthentication;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthenticationRecovery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Livewire\Livewire;
use Tests\TestCase;

class TwoFactorSessionsTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_supports_totp_secret_and_recovery_codes(): void
    {
        $user = User::factory()->create();

        $this->assertInstanceOf(HasAppAuthentication::class, $user);
        $this->assertInstanceOf(HasAppAuthenticationRecovery::class, $user);
        $this->assertFalse($user->hasTwoFactorEnabled());

        $user->saveAppAuthenticationSecret('JBSWY3DPEHPK3PXP');
        $user->saveAppAuthenticationRecoveryCodes(['alpha-code', 'beta-code']);

        $user->refresh();

        $this->assertTrue($user->hasTwoFactorEnabled());
        $this->assertSame('JBSWY3DPEHPK3PXP', $user->getAppAuthenticationSecret());
        $this->assertSame(['alpha-code', 'beta-code'], $user->getAppAuthenticationRecoveryCodes());
        $this->assertSame($user->email, $user->getAppAuthenticationHolderName());
        $this->assertArrayNotHasKey('app_authentication_secret', $user->toArray());
    }

    public function test_signed_in_requests_are_tracked_and_other_devices_can_be_signed_out(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->get('/admin')->assertOk();

        $current = PanelSession::query()->where('user_id', $user->getKey())->sole();
        $this->assertNotNull($current->last_activity);
        $this->assertSame($user->getKey(), $current->user_id);

        $other = PanelSession::query()->create([
            'session_id' => 'other-session-id',
            'user_id' => $user->getKey(),
            'ip_address' => '203.0.113.9',
            'user_agent' => 'Mozilla/5.0 (Windows NT 10.0) Chrome/120.0',
            'last_activity' => now()->subHour(),
        ]);

        $this->assertSame('Chrome on Windows', $other->deviceLabel());

        Livewire::test(ActiveSessions::class)
            ->assertSee('Active sessions')
            ->call('logoutOtherDevices')
            ->assertHasNoErrors();

        $this->assertDatabaseMissing('panel_sessions', ['id' => $other->getKey()]);
        $this->assertDatabaseHas('panel_sessions', ['id' => $current->getKey()]);
    }

    public function test_revoked_session_is_signed_out_on_next_request(): void
    {
        $user = User::factory()->create();
        $sessionId = str_repeat('a', 40);
        $session = PanelSession::query()->create([
            'session_id' => $sessionId,
            'user_id' => $user->getKey(),
            'ip_address' => '127.0.0.1',
            'last_activity' => now(),
        ]);

        $sessions = app(ActiveSessionsService::class);
        $sessions->revoke($session);

        $this->assertDatabaseMissing('panel_sessions', ['id' => $session->getKey()]);
        $this->assertTrue($sessions->isRevoked($sessionId));

        $this->actingAs($user);

        $sessionStore = app('session')->driver();
        $sessionStore->start();
        $sessionStore->setId($sessionId);
        $this->assertSame($sessionId, $sessionStore->getId());

        $request = Request::create('/admin', 'GET');
        $request->setLaravelSession($sessionStore);
        $request->setUserResolver(fn () => $user);

        $seen = null;
        $response = (new TrackPanelSession($sessions))->handle($request, function () use (&$seen) {
            $seen = auth()->check();

            return response('ok');
        });

        $this->assertSame('ok', $response->getContent());
        $this->assertNotSame($sessionId, $sessionStore->getId());
        $this->assertFalse($seen);
        $this->assertFalse(auth()->check());
    }

    public function test_active_sessions_page_shows_two_factor_status_and_is_admin_only(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $admin->saveAppAuthenticationSecret('secret-value');

        $this->actingAs($admin)
            ->get(ActiveSessions::getUrl())
            ->assertOk()
            ->assertSee('Active sessions & two-factor authentication')
            ->assertSee('1/1');

        $operator = User::factory()->create(['role' => User::ROLE_OPERATOR]);

        $this->actingAs($operator)
            ->get(ActiveSessions::getUrl())
            ->assertForbidden();
    }

    public function test_profile_page_is_available_for_two_factor_setup(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('filament.admin.auth.profile'))
            ->assertOk();
    }
}
