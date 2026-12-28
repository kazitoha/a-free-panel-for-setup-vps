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
            'panel.phpmyadmin_url' => '/phpmyadmin/',
            'panel.phpmyadmin_signon_url' => '',
            'panel.phpmyadmin_logout_url' => '',
            'panel.phpmyadmin_session_save_path' => $this->directory.'/sessions',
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

    public function test_it_configures_phpmyadmin_signon_without_storing_the_mysql_password(): void
    {
        $configPath = $this->directory.'/public/config.inc.php';
        $password = "secret'\\password";

        file_put_contents($configPath, "<?php\n\$cfg['Servers'] = [];\n\$i = 0;\n\$i++;\n\$cfg['Servers'][\$i]['auth_type'] = 'cookie';\n\$cfg['Servers'][\$i]['host'] = '127.0.0.1';\n");

        $this->artisan('phpmyadmin:configure-login')
            ->expectsOutputToContain('phpMyAdmin single sign-on is configured')
            ->assertExitCode(0);

        $firstConfig = file_get_contents($configPath);

        $this->assertIsString($firstConfig);
        $this->assertStringNotContainsString($password, $firstConfig);
        $this->assertStringNotContainsString('panel-auth.inc.php', $firstConfig);
        $this->assertSame(0640, fileperms($configPath) & 0777);
        $this->assertSame(1, substr_count($firstConfig, "auth_type'] = 'signon'"));
        $this->assertStringContainsString("SignonSession'] = 'panel_pma_signon'", $firstConfig);
        $this->assertStringContainsString("SignonURL'] = ".var_export(route('admin.phpmyadmin.signon'), true), $firstConfig);
        $this->assertStringContainsString("LogoutURL'] = ".var_export(route('admin.phpmyadmin.logout'), true), $firstConfig);
        $this->assertStringContainsString("PmaAbsoluteUri'] = ".var_export(rtrim(url('/phpmyadmin/'), '/').'/', true), $firstConfig);

        $cfg = ['Servers' => []];
        $i = 0;
        require $configPath;

        $this->assertSame('signon', $cfg['Servers'][1]['auth_type']);
        $this->assertSame('127.0.0.1', $cfg['Servers'][1]['host']);
        $this->assertSame(3306, $cfg['Servers'][1]['port']);
        $this->assertFalse($cfg['Servers'][1]['AllowNoPassword']);
        $this->assertArrayNotHasKey('user', $cfg['Servers'][1]);
        $this->assertArrayNotHasKey('password', $cfg['Servers'][1]);

        $this->artisan('phpmyadmin:configure-login')->assertExitCode(0);

        $updatedConfig = file_get_contents($configPath);
        $this->assertIsString($updatedConfig);
        $this->assertSame(1, substr_count($updatedConfig, "auth_type'] = 'signon'"));
        $this->assertSame(1, substr_count($updatedConfig, '// VPS Panel phpMyAdmin single sign-on'));
    }

    public function test_it_migrates_the_legacy_credentials_include_and_deletes_the_file(): void
    {
        $configPath = $this->directory.'/public/config.inc.php';
        $authPath = $this->directory.'/private/auth.inc.php';

        file_put_contents($authPath, "<?php\n\$cfg['Servers'][\$i]['auth_type'] = 'config';\n\$cfg['Servers'][\$i]['user'] = 'panel_dba';\n\$cfg['Servers'][\$i]['password'] = 'old-secret';\n");
        file_put_contents($configPath, "<?php\n\$cfg['Servers'] = [];\n\$i = 1;\n\$cfg['Servers'][\$i]['auth_type'] = 'cookie';\nrequire_once ".var_export($authPath, true).";\n");

        $this->artisan('phpmyadmin:configure-login')->assertExitCode(0);

        $config = file_get_contents($configPath);

        $this->assertIsString($config);
        $this->assertFileDoesNotExist($authPath);
        $this->assertStringNotContainsString('panel-auth.inc.php', $config);
        $this->assertStringNotContainsString('old-secret', $config);
        $this->assertStringContainsString("auth_type'] = 'signon'", $config);
    }

    public function test_it_skips_when_phpmyadmin_is_not_installed(): void
    {
        config(['panel.phpmyadmin_path' => $this->directory.'/missing']);
        $authPath = $this->directory.'/private/auth.inc.php';
        file_put_contents($authPath, '<?php // old credentials');

        $this->artisan('phpmyadmin:configure-login')
            ->expectsOutputToContain('phpMyAdmin is not installed')
            ->assertExitCode(0);

        $this->assertFileDoesNotExist($authPath);
    }

    public function test_it_removes_signon_and_legacy_login_when_admin_credentials_are_missing(): void
    {
        $configPath = $this->directory.'/public/config.inc.php';
        $authPath = $this->directory.'/private/auth.inc.php';

        file_put_contents($authPath, '<?php // old credentials');
        file_put_contents($configPath, "<?php\n\$cfg['Servers'][1]['auth_type'] = 'cookie';\nrequire_once ".var_export($authPath, true).";\n\n// VPS Panel phpMyAdmin single sign-on (managed; edits are overwritten)\n\$cfg['Servers'][1]['auth_type'] = 'signon';\n// End VPS Panel phpMyAdmin single sign-on\n");
        config([
            'database.connections.mysql_admin.username' => null,
            'database.connections.mysql_admin.password' => null,
        ]);

        $this->artisan('phpmyadmin:configure-login')
            ->expectsOutputToContain('continue asking for a MySQL login')
            ->assertExitCode(0);

        $config = file_get_contents($configPath);

        $this->assertIsString($config);
        $this->assertFileDoesNotExist($authPath);
        $this->assertStringNotContainsString('panel-auth.inc.php', $config);
        $this->assertStringNotContainsString("auth_type'] = 'signon'", $config);
        $this->assertStringContainsString("auth_type'] = 'cookie'", $config);
    }
}
