<?php

namespace App\Services\Domains;

use App\Models\AppInstall;
use App\Models\Domain;
use App\Services\Databases\DatabaseManager;
use App\Services\Support\ActivityLogger;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Queued one-click app installer: creates the domain, files, database and
 * starts the app. Runs from the CLI scheduler as www-data.
 */
class AppInstaller
{
    public function __construct(
        private DomainProvisioner $provisioner,
        private DomainManager $domains,
        private DatabaseManager $databases,
        private ActivityLogger $activity,
    ) {}

    /**
     * @param  array<string, mixed>  $options
     */
    public function request(string $template, string $domain, array $options, int $requestedBy): AppInstall
    {
        $template = strtolower(trim($template));

        if (! array_key_exists($template, AppInstall::TEMPLATES)) {
            throw new RuntimeException('Unknown app template.');
        }

        $domain = strtolower(trim($domain));

        if (preg_match('/^(?=.{1,253}$)(?!-)[a-z0-9-]{1,63}(?<!-)(\.(?!-)[a-z0-9-]{1,63}(?<!-))+$/', $domain) !== 1) {
            throw new RuntimeException('Enter a valid domain name.');
        }

        if (Domain::query()->where('domain', $domain)->exists()) {
            throw new RuntimeException("The domain {$domain} already exists in the panel.");
        }

        $root = rtrim((string) config('panel.domain_roots.0', '/var/www'), '/');
        $phpVersion = trim((string) ($options['php_version'] ?? '8.4')) ?: '8.4';
        $nodePort = (int) ($options['node_port'] ?? 3000);
        $appRoot = $root.'/'.$domain;
        $documentRoot = in_array($template, ['laravel'], true) ? $appRoot.'/public' : $appRoot;

        if (! Domain::isValidDocumentRoot($documentRoot)) {
            throw new RuntimeException('The computed document root is outside the configured domain roots.');
        }

        if ($template === 'node' && ($nodePort < 1024 || $nodePort > 65535)) {
            throw new RuntimeException('Node.js port must be between 1024 and 65535.');
        }

        return AppInstall::query()->create([
            'template' => $template,
            'domain' => $domain,
            'document_root' => $documentRoot,
            'app_root' => $appRoot,
            'php_version' => in_array($template, ['laravel', 'wordpress'], true) ? $phpVersion : null,
            'node_port' => $template === 'node' ? $nodePort : null,
            'create_dns' => (bool) ($options['create_dns'] ?? false),
            'database_name' => ! empty($options['create_database']) ? 'pending' : null,
            'status' => 'requested',
            'requested_by' => $requestedBy,
        ]);
    }

    public function runPending(): int
    {
        $lock = Cache::lock('app-install-runner', 1800);

        if (! $lock->get()) {
            return 0;
        }

        try {
            $count = 0;

            AppInstall::query()
                ->where('status', 'requested')
                ->oldest('id')
                ->get()
                ->each(function (AppInstall $install) use (&$count): void {
                    if ($this->install($install)) {
                        $count++;
                    }
                });

            return $count;
        } finally {
            $lock->release();
        }
    }

