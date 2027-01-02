<?php

namespace App\Services\Operations;

use App\Models\ComponentInstall;
use App\Models\PanelMeta;
use App\Models\User;
use App\Services\Dns\PowerDnsClient;
use App\Services\Support\ActivityLogger;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Throwable;

class ServerSetup
{
    public const ONBOARDING_KEY = 'setup.onboarding_complete';

    /**
     * Optional components the panel can install with one click.
     *
     * @var array<string, array{label: string, description: string}>
     */
    public const COMPONENTS = [
        'mysql' => [
            'label' => 'MySQL',
            'description' => 'Database server used by the Database pages, phpMyAdmin and PowerDNS.',
        ],
        'phpmyadmin' => [
            'label' => 'phpMyAdmin',
            'description' => 'Web database browser opened from the Databases page with automatic panel sign-in. Installing it also installs MySQL if needed.',
        ],
        'powerdns' => [
            'label' => 'PowerDNS',
            'description' => 'Authoritative DNS server with a loopback API for the Domains page. Requires MySQL. The installer connects it to the panel automatically; run this again if it shows as not installed.',
        ],
        'fail2ban' => [
            'label' => 'fail2ban',
            'description' => 'Blocks IPs that repeatedly fail SSH logins and protects your SSH port.',
        ],
        'mailu' => [
            'label' => 'Mailu',
            'description' => 'Full mail server with webmail and admin UI. Requires a mail hostname whose DNS points at this server.',
        ],
        'postgresql' => [
            'label' => 'PostgreSQL',
            'description' => 'PostgreSQL database server with an admin role for the PostgreSQL page.',
        ],
    ];

    public function __construct(
        private SetupAgent $agent,
        private ActivityLogger $activity,
    ) {}

    /**
     * @return list<string>
     */
    public function componentKeys(): array
    {
        return array_keys(self::COMPONENTS);
    }

    public function isInstalled(string $component): bool
    {
        return match ($component) {
            'mysql' => is_executable('/usr/sbin/mysqld')
                || is_executable('/usr/sbin/mariadbd')
                || is_executable('/usr/bin/mysqld_safe'),
            'phpmyadmin' => is_file(rtrim((string) config('panel.phpmyadmin_path', '/var/www/phpmyadmin'), '/').'/index.php')
                && is_file(rtrim((string) config('panel.phpmyadmin_path', '/var/www/phpmyadmin'), '/').'/config.inc.php'),
            'powerdns' => (is_executable('/usr/sbin/pdns_server')
                || is_executable('/usr/bin/pdns_server'))
                && app(PowerDnsClient::class)->configured(),
            'fail2ban' => is_executable('/usr/bin/fail2ban-server')
                || is_executable('/usr/sbin/fail2ban-server')
                || is_file('/etc/fail2ban/jail.conf'),
            'mailu' => $this->mailuEnvFile() !== null,
            'docker' => is_executable('/usr/bin/docker') || is_executable('/usr/local/bin/docker'),
            'caddy' => is_executable('/usr/bin/caddy') || is_executable('/usr/local/bin/caddy'),
            'postgresql' => is_executable('/usr/bin/psql') || is_file('/usr/lib/postgresql'),
            'php' => true,
            default => false,
        };
    }

    public function agentAvailable(): bool
    {
        return $this->agent->available();
    }

    public function shouldShowOnboarding(User $user): bool
    {
        return $user->isAdmin() && PanelMeta::get(self::ONBOARDING_KEY) !== '1';
    }

    public function markOnboardingComplete(): void
    {
        if (PanelMeta::get(self::ONBOARDING_KEY) !== '1') {
            PanelMeta::put(self::ONBOARDING_KEY, '1');
        }
    }

    /**
     * Status rows for the first-run setup page and dashboard.
     *
     * @return list<array{component: string, label: string, description: string, installed: bool, installable: bool, pending: ?string, last_status: ?string}>
     */
    public function statuses(): array
    {
        $jobs = ComponentInstall::query()
            ->whereIn('component', $this->componentKeys())
            ->latest('id')
            ->get()
            ->groupBy('component');

        $rows = [[
            'component' => 'php',
            'label' => 'PHP',
            'description' => 'PHP '.PHP_VERSION.' runtime with the extensions the panel needs.',
            'installed' => true,
            'installable' => false,
            'pending' => null,
            'last_status' => null,
        ], [
            'component' => 'caddy',
            'label' => 'Caddy',
            'description' => 'Web server and automatic HTTPS.',
            'installed' => $this->isInstalled('caddy'),
            'installable' => false,
            'pending' => null,
            'last_status' => null,
        ]];

        foreach (self::COMPONENTS as $component => $meta) {
            $componentJobs = $jobs->get($component, collect());
            $pending = $componentJobs->first(
                fn (ComponentInstall $job): bool => in_array($job->status, [ComponentInstall::STATUS_REQUESTED, ComponentInstall::STATUS_RUNNING], true),
            );
            $latest = $componentJobs->first();

            $rows[] = [
                'component' => $component,
                'label' => $meta['label'],
                'description' => $meta['description'],
                'installed' => $this->isInstalled($component),
                'installable' => true,
                'pending' => $pending?->status,
                'last_status' => $latest?->status,
            ];
        }

        $rows[] = [
            'component' => 'docker',
            'label' => 'Docker',
            'description' => 'Container runtime used by Mailu. It is installed automatically with Mailu.',
            'installed' => $this->isInstalled('docker'),
            'installable' => false,
            'pending' => null,
            'last_status' => null,
        ];

        return $rows;
    }

