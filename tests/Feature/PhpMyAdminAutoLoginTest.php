<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

class PhpMyAdminAutoLoginTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = sys_get_temp_dir().'/panel-phpmyadmin-'.bin2hex(random_bytes(6));
        mkdir($this->directory.'/public', 0755, true);
        mkdir($this->directory.'/private', 0755, true);

        config([
            'panel.phpmyadmin_path' => $this->directory.'/public',
            'panel.phpmyadmin_auth_path' => $this->directory.'/private/auth.inc.php',
            'database.connections.mysql_admin.username' => 'panel_dba',
            'database.connections.mysql_admin.password' => "secret'\\password",
        ]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->directory);

        parent::tearDown();
    }

    public function test_it_configures_phpmyadmin_with_private_admin_credentials(): void
    {
        $configPath = $this->directory.'/public/config.inc.php';
        $authPath = $this->directory.'/private/auth.inc.php';
        $password = "secret'\\password";

        file_put_contents($configPath, "<?php\n\$cfg['Servers'] = [];\n\$i = 1;\n\$cfg['Servers'][\$i]['auth_type'] = 'cookie';\n");

        $this->artisan('phpmyadmin:configure-login')
            ->expectsOutputToContain('automatic database login is configured')
            ->assertExitCode(0);

        $firstConfig = file_get_contents($configPath);
        $authConfig = file_get_contents($authPath);

        $this->assertIsString($firstConfig);
        $this->assertIsString($authConfig);
        $this->assertStringContainsString('require_once '.var_export($authPath, true).';', $firstConfig);
        $this->assertStringNotContainsString($password, $firstConfig);
        $this->assertSame(0640, fileperms($authPath) & 0777);

        $cfg = ['Servers' => []];
        $i = 1;
        require $authPath;

        $this->assertSame('config', $cfg['Servers'][$i]['auth_type']);
        $this->assertSame('panel_dba', $cfg['Servers'][$i]['user']);
        $this->assertSame($password, $cfg['Servers'][$i]['password']);

        $this->artisan('phpmyadmin:configure-login')->assertExitCode(0);

        $updatedConfig = file_get_contents($configPath);
        $this->assertIsString($updatedConfig);
        $this->assertSame(1, substr_count($updatedConfig, 'require_once '.var_export($authPath, true).';'));
    }

    public function test_it_skips_when_phpmyadmin_is_not_installed(): void
    {
        config(['panel.phpmyadmin_path' => $this->directory.'/missing']);

        $this->artisan('phpmyadmin:configure-login')
            ->expectsOutputToContain('phpMyAdmin is not installed')
            ->assertExitCode(0);
    }

    public function test_it_leaves_cookie_login_when_admin_credentials_are_missing(): void
    {
        $configPath = $this->directory.'/public/config.inc.php';

        file_put_contents($configPath, "<?php\n\$cfg['Servers'][1]['auth_type'] = 'cookie';\n");
        config([
            'database.connections.mysql_admin.username' => null,
            'database.connections.mysql_admin.password' => null,
        ]);

        $this->artisan('phpmyadmin:configure-login')
            ->expectsOutputToContain('continue asking for a MySQL login')
            ->assertExitCode(0);

        $this->assertFileDoesNotExist($this->directory.'/private/auth.inc.php');
        $this->assertStringContainsString('auth_type\'] = \'cookie\'', file_get_contents($configPath));
    }
}