    public function install(AppInstall $install): bool
    {
        $install->update(['status' => 'running', 'message' => null]);
        $includeDatabase = $install->database_name !== null;
        $install->update(['database_name' => null]);

        try {
            $template = $install->template;
            $domainName = $install->domain;
            $appRoot = rtrim((string) $install->app_root, '/');
            $documentRoot = rtrim((string) $install->document_root, '/');
            $this->assertAllowedPath($appRoot);
            $this->assertAllowedPath($documentRoot);

            $type = match ($template) {
                'laravel' => Domain::TYPE_LARAVEL,
                'wordpress' => Domain::TYPE_PHP,
                'static' => Domain::TYPE_STATIC,
                'node', 'ghost' => Domain::TYPE_PROXY,
                default => throw new RuntimeException("Unsupported template: {$template}"),
            };

            $proxyTarget = match ($template) {
                'node' => 'http://127.0.0.1:'.(int) $install->node_port,
                'ghost' => 'http://127.0.0.1:2368',
                default => null,
            };

            if (! is_dir($appRoot) && ! @mkdir($appRoot, 0755, true) && ! is_dir($appRoot)) {
                throw new RuntimeException("Could not create {$appRoot}.");
            }

            if (in_array($template, ['laravel', 'wordpress', 'node'], true) && $this->directoryHasFiles($appRoot)) {
                throw new RuntimeException("{$appRoot} is not empty; choose a new domain or clean the directory first.");
            }

            $domain = Domain::query()->create([
                'domain' => $domainName,
                'type' => $type,
                'document_root' => $type === Domain::TYPE_PROXY ? null : $documentRoot,
                'app_root' => $appRoot,
                'php_version' => $install->php_version,
                'proxy_target' => $proxyTarget,
                'is_active' => true,
                'dns_provider' => Domain::DNS_PROVIDER_LOCAL,
            ]);

            $install->update(['domain_id' => $domain->getKey()]);

            $message = match ($template) {
                'laravel' => $this->installLaravel($install, $domain, $appRoot, $documentRoot, $includeDatabase),
                'wordpress' => $this->installWordpress($install, $domain, $documentRoot, $includeDatabase),
                'static' => $this->installStatic($documentRoot, $domainName),
                'node' => $this->installNode($install, $appRoot, (int) $install->node_port),
                'ghost' => $this->installGhost($appRoot),
            };

            if ((bool) ($install->create_dns ?? false)) {
                try {
                    if ($this->provisioner->dnsAvailable()) {
                        $dnsResult = $this->provisioner->createDnsZone($domain);
                        $message .= ' '.$dnsResult['message'];
                    }
                } catch (Throwable $exception) {
                    $message .= ' DNS zone was not created: '.$exception->getMessage();
                }
            }

            $this->domains->sync('app-installer');

            $install->update([
                'status' => 'success',
                'message' => $message,
            ]);

            $this->activity->log('app.install', "Installed {$template} for {$domainName}", [
                'template' => $template,
                'domain' => $domainName,
                'database' => $domain->database_name,
            ], subject: $domain);

            return true;
        } catch (Throwable $exception) {
            report($exception);

            $install->update([
                'status' => 'failed',
                'message' => $exception->getMessage(),
            ]);

            return false;
        }
    }

    private function installLaravel(AppInstall $install, Domain $domain, string $appRoot, string $documentRoot, bool $includeDatabase): string
    {
        if (! $this->hasCommand('composer')) {
            throw new RuntimeException('Composer is not installed on the server.');
        }

        $this->run(['composer', 'create-project', 'laravel/laravel', $appRoot, '--no-interaction', '--prefer-dist'], dirname($appRoot), 900);

        if (! is_dir($documentRoot)) {
            @mkdir($documentRoot, 0755, true);
        }

        $env = ['APP_NAME=Laravel', 'APP_ENV=production', 'APP_DEBUG=false', 'APP_URL=https://'.$domain->domain];

        if ($includeDatabase) {
            $db = $this->provisionDatabase($domain);
            $env = array_merge($env, [
                'DB_CONNECTION=mysql',
                'DB_HOST=127.0.0.1',
                'DB_PORT=3306',
                'DB_DATABASE='.$db['database'],
                'DB_USERNAME='.$db['user'],
                'DB_PASSWORD='.$db['password'],
            ]);
        }

        $this->writeEnv($appRoot.'/.env', $env);
        $php = $this->phpBinary((string) $install->php_version);
        $this->run([$php, 'artisan', 'key:generate', '--force'], $appRoot, 120);

        if ($includeDatabase) {
            $this->run([$php, 'artisan', 'migrate', '--force'], $appRoot, 300);
        }

        return 'Laravel installed'.($includeDatabase ? ' with database '.$domain->database_name : '').'.';
    }