    /**
     * @return list<string>
     */
    public function missing(): array
    {
        return collect($this->statuses())
            ->filter(fn (array $row): bool => $row['installable'] && ! $row['installed'])
            ->pluck('component')
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public function request(string $component, string $requestedBy, array $options = []): ComponentInstall
    {
        if (! array_key_exists($component, self::COMPONENTS)) {
            throw new RuntimeException('That component cannot be installed from the panel.');
        }

        if ($this->isInstalled($component)) {
            throw new RuntimeException(self::COMPONENTS[$component]['label'].' is already installed.');
        }

        $pending = ComponentInstall::query()
            ->where('component', $component)
            ->whereIn('status', [ComponentInstall::STATUS_REQUESTED, ComponentInstall::STATUS_RUNNING])
            ->exists();

        if ($pending) {
            throw new RuntimeException(self::COMPONENTS[$component]['label'].' installation is already queued or running.');
        }

        $normalized = $component === 'mailu' ? $this->normalizeMailuOptions($options) : [];

        $row = ComponentInstall::query()->create([
            'component' => $component,
            'options' => $normalized === [] ? null : $normalized,
            'status' => ComponentInstall::STATUS_REQUESTED,
            'requested_by' => $requestedBy,
        ]);

        $this->activity->log(
            'setup.request',
            'Queued installation of '.self::COMPONENTS[$component]['label'],
            ['component' => $component],
            subject: $row,
            actor: $requestedBy,
        );

        return $row;
    }

    /**
     * Execute queued component installs. Only the CLI scheduler may call this.
     *
     * @return array{processed: int, failed: int}
     */
    public function runPending(): array
    {
        $processed = 0;
        $failed = 0;

        $pending = ComponentInstall::query()
            ->where('status', ComponentInstall::STATUS_REQUESTED)
            ->oldest('id')
            ->limit(5)
            ->get();

        foreach ($pending as $row) {
            $row->update([
                'status' => ComponentInstall::STATUS_RUNNING,
                'started_at' => now(),
            ]);
            $processed++;

            try {
                $result = $this->agent->install((string) $row->component, (array) ($row->options ?? []));
            } catch (Throwable $exception) {
                $result = [
                    'ok' => false,
                    'exit_code' => null,
                    'output' => $exception->getMessage(),
                ];
            }

            $status = $result['ok'] ? ComponentInstall::STATUS_SUCCESS : ComponentInstall::STATUS_FAILED;

            $row->update([
                'status' => $status,
                'exit_code' => $result['exit_code'],
                'output' => $result['output'],
                'completed_at' => now(),
            ]);

            Cache::forget('server.services');
            Cache::forget('package.upgradable');
            Cache::forget('package.php.available');

            $label = self::COMPONENTS[$row->component]['label'] ?? ucfirst((string) $row->component);

            $this->activity->log(
                'setup.run',
                ($result['ok'] ? 'Installed ' : 'Failed to install ').$label,
                [
                    'component' => $row->component,
                    'ok' => $result['ok'],
                    'exit_code' => $result['exit_code'],
                ],
                subject: $row,
                actor: $row->requested_by,
            );

            if (! $result['ok']) {
                $failed++;
            }
        }

        return ['processed' => $processed, 'failed' => $failed];
    }

    public function defaultMailHostname(): string
    {
        $host = strtolower((string) (parse_url((string) config('app.url', ''), PHP_URL_HOST) ?? ''));

        if ($host === '' || filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return '';
        }

        if (str_starts_with($host, 'panel.')) {
            $host = substr($host, strlen('panel.'));
        }

        return 'mail.'.$host;
    }

    /**
     * @param  array<string, mixed>  $options
     * @return array{mail_hostname: string, mail_domain: string}
     */
    private function normalizeMailuOptions(array $options): array
    {
        $hostname = strtolower(trim((string) ($options['mail_hostname'] ?? '')));
        $domain = strtolower(trim((string) ($options['mail_domain'] ?? '')));

        $pattern = '/^(?=.{1,253}$)(?!-)[a-z0-9-]{1,63}(?<!-)(\.(?!-)[a-z0-9-]{1,63}(?<!-))+$/';

        if (preg_match($pattern, $hostname) !== 1) {
            throw new RuntimeException('Enter a valid mail hostname, for example mail.example.com.');
        }

        if ($domain !== '' && preg_match($pattern, $domain) !== 1) {
            throw new RuntimeException('Enter a valid mail domain, for example example.com.');
        }

        return [
            'mail_hostname' => $hostname,
            'mail_domain' => $domain,
        ];
    }

    private function mailuEnvFile(): ?string
    {
        $configured = trim((string) config('panel.mailu_env_path', ''));

        if ($configured !== '' && is_file($configured)) {
            return $configured;
        }

        foreach ([
            '/mailu/mailu.env',
            '/opt/mailu/mailu.env',
            '/srv/mailu/mailu.env',
            '/etc/mailu/mailu.env',
            '/mailu/.env',
            '/opt/mailu/.env',
            '/srv/mailu/.env',
        ] as $candidate) {
            if (is_file($candidate)) {
                return $candidate;
            }
        }

        return null;
    }
}
