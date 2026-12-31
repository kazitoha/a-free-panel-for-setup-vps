<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Hosting\PhpMyAdminSso;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class PhpMyAdminSsoTest extends TestCase
{
    use RefreshDatabase;

    private string $directory;

    private string $sessions;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = sys_get_temp_dir().'/panel-pma-sso-'.bin2hex(random_bytes(6));
        $this->sessions = $this->directory.'/sessions';
        mkdir($this->sessions, 0700, true);

        config([
            'panel.phpmyadmin_url' => '/phpmyadmin/',
            'panel.phpmyadmin_signon_url' => '',
            'panel.phpmyadmin_logout_url' => '',
            'panel.phpmyadmin_session_save_path' => $this->sessions,
            'database.connections.mysql_admin.host' => '127.0.0.1',
            'database.connections.mysql_admin.port' => 3306,
            'database.connections.mysql_admin.username' => 'panel_dba',
            'database.connections.mysql_admin.password' => "secret'\\password",
        ]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->directory);

        parent::tearDown();
    }

    public function test_guests_are_redirected_to_the_panel_login(): void
    {
        $this->get(route('admin.phpmyadmin.signon'))
            ->assertRedirect('/admin/login');
    }

    public function test_operators_cannot_open_phpmyadmin_signon(): void
    {
        $operator = User::factory()->operator()->create();

        $this->actingAs($operator)
            ->get(route('admin.phpmyadmin.signon'))
            ->assertForbidden();

        $this->assertSame([], glob($this->sessions.'/sess_*') ?: []);
    }

    public function test_admin_gets_a_phpmyadmin_signon_session_and_cookie(): void
    {
        $admin = User::factory()->create();

        $response = $this->actingAs($admin)->get(route('admin.phpmyadmin.signon'));

        $response->assertRedirect(rtrim(url('/phpmyadmin/'), '/').'/');

        $cookie = $response->getCookie(PhpMyAdminSso::SESSION_NAME, false);

        $this->assertNotNull($cookie);
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertFalse($cookie->isSecure());
        $this->assertSame('lax', strtolower((string) $cookie->getSameSite()));

        $sessionId = (string) $cookie->getValue();
        $this->assertMatchesRegularExpression('/^[a-f0-9]{48}$/', $sessionId);

        $sessionPath = $this->sessions.'/sess_'.$sessionId;
        $this->assertFileExists($sessionPath);
        $this->assertSame(0600, fileperms($sessionPath) & 0777);

        $contents = file_get_contents($sessionPath);
        $this->assertIsString($contents);
        $this->assertStringContainsString('PMA_single_signon_user|'.serialize('panel_dba'), $contents);
        $this->assertStringContainsString('PMA_single_signon_password|'.serialize("secret'\\password"), $contents);
        $this->assertStringContainsString('PMA_single_signon_host|'.serialize('127.0.0.1'), $contents);
        $this->assertStringContainsString('PMA_single_signon_port|'.serialize(3306), $contents);
        $this->assertStringContainsString('PMA_single_signon_HMAC_secret|', $contents);

        $this->assertDatabaseHas('activity_logs', [
            'event' => 'phpmyadmin.open',
            'user_id' => $admin->getKey(),
        ]);
    }

    public function test_signon_cookie_is_secure_when_the_signon_url_is_https(): void
    {
        config(['panel.phpmyadmin_signon_url' => 'https://panel.example.test/admin/phpmyadmin/signon']);

        $admin = User::factory()->create();

        $response = $this->actingAs($admin)->get(route('admin.phpmyadmin.signon'));

        $cookie = $response->getCookie(PhpMyAdminSso::SESSION_NAME, false);

        $this->assertNotNull($cookie);
        $this->assertTrue($cookie->isSecure());
    }

    public function test_previous_signon_session_is_replaced_on_each_open(): void
    {
        $admin = User::factory()->create();

        $first = $this->actingAs($admin)->get(route('admin.phpmyadmin.signon'));
        $firstId = (string) $first->getCookie(PhpMyAdminSso::SESSION_NAME, false)?->getValue();

        $this->assertFileExists($this->sessions.'/sess_'.$firstId);

        $second = $this->withUnencryptedCookie(PhpMyAdminSso::SESSION_NAME, $firstId)
            ->actingAs($admin)
            ->get(route('admin.phpmyadmin.signon'));

        $secondId = (string) $second->getCookie(PhpMyAdminSso::SESSION_NAME, false)?->getValue();

        $this->assertNotSame($firstId, $secondId);
        $this->assertFileDoesNotExist($this->sessions.'/sess_'.$firstId);
        $this->assertFileExists($this->sessions.'/sess_'.$secondId);
    }

    public function test_phpmyadmin_login_error_returns_to_the_panel_without_a_login_loop(): void
    {
        $admin = User::factory()->create();

        $first = $this->actingAs($admin)->get(route('admin.phpmyadmin.signon'));
        $sessionId = (string) $first->getCookie(PhpMyAdminSso::SESSION_NAME, false)?->getValue();
        $sessionPath = $this->sessions.'/sess_'.$sessionId;

        file_put_contents($sessionPath, (string) file_get_contents($sessionPath).'PMA_single_signon_error_message|'.serialize('Access denied'));

        $response = $this->withUnencryptedCookie(PhpMyAdminSso::SESSION_NAME, $sessionId)
            ->actingAs($admin)
            ->get(route('admin.phpmyadmin.signon'));

        $response->assertRedirect(route('filament.admin.pages.databases'));
        $response->assertCookieExpired(PhpMyAdminSso::SESSION_NAME);
        $this->assertFileDoesNotExist($sessionPath);
    }

    public function test_signon_fails_cleanly_when_admin_credentials_are_missing(): void
    {
        config([
            'database.connections.mysql_admin.username' => null,
            'database.connections.mysql_admin.password' => null,
        ]);

        $admin = User::factory()->create();

        $response = $this->actingAs($admin)->get(route('admin.phpmyadmin.signon'));

        $response->assertRedirect(route('filament.admin.pages.databases'));
        $response->assertCookieMissing(PhpMyAdminSso::SESSION_NAME);
        $this->assertSame([], glob($this->sessions.'/sess_*') ?: []);
    }

    public function test_panel_logout_destroys_the_phpmyadmin_signon_session(): void
    {
        $admin = User::factory()->create();

        $first = $this->actingAs($admin)->get(route('admin.phpmyadmin.signon'));
        $sessionId = (string) $first->getCookie(PhpMyAdminSso::SESSION_NAME, false)?->getValue();
        $sessionPath = $this->sessions.'/sess_'.$sessionId;

        $this->assertFileExists($sessionPath);

        $this->withUnencryptedCookie(PhpMyAdminSso::SESSION_NAME, $sessionId)
            ->actingAs($admin)
            ->post(route('filament.admin.auth.logout'));

        $this->assertGuest();
        $this->assertFileDoesNotExist($sessionPath);
    }

    public function test_phpmyadmin_logout_destroys_the_signon_session_and_cookie(): void
    {
        $admin = User::factory()->create();

        $first = $this->actingAs($admin)->get(route('admin.phpmyadmin.signon'));
        $sessionId = (string) $first->getCookie(PhpMyAdminSso::SESSION_NAME, false)?->getValue();
        $sessionPath = $this->sessions.'/sess_'.$sessionId;

        $this->assertFileExists($sessionPath);

        $response = $this->withUnencryptedCookie(PhpMyAdminSso::SESSION_NAME, $sessionId)
            ->get(route('admin.phpmyadmin.logout'));

        $response->assertRedirect(route('filament.admin.pages.databases'));
        $response->assertCookieExpired(PhpMyAdminSso::SESSION_NAME);
        $this->assertFileDoesNotExist($sessionPath);
    }
}
