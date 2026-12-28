<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

class ConfigurePhpMyAdminLogin extends Command
{
    protected $signature = 'phpmyadmin:configure-login';

    protected $description = 'Configure phpMyAdmin automatic login with the panel database admin account';

    public function handle(): int
    {
        $phpMyAdminDirectory = rtrim((string) config('panel.phpmyadmin_path', '/var/www/phpmyadmin'), '/');
        $configPath = $phpMyAdminDirectory.'/config.inc.php';

        if (! is_file($configPath)) {
            $this->info('phpMyAdmin is not installed; automatic login setup skipped.');

            return self::SUCCESS;
        }

        $username = config('database.connections.mysql_admin.username');
        $password = config('database.connections.mysql_admin.password');

        if (! is_string($username) || trim($username) === '' || ! is_string($password) || $password === '') {
            $this->warn('MySQL admin credentials are not configured; phpMyAdmin will continue asking for a MySQL login.');

            return self::SUCCESS;
        }

        $authPath = (string) config('panel.phpmyadmin_auth_path', '/var/lib/phpmyadmin/panel-auth.inc.php');
        $phpMyAdminRealPath = realpath($phpMyAdminDirectory);
        $authDirectory = realpath(dirname($authPath));

        if ($authPath === '' || $phpMyAdminRealPath === false || $authDirectory === false) {
            $this->error('Could not resolve the phpMyAdmin config or private auth directory.');

            return self::FAILURE;
        }

        if ($authDirectory === $phpMyAdminRealPath
            || str_starts_with($authDirectory, $phpMyAdminRealPath.DIRECTORY_SEPARATOR)) {
            $this->error('The phpMyAdmin credentials file must be outside the public phpMyAdmin directory.');

            return self::FAILURE;
        }

        $config = file_get_contents($configPath);

        if (! is_string($config)) {
            $this->error('Could not read phpMyAdmin config.inc.php.');

            return self::FAILURE;
        }

        $authConfig = "<?php\n\n"
            ."\$cfg['Servers'][\$i]['auth_type'] = 'config';\n"
            ."\$cfg['Servers'][\$i]['user'] = ".var_export($username, true).";\n"
            ."\$cfg['Servers'][\$i]['password'] = ".var_export($password, true).";\n";

        if (! $this->writePrivateFile($authPath, $authConfig, 0640)) {
            $this->error('Could not securely write the phpMyAdmin credentials file.');

            return self::FAILURE;
        }

        $includeStatement = 'require_once '.var_export($authPath, true).';';

        if (! str_contains($config, $includeStatement)) {
            $permissions = fileperms($configPath);

            if ($permissions === false) {
                $this->error('Could not read phpMyAdmin config permissions.');

                return self::FAILURE;
            }

            $updatedConfig = rtrim($config)."\n\n".$includeStatement."\n";

            if (! $this->writePrivateFile($configPath, $updatedConfig, $permissions & 0777)) {
                $this->error('Could not update phpMyAdmin config.inc.php.');

                return self::FAILURE;
            }
        }

        $this->info('phpMyAdmin automatic database login is configured behind the existing Caddy Basic Auth.');

        return self::SUCCESS;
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