    private function installWordpress(AppInstall $install, Domain $domain, string $documentRoot, bool $includeDatabase): string
    {
        if (! $includeDatabase) {
            throw new RuntimeException('WordPress needs a database; tick "Create database".');
        }

        $db = $this->provisionDatabase($domain);
        $tmp = rtrim($this->temporaryDirectory(), '/');
        $zip = $tmp.'/wordpress.zip';

        $this->run(['curl', '-fsSL', 'https://wordpress.org/latest.zip', '-o', $zip], $tmp, 300);
        $this->run(['unzip', '-q', $zip, '-d', $tmp], $tmp, 300);

        $source = $tmp.'/wordpress';

        if (! is_dir($source)) {
            throw new RuntimeException('The WordPress archive did not contain a wordpress/ directory.');
        }

        $this->copyDirectory($source, $documentRoot);
        $sample = $documentRoot.'/wp-config-sample.php';

        if (! is_file($sample)) {
            throw new RuntimeException('wp-config-sample.php is missing.');
        }

        $config = (string) file_get_contents($sample);
        $config = str_replace(
            ["'database_name_here'", "'username_here'", "'password_here'"],
            [var_export($db['database'], true), var_export($db['user'], true), var_export($db['password'], true)],
            $config,
        );
        file_put_contents($documentRoot.'/wp-config.php', $config);

        @unlink($zip);
        $this->removeDirectory($source);

        return 'WordPress downloaded and configured with database '.$db['database'].'.';
    }

    private function installStatic(string $documentRoot, string $domainName): string
    {
        if (! is_dir($documentRoot) && ! @mkdir($documentRoot, 0755, true) && ! is_dir($documentRoot)) {
            throw new RuntimeException("Could not create {$documentRoot}.");
        }

        if (! $this->directoryHasFiles($documentRoot)) {
            file_put_contents($documentRoot.'/index.html', '<!doctype html><html><head><meta charset="utf-8"><title>'.e($domainName).'</title></head><body><h1>'.e($domainName).'</h1><p>It works!</p></body></html>');
        }

        return 'Static site ready.';
    }

