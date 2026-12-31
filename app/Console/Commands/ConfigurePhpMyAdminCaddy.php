<?php

namespace App\Console\Commands;

use App\Services\Hosting\CaddyAgent;
use App\Services\Hosting\CaddyConfig;
use App\Services\Hosting\PhpMyAdminCaddy;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

class ConfigurePhpMyAdminCaddy extends Command
{
    protected $signature = 'phpmyadmin:configure-caddy';

    protected $description = 'Remove the Caddy basic-auth prompt from phpMyAdmin so panel sign-in is used';

    public function handle(PhpMyAdminCaddy $phpMyAdminCaddy, CaddyConfig $config, CaddyAgent $agent): int
    {
        $updated = 0;

        foreach ($config->files() as $file) {
            $path = $file['path'];

            if (! $file['readable']) {
                continue;
            }

            try {
                $contents = $config->read($path);
            } catch (Throwable) {
                continue;
            }

            $normalized = $phpMyAdminCaddy->stripBasicAuth($file['name'], $contents);

            if ($normalized === null) {
                continue;
            }

            if (! $agent->available()) {
                $this->warn("The panel-caddy helper is not installed; {$file['name']} was not updated.");

                continue;
            }

            try {
                $draft = $this->writeDraft($config->draftsDirectory(), $normalized);

                try {
                    $agent->apply($draft, $path);
                } finally {
                    if (is_file($draft)) {
                        @unlink($draft);
                    }
                }

                $updated++;
                $this->info("Removed basic auth from {$path}.");
            } catch (Throwable $exception) {
                $this->warn("Could not update {$path}: {$exception->getMessage()}");
            }
        }

        if ($updated === 0) {
            $this->info('Caddy phpMyAdmin configuration needs no changes.');
        }

        return self::SUCCESS;
    }

    private function writeDraft(string $directory, string $contents): string
    {
        if (! is_dir($directory) && ! @mkdir($directory, 0755, true) && ! is_dir($directory)) {
            throw new RuntimeException('Could not create the Caddy drafts directory.');
        }

        $path = rtrim($directory, '/').'/phpmyadmin-'.bin2hex(random_bytes(5)).'.caddy';

        if (@file_put_contents($path, $contents, LOCK_EX) === false) {
            throw new RuntimeException('Could not store the Caddy draft.');
        }

        @chmod($path, 0644);

        return $path;
    }
}
