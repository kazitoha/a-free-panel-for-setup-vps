<?php

namespace Tests\Feature;

use App\Models\SftpUser;
use App\Services\Files\SftpUserManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Tests\TestCase;

class SftpUsersTest extends TestCase
{
    use RefreshDatabase;

    private string $base;

    private string $log;

    protected function setUp(): void
    {
        parent::setUp();

        $this->base = sys_get_temp_dir().'/panel-sftp-test-'.bin2hex(random_bytes(5));
        mkdir($this->base, 0755, true);
        $this->log = $this->base.'/helper.log';

        $helper = $this->base.'/panel-sftp';
        file_put_contents($helper, "#!/usr/bin/env bash\nprintf '%s\\n' \"\$*\" >> ".escapeshellarg($this->log)."\nif [ \"\$1\" = \"add\" ] || [ \"\$1\" = \"password\" ]; then IFS= read -r pw; printf 'pw=%s\\n' \"\$pw\" >> ".escapeshellarg($this->log)."; fi\nprintf '{\"ok\":true,\"message\":\"done\"}\\n'\n");
        chmod($helper, 0755);

        config(['panel.sftp_agent' => $helper, 'panel.sftp_use_sudo' => false]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->base);
        parent::tearDown();
    }

    public function test_manager_creates_a_chrooted_sftp_user_and_sends_the_password_via_stdin(): void
    {
        $user = app(SftpUserManager::class)->create('deployer', 'super-secret-pass', null, 'admin@example.com');

        $this->assertSame('deployer', $user->username);
        $this->assertSame('/var/sftp/deployer', $user->home_path);
        $this->assertTrue($user->is_enabled);

        $log = (string) file_get_contents($this->log);
        $this->assertStringContainsString('ensure', $log);
        $this->assertStringContainsString('add deployer /var/sftp/deployer', $log);
        $this->assertStringContainsString('pw=super-secret-pass', $log);
        $this->assertDatabaseHas('activity_logs', ['event' => 'sftp.user.create']);
    }

    public function test_manager_validates_username_and_password(): void
    {
        $manager = app(SftpUserManager::class);

        try {
            $manager->create('Bad User!', 'super-secret-pass', null, 'admin');
            $this->fail('Expected invalid username rejection.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('Username', $exception->getMessage());
        }

        try {
            $manager->create('validname', 'short', null, 'admin');
            $this->fail('Expected short password rejection.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('at least 8 characters', $exception->getMessage());
        }

        $this->assertSame(0, SftpUser::query()->count());
    }

    public function test_manager_can_disable_reset_and_delete_a_user(): void
    {
        $manager = app(SftpUserManager::class);
        $user = $manager->create('deployer', 'super-secret-pass', null, 'admin');

        $manager->setEnabled($user, false, 'admin');
        $this->assertFalse($user->fresh()->is_enabled);

        $manager->changePassword($user, 'another-secret', 'admin');
        $manager->delete($user, 'admin');

        $this->assertSame(0, SftpUser::query()->count());
        $log = (string) file_get_contents($this->log);
        $this->assertStringContainsString('disable deployer', $log);
        $this->assertStringContainsString('delete deployer', $log);
    }
}
