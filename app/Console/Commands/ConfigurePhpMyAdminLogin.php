<?php

namespace App\Console\Commands;

use App\Services\Hosting\PhpMyAdminSso;
use Illuminate\Console\Command;

class ConfigurePhpMyAdminLogin extends Command
{
    protected $signature = 'phpmyadmin:configure-login';

    protected $description = 'Configure phpMyAdmin single sign-on for panel database admins';

    public function handle(PhpMyAdminSso $sso): int
    {
        $phpMyAdminDirectory = rtrim((string) config('panel.phpmyadmin_path', '/var/www/phpmyadmin'), '/');
        $configPath = $phpMyAdminDirectory.'/config.inc.php';
        $legacyAuthPath = (string) config('panel.phpmyadmin_auth_path', '/var/lib/phpmyadmin/panel-auth.inc.php');

        if (! is_file($configPath)) {
            $this->removeLegacyAuthFile($legacyAuthPath);
            $this->info('phpMyAdmin is not installed; single sign-on setup skipped.');

            return self::SUCCESS;
        }

        $originalConfig = file_get_contents($configPath);

        if (! is_string($originalConfig)) {
            $this->error('Could not read phpMyAdmin config.inc.php.');

            return self::FAILURE;
        }

        $permissions = fileperms($configPath);

        if ($permissions === false) {
            $this->error('Could not read phpMyAdmin config permissions.');

            return self::FAILURE;
        }

        $config = $this->removeLegacyInclude($originalConfig, $legacyAuthPath);
        $config = $this->stripManagedBlock($config);

        if ($sso->available()) {
            $config = rtrim($config)."\n\n".$this->signonBlock($sso);
        } else {
            $config = rtrim($config)."\n";
        }

        if ($config !== $originalConfig && ! $this->writePrivateFile($configPath, $config, ($permissions & 0777) & 0640)) {
            $this->error('Could not update phpMyAdmin config.inc.php.');

            return self::FAILURE;
        }

        $this->removeLegacyAuthFile($legacyAuthPath);

        if (! $sso->available()) {
            $this->warn('MySQL admin credentials are not configured; phpMyAdmin will continue asking for a MySQL login.');

            return self::SUCCESS;
        }

        $this->info('phpMyAdmin single sign-on is configured for panel admins.');

        return self::SUCCESS;
    }

    private function removeLegacyAuthFile(string $legacyAuthPath): void
    {
        if ($legacyAuthPath !== '' && is_file($legacyAuthPath) && ! @unlink($legacyAuthPath)) {
            $this->warn('Could not remove the legacy phpMyAdmin credentials file.');
        }
    }

    private function removeLegacyInclude(string $config, string $legacyAuthPath): string
    {
        if ($legacyAuthPath === '') {
            return $config;
        }

        $pattern = '/^[ \t]*require(?:_once)?[^\n]*'.preg_quote(basename($legacyAuthPath), '/').'[^\n]*;[ \t]*\r?\n?/m';
        $updated = preg_replace($pattern, '', $config);

        return is_string($updated) ? $updated : $config;
    }

    private function stripManagedBlock(string $config): string
    {
        $pattern = '/\n?\/\/ VPS Panel phpMyAdmin single sign-on.*?\/\/ End VPS Panel phpMyAdmin single sign-on[^\n]*\n?/s';
        $updated = preg_replace($pattern, "\n", $config);

        return is_string($updated) ? $updated : $config;
    }

    private function signonBlock(PhpMyAdminSso $sso): string
    {
        $credentials = $sso->credentials();

        if ($credentials === null) {
            return '';
        }

        $secure = $sso->cookieSecure() ? 'true' : 'false';

        return implode("\n", [
            '// VPS Panel phpMyAdmin single sign-on (managed; edits are overwritten)',
            '$i = 1;',
            "\$cfg['PmaAbsoluteUri'] = ".var_export($sso->phpMyAdminUrl(), true).';',
            "\$cfg['Servers'][\$i]['auth_type'] = 'signon';",
            "\$cfg['Servers'][\$i]['SignonURL'] = ".var_export($sso->signonUrl(), true).';',
            "\$cfg['Servers'][\$i]['LogoutURL'] = ".var_export($sso->logoutUrl(), true).';',
            "\$cfg['Servers'][\$i]['SignonSession'] = ".var_export(PhpMyAdminSso::SESSION_NAME, true).';',
            "\$cfg['Servers'][\$i]['SignonCookieParams'] = ['lifetime' => 0, 'path' => '/', 'domain' => '', 'secure' => ".$secure.", 'httponly' => true, 'samesite' => 'Lax'];",
            "\$cfg['Servers'][\$i]['host'] = ".var_export($credentials['host'], true).';',
            "\$cfg['Servers'][\$i]['port'] = ".(int) $credentials['port'].';',
            "\$cfg['Servers'][\$i]['AllowNoPassword'] = false;",
            '// End VPS Panel phpMyAdmin single sign-on',
            '',
        ]);
    }

    private function writePrivateFile(string $path, string $contents, int $permissions): bool
    {
        $directory = dirname($path);

        if (! is_dir($directory) || ! is_writable($directory)) {
            return false;
        }

        $temporaryPath = tempnam($directory, '.phpmyadmin-config-');

        if ($temporaryPath === false) {
            return false;
        }

        if (file_put_contents($temporaryPath, $contents, LOCK_EX) === false
            || ! chmod($temporaryPath, $permissions)
            || ! rename($temporaryPath, $path)) {
            if (is_file($temporaryPath)) {
                unlink($temporaryPath);
            }

            return false;
        }

        return true;
    }
}
