<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Auto-connect the panel to a local Mailu installation: enable the Mailu REST
 * API, generate an API token when missing, restart Mailu's admin/front
 * containers and write MAILU_* values into the panel .env.
 *
 * Run as root from the installer (or manually) because the Mailu env file and
 * the panel .env are root-owned on production servers.
 */
class ConnectMailu extends Command
{
    protected $signature = 'panel:mailu-connect
        {--env-file= : Explicit path to the Mailu env file}
        {--panel-env= : Explicit path to the panel .env file}
        {--skip-restart : Do not recreate Mailu containers (for tests)}';

    protected $description = 'Enable the Mailu REST API and connect it to the panel .env automatically';

    /**
     * @var list<string>
     */
    private const CANDIDATE_ENV_FILES = [
        '/mailu/mailu.env',
        '/opt/mailu/mailu.env',
        '/srv/mailu/mailu.env',
        '/etc/mailu/mailu.env',
        '/mailu/.env',
        '/opt/mailu/.env',
        '/srv/mailu/.env',
    ];

    public function handle(): int
    {
        $envFile = $this->option('env-file') ?: $this->findMailuEnvFile();

        if ($envFile === null || ! is_file($envFile)) {
            $this->info('No Mailu installation found — skipped.');

            return self::SUCCESS;
        }

        $mailuDir = dirname($envFile);
        $panelEnv = (string) ($this->option('panel-env') ?: base_path('.env'));

        $apiEnabled = strtolower(trim((string) $this->envValue($envFile, 'API')));
        $token = trim((string) $this->envValue($envFile, 'API_TOKEN'));
        $changed = false;

        if ($apiEnabled !== 'true') {
            $this->setEnvValue($envFile, 'API', 'true');
            $changed = true;
        }

        if (strlen($token) < 3) {
            $token = bin2hex(random_bytes(24));
            $this->setEnvValue($envFile, 'API_TOKEN', $token);
            $changed = true;
        }

        // Some installs keep both mailu.env and .env; docker compose reads .env
        // from the project directory, so keep both copies in sync.
        foreach (["{$mailuDir}/.env", "{$mailuDir}/mailu.env"] as $alt) {
            if (! is_file($alt) || realpath($alt) === realpath($envFile)) {
                continue;
            }

            if (strtolower(trim((string) $this->envValue($alt, 'API'))) !== 'true') {
                $this->setEnvValue($alt, 'API', 'true');
                $changed = true;
            }

            if (trim((string) $this->envValue($alt, 'API_TOKEN')) !== $token) {
                $this->setEnvValue($alt, 'API_TOKEN', $token);
                $changed = true;
            }
        }

        if ($changed && ! $this->option('skip-restart')) {
            $this->restartMailu($mailuDir);
        }

        $domain = trim((string) $this->envValue($envFile, 'DOMAIN'));
        $host = trim((string) $this->envValue($envFile, 'HOSTNAMES'));

        if ($host === '') {
            $host = trim((string) $this->envValue($envFile, 'HOSTNAME'));
        }

        if (str_contains($host, ',')) {
            $host = trim(explode(',', $host)[0]);
        }

        if ($host === '') {
            $host = $domain !== ''
                ? 'mail.'.$domain
                : $this->defaultMailHost();
        }

        if ($host === '') {
            $this->warn('Could not determine the Mailu hostname; set MAILU_API_URL in the panel .env manually.');

            return self::FAILURE;
        }

        $webUrl = 'https://'.$host;
        $apiUrl = $webUrl.'/api';

        $this->setEnvValue($panelEnv, 'MAILU_API_URL', $apiUrl);
        $this->setEnvValue($panelEnv, 'MAILU_API_TOKEN', $token);
        $this->setEnvValue($panelEnv, 'MAILU_WEB_URL', $webUrl);

        $status = $this->verifyApi($apiUrl, $token);

        if ($status === 200) {
            $this->info("Mailu connected: {$apiUrl} (domain {$domain})");

            return self::SUCCESS;
        }

        // The panel runs on the same server as Mailu, and the mail hostname
        // may not resolve yet until its public DNS record is added. Fall back
        // to Mailu's loopback web port so the Mail page works immediately.
        $localApiUrl = 'http://127.0.0.1:8090/api';

        if ($this->verifyApi($localApiUrl, $token) === 200) {
            $this->setEnvValue($panelEnv, 'MAILU_API_URL', $localApiUrl);
            $this->info("Mailu connected on the local API: {$localApiUrl} (domain {$domain})");
            $this->warn("{$webUrl} still needs a DNS A record pointing at this server.");

            return self::SUCCESS;
        }

        $this->warn("Wrote MAILU_* to {$panelEnv}, but the Mailu API returned HTTP ".($status ?: 'none')
            .". Check Mailu admin logs and that {$webUrl}/api is reachable.");

        return self::SUCCESS;
    }