    private function installNode(AppInstall $install, string $appRoot, int $port): string
    {
        file_put_contents($appRoot.'/package.json', json_encode([
            'name' => 'panel-node-app',
            'private' => true,
            'version' => '1.0.0',
            'scripts' => ['start' => 'node server.js'],
            'dependencies' => ['express' => '^4.19.2'],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");

        file_put_contents($appRoot.'/server.js', <<<'JS'
const express = require('express');
const app = express();
const port = process.env.PORT || 3000;

app.get('/', (req, res) => {
  res.send('<!doctype html><html><head><meta charset="utf-8"><title>Node app</title></head><body><h1>Node app is running</h1></body></html>');
});

app.listen(port, '127.0.0.1', () => console.log(`Node app listening on ${port}`));
JS);

        if ($this->hasCommand('npm')) {
            $this->run(['npm', 'install', '--omit=dev'], $appRoot, 600);
        }

        $this->run(['sudo', '-n', (string) config('panel.node_agent', '/usr/local/bin/panel-node'), 'ensure', $this->slug($install->domain), $appRoot, (string) $port], base_path(), 120);

        return "Node.js app started on 127.0.0.1:{$port} with a reverse-proxy domain.";
    }

    private function installGhost(string $appRoot): string
    {
        file_put_contents($appRoot.'/README.txt', "Ghost is expected to listen on 127.0.0.1:2368.\nInstall Ghost with ghost-cli in this directory, or point the reverse proxy at your existing Ghost instance.\n");

        return 'Reverse proxy to Ghost configured (127.0.0.1:2368). Install Ghost in '.$appRoot.' and start it on port 2368.';
    }

    /**
     * @return array{database: string, user: string, password: string}
     */
    private function provisionDatabase(Domain $domain): array
    {
        if (! $this->provisioner->databasesAvailable()) {
            throw new RuntimeException('MySQL admin access is not configured (DB_ADMIN_USERNAME / DB_ADMIN_PASSWORD).');
        }

        $result = $this->provisioner->createDatabase($domain);

        if (! ($result['created'] ?? false) || empty($result['database']) || empty($result['user'])) {
            throw new RuntimeException($result['message'] ?? 'Could not create the database.');
        }

        return [
            'database' => (string) $result['database'],
            'user' => (string) $result['user'],
            'password' => (string) ($result['password'] ?? ''),
        ];
    }

    /**
     * @param  array<string, string>  $values
     */
    private function writeEnv(string $path, array $values): void
    {
        if (! is_file($path)) {
            throw new RuntimeException('The application .env file was not found.');
        }

        $contents = (string) file_get_contents($path);

        foreach ($values as $key => $value) {
            $line = $key.'='.$value;
            $pattern = '/^'.preg_quote($key, '/').'=.*$/m';

            if (preg_match($pattern, $contents) === 1) {
                $contents = (string) preg_replace($pattern, $line, $contents);
            } else {
                $contents = rtrim($contents)."\n".$line."\n";
            }
        }

        file_put_contents($path, $contents);
    }

    private function assertAllowedPath(string $path): void
    {
        $allowed = array_map(fn (string $root): string => rtrim($root, '/'), (array) config('panel.domain_roots', ['/var/www']));

        foreach ($allowed as $root) {
            if ($root !== '' && ($path === $root || str_starts_with($path, $root.'/'))) {
                return;
            }
        }

        throw new RuntimeException("Path {$path} is outside the configured domain roots.");
    }

    private function directoryHasFiles(string $directory): bool
    {
        if (! is_dir($directory)) {
            return false;
        }

        foreach (scandir($directory) ?: [] as $entry) {
            if (! in_array($entry, ['.', '..', '.gitkeep'], true)) {
                return true;
            }
        }

        return false;
    }

    private function temporaryDirectory(): string
    {
        $path = rtrim((string) config('panel.domain_backup_path', storage_path('app/site-backups')), '/').'/app-install-'.bin2hex(random_bytes(5));

        if (! @mkdir($path, 0700, true) && ! is_dir($path)) {
            throw new RuntimeException('Could not create a temporary directory.');
        }

        return $path;
    }

    private function copyDirectory(string $source, string $destination): void
    {
        if (! is_dir($destination) && ! @mkdir($destination, 0755, true) && ! is_dir($destination)) {
            throw new RuntimeException("Could not create {$destination}.");
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($source, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST,
        );

        foreach ($iterator as $item) {
            $target = $destination.'/'.$iterator->getSubPathname();
            $item->isDir() ? @mkdir($target, 0755, true) : @copy($item->getPathname(), $target);
        }
    }

    private function removeDirectory(string $path): void
    {
        if (! is_dir($path)) {
            return;
        }

        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($items as $item) {
            $item->isDir() && ! $item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }

        @rmdir($path);
    }

    private function slug(string $domain): string
    {
        return substr(preg_replace('/[^a-z0-9]+/', '-', strtolower($domain)) ?: 'app', 0, 40);
    }

    private function phpBinary(string $version): string
    {
        $candidate = '/usr/bin/php'.preg_replace('/[^0-9.]/', '', $version);

        return is_executable($candidate) ? $candidate : 'php';
    }

    private function hasCommand(string $command): bool
    {
        $process = new Process(['which', $command]);
        $process->run();

        return $process->isSuccessful();
    }

    /**
     * @param  list<string>  $command
     */
    private function run(array $command, string $cwd, int $timeout): string
    {
        $process = new Process($command, $cwd);
        $process->setTimeout($timeout);
        $process->run();

        if (! $process->isSuccessful()) {
            throw new RuntimeException('Command failed: '.implode(' ', array_slice($command, 0, 3)).' — '.trim($process->getErrorOutput() ?: $process->getOutput() ?: 'unknown error'));
        }

        return $process->getOutput();
    }
}