    private function findMailuEnvFile(): ?string
    {
        $configured = trim((string) config('panel.mailu_env_path'));

        if ($configured !== '' && is_file($configured)) {
            return $configured;
        }

        foreach (self::CANDIDATE_ENV_FILES as $candidate) {
            if (is_file($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    private function defaultMailHost(): string
    {
        $host = (string) parse_url((string) config('app.url'), PHP_URL_HOST);

        if ($host === '') {
            return '';
        }

        if (str_starts_with($host, 'panel.')) {
            $host = substr($host, strlen('panel.'));
        }

        return 'mail.'.$host;
    }

    private function restartMailu(string $mailuDir): void
    {
        $compose = null;

        foreach ([['docker', 'compose'], ['docker-compose']] as $binary) {
            try {
                $check = new Process([...$binary, 'version'], $mailuDir);
                $check->setTimeout(15);
                $check->run();

                if ($check->isSuccessful()) {
                    $compose = $binary;
                    break;
                }
            } catch (Throwable) {
                continue;
            }
        }

        if ($compose === null) {
            $this->warn('Docker Compose is not available; restart Mailu manually so the API picks up the new token.');

            return;
        }

        try {
            $process = new Process([...$compose, 'up', '-d', '--no-deps', 'admin', 'front'], $mailuDir);
            $process->setTimeout(180);
            $process->run();

            if (! $process->isSuccessful()) {
                $this->warn('Could not restart Mailu admin/front: '.trim($process->getErrorOutput() ?: $process->getOutput()));
            }
        } catch (Throwable $exception) {
            $this->warn('Could not restart Mailu admin/front: '.$exception->getMessage());
        }
    }

    private function verifyApi(string $apiUrl, string $token): int
    {
        $status = 0;

        for ($attempt = 0; $attempt < 8; $attempt++) {
            try {
                $response = Http::timeout(6)->withToken($token)->get(rtrim($apiUrl, '/').'/v1/domain');
                $status = $response->status();
            } catch (Throwable) {
                $status = 0;
            }

            if ($status === 200) {
                return 200;
            }

            usleep(1_000_000);
        }

        return $status;
    }

    private function envValue(string $file, string $key): ?string
    {
        if (! is_file($file) || ! is_readable($file)) {
            return null;
        }

        $contents = (string) file_get_contents($file);

        if (preg_match('/^'.preg_quote($key, '/').'=(.*)$/m', $contents, $matches) !== 1) {
            return null;
        }

        return trim($matches[1], " \t\n\r\0\x0B\"'");
    }

    private function setEnvValue(string $file, string $key, string $value): void
    {
        $contents = is_file($file) ? (string) file_get_contents($file) : '';
        $line = $key.'='.$value;
        $pattern = '/^'.preg_quote($key, '/').'=.*$/m';

        if (preg_match($pattern, $contents) === 1) {
            $contents = (string) preg_replace_callback($pattern, fn (): string => $line, $contents, 1);
        } else {
            if ($contents !== '' && ! str_ends_with($contents, "\n")) {
                $contents .= "\n";
            }

            $contents .= $line."\n";
        }

        file_put_contents($file, $contents);
    }
}
