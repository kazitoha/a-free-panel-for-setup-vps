<?php

namespace App\Services\Connect;

use App\Models\ConnectPeer;
use App\Services\Support\ActivityLogger;
use Throwable;

class ConnectSyncManager
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_APPLYING = 'applying';

    public const STATUS_WAITING = 'waiting';

    public const STATUS_SYNCED = 'synced';

    public const STATUS_FAILED = 'failed';

    public const STEP_SYNCTHING = 'syncthing';

    public const STEP_MYSQL = 'mysql';

    public const STEP_FOLDERS = 'folders';

    private const MASTER_SERVER_ID = 101;

    private const SLAVE_SERVER_ID = 202;

    private const PUBLIC_STRING_KEYS = [
        'replication_user',
        'replication_password',
        'master_device_id',
        'slave_device_id',
        'permissions_hash',
    ];

    private const PUBLIC_BOOL_KEYS = [
        'master_mysql_ready',
        'master_syncthing_ready',
        'master_ready',
        'slave_mysql_ready',
        'slave_syncthing_ready',
        'slave_ready',
    ];

    public function __construct(
        private PeerClient $client,
        private ConnectAgent $agent,
        private SyncthingClientFactory $syncthing,
        private ActivityLogger $activity,
    ) {}

    public function peer(): ?ConnectPeer
    {
        return ConnectPeer::query()->latest('id')->first();
    }

    /**
     * Reset failed/partial steps so the scheduler retries the sync.
     */
    public function requestRetry(ConnectPeer $peer): void
    {
        if (! $peer->isConnected()) {
            throw new ConnectException('Connect the two servers before syncing.', 422);
        }

        $this->resetForRetry($peer);
    }

    /**
     * Ask the peer to reset its failed steps so one Retry click fixes both sides.
     */
    public function requestPeerRetry(ConnectPeer $peer): void
    {
        $response = $this->client->retry($peer);

        $peer->peer_sync_status = is_string($response['sync_status'] ?? null) ? $response['sync_status'] : null;
        $peer->peer_sync_error = is_string($response['sync_error'] ?? null) ? $response['sync_error'] : null;
        $peer->peer_sync_steps = is_array($response['sync_steps'] ?? null) ? $response['sync_steps'] : null;
        $peer->peer_sync_at = now();
        $peer->save();
    }

    /**
     * Handle a signed retry request from the peer.
     *
     * @return array<string, mixed>
     */
    public function receiveRetry(ConnectPeer $peer): array
    {
        if ($peer->isConnected()) {
            $this->resetForRetry($peer);
        }

        return [
            'ok' => true,
            'sync_status' => $peer->sync_status,
            'sync_steps' => $peer->sync_steps,
            'sync_error' => $peer->sync_error,
        ];
    }

    private function resetForRetry(ConnectPeer $peer): void
    {
        $steps = is_array($peer->sync_steps) ? $peer->sync_steps : [];

        foreach ($steps as $key => $step) {
            if (is_array($step) && in_array($step['status'] ?? null, ['failed', 'running'], true)) {
                $steps[$key] = ['status' => 'pending', 'message' => null];
            }
        }

        $plan = $this->plan($peer);
        $this->clearReadyFlags($plan);

        $peer->sync_plan = $plan;
        $peer->sync_steps = $steps === [] ? null : $steps;
        $peer->sync_status = self::STATUS_PENDING;
        $peer->sync_error = null;
        $peer->sync_finished_at = null;
        $peer->save();
    }

    public function apply(ConnectPeer $peer): void
    {
        if (! $peer->isConnected()) {
            return;
        }

        if ($peer->sync_status === null) {
            $peer->sync_status = self::STATUS_PENDING;
            $peer->save();
        }

        if (! in_array($peer->sync_status, [self::STATUS_PENDING, self::STATUS_APPLYING, self::STATUS_WAITING], true)) {
            return;
        }

        $firstRun = $peer->sync_started_at === null;

        $peer->sync_status = self::STATUS_APPLYING;
        $peer->sync_error = null;
        $peer->sync_steps = $this->initializeSteps($peer);
        $peer->sync_started_at ??= now();
        $peer->save();

        if ($firstRun) {
            $this->activity->log(
                'connect.sync_started',
                'Started applying the sync plan (MySQL master–slave + Syncthing)',
                ['local_role' => $peer->localRole(), 'permissions' => $peer->permissions],
                subject: $peer,
            );
        }

        try {
            if ($peer->localIsMaster()) {
                $this->applyMaster($peer);
            } else {
                $this->applySlave($peer);
            }
        } catch (ConnectException $exception) {
            $this->fail($peer, $exception->getMessage());
        } catch (Throwable $exception) {
            report($exception);
            $this->fail($peer, 'Sync setup failed: '.$exception->getMessage());
        }
    }

    /**
     * Merge the peer's public sync plan keys into our own plan (signed API).
     *
     * @param  array<string, mixed>  $incoming
     * @return array<string, mixed>
     */
    public function receivePlan(ConnectPeer $peer, array $incoming): array
    {
        $plan = $this->mergePublicPlan($this->plan($peer), $incoming);

        $peer->sync_plan = $plan;
        $peer->last_seen_at = now();
        $peer->save();

        return [
            'ok' => true,
            'plan' => $this->publicPlan($plan),
            'sync_status' => $peer->sync_status,
            'sync_steps' => $peer->sync_steps,
            'sync_error' => $peer->sync_error,
            'sync_started_at' => $peer->sync_started_at?->toIso8601String(),
            'sync_finished_at' => $peer->sync_finished_at?->toIso8601String(),
        ];
    }

    public function isSynced(ConnectPeer $peer): bool
    {
        return $peer->sync_status === self::STATUS_SYNCED;
    }

    /**
     * @return array<string, mixed>
     */
    public function plan(ConnectPeer $peer): array
    {
        return is_array($peer->sync_plan) ? $peer->sync_plan : [];
    }

    private function applyMaster(ConnectPeer $peer): void
    {
        $this->runStep(
            $peer,
            self::STEP_SYNCTHING,
            function () use ($peer): void {
                $this->ensureSyncthing($peer, 'master_device_id');
            },
            'Installing and starting Syncthing…',
        );

        $this->runStep(
            $peer,
            self::STEP_MYSQL,
            function () use ($peer): void {
                $credentials = $this->ensureReplicationCredentials($peer);

                $this->agent->mysqlMaster([
                    'replica_host' => $this->peerHost($peer),
                    'replica_user' => $credentials['replication_user'],
                    'replica_password' => $credentials['replication_password'],
                    'server_id' => (string) self::MASTER_SERVER_ID,
                ]);

                $this->updatePlan($peer, ['master_mysql_ready' => true]);
            },
            'Configuring MySQL master, firewall and replication user…',
        );

        if ($this->exchangeOrWait($peer) === null) {
            return;
        }

        $plan = $this->plan($peer);

        if ($this->selectedFolders($peer) !== [] && ! empty($plan['slave_device_id'])) {
            $this->runStep(
                $peer,
                self::STEP_FOLDERS,
                function () use ($peer): void {
                    $this->configureSyncthingFolders($peer, 'master_device_id', 'slave_device_id');
                    $this->updatePlan($peer, ['master_syncthing_ready' => true]);
                },
                'Sharing the selected folders with Server 2…',
            );
        }

        $ownDone = $this->stepsDone($this->steps($peer));

        if ($ownDone) {
            $this->updatePlan($peer, ['master_ready' => true]);
        }

        if ($this->exchangeOrWait($peer) === null) {
            return;
        }

        $plan = $this->plan($peer);

        if ($ownDone && ($plan['slave_ready'] ?? false) === true) {
            $this->markSynced($peer);

            return;
        }

        $this->markWaiting($peer, 'Waiting for Server 2 to finish the replica and folder setup.');
    }

    private function applySlave(ConnectPeer $peer): void
    {
        $this->runStep(
            $peer,
            self::STEP_SYNCTHING,
            function () use ($peer): void {
                $deviceId = $this->ensureSyncthing($peer, 'slave_device_id');
                $this->updatePlan($peer, ['slave_device_id' => $deviceId]);
            },
            'Installing and starting Syncthing…',
        );

        if ($this->exchangeOrWait($peer) === null) {
            return;
        }

        $plan = $this->plan($peer);
        $databases = $this->selectedDatabases($peer);

        if ($databases !== []) {
            if (empty($plan['replication_user']) || empty($plan['replication_password'])) {
                $this->markWaiting($peer, 'Waiting for Server 1 to prepare the MySQL master and share replication credentials.');

                return;
            }

            $this->runStep(
                $peer,
                self::STEP_MYSQL,
                function () use ($peer): void {
                    $plan = $this->plan($peer);

                    $this->agent->mysqlReplica([
                        'master_host' => $this->peerHost($peer),
                        'master_port' => '3306',
                        'master_user' => (string) $plan['replication_user'],
                        'master_password' => (string) $plan['replication_password'],
                        'server_id' => (string) self::SLAVE_SERVER_ID,
                        'databases' => implode(',', $this->selectedDatabases($peer)),
                    ]);

                    $this->updatePlan($peer, ['slave_mysql_ready' => true]);
                },
                'Backing up local copies, importing Server 1 databases and starting MySQL replication — this can take a few minutes…',
            );
        }

        $plan = $this->plan($peer);

        if ($this->selectedFolders($peer) !== [] && ! empty($plan['master_device_id'])) {
            $this->runStep(
                $peer,
                self::STEP_FOLDERS,
                function () use ($peer): void {
                    $this->configureSyncthingFolders($peer, 'slave_device_id', 'master_device_id');
                    $this->updatePlan($peer, ['slave_syncthing_ready' => true]);
                },
                'Joining Server 1 folders through Syncthing…',
            );
        }

        $ownDone = $this->stepsDone($this->steps($peer));

        if ($ownDone) {
            $this->updatePlan($peer, ['slave_ready' => true]);
        }

        if ($this->exchangeOrWait($peer) === null) {
            return;
        }

        $plan = $this->plan($peer);

        if ($ownDone && ($plan['master_ready'] ?? false) === true) {
            $this->markSynced($peer);

            return;
        }

        $this->markWaiting(
            $peer,
            $ownDone
                ? 'Waiting for Server 1 to finish its side of the sync.'
                : 'Waiting for Server 1 to share its Syncthing device details.',
        );
    }

    private function runStep(ConnectPeer $peer, string $key, callable $callback, ?string $runningMessage = null): void
    {
        $steps = $this->steps($peer);

        if (in_array($steps[$key]['status'] ?? null, ['done', 'skipped'], true)) {
            return;
        }

        $this->setStep($peer, $key, 'running', $runningMessage);

        try {
            $callback();
        } catch (Throwable $exception) {
            $message = $exception->getMessage() !== '' ? $exception->getMessage() : 'The sync step failed.';
            $this->setStep($peer, $key, 'failed', $message);

            throw $exception instanceof ConnectException
                ? $exception
                : new ConnectException($message, 500, $exception);
        }

        $this->setStep($peer, $key, 'done', null);
    }

    private function ensureSyncthing(ConnectPeer $peer, string $roleKey): string
    {
        $result = $this->agent->syncthingEnsure([
            'peer_host' => $this->peerHost($peer),
        ]);

        $apiKey = is_string($result['api_key'] ?? null) ? $result['api_key'] : '';
        $deviceId = is_string($result['device_id'] ?? null) ? $result['device_id'] : '';

        if ($apiKey === '' || $deviceId === '') {
            throw new ConnectException('Syncthing did not return its API key or device ID.');
        }

        $this->updatePlan($peer, [
            '_local_syncthing_api_key' => $apiKey,
            $roleKey => $deviceId,
        ]);

        return $deviceId;
    }

    private function configureSyncthingFolders(ConnectPeer $peer, string $localDeviceKey, string $remoteDeviceKey): void
    {
        $plan = $this->plan($peer);
        $apiKey = (string) ($plan['_local_syncthing_api_key'] ?? '');
        $localDeviceId = (string) ($plan[$localDeviceKey] ?? '');
        $remoteDeviceId = (string) ($plan[$remoteDeviceKey] ?? '');

        if ($apiKey === '' || $localDeviceId === '' || $remoteDeviceId === '') {
            throw new ConnectException('Syncthing device IDs or its API key are not available yet.');
        }

        $client = $this->syncthing->make($apiKey);
        $peerHost = $this->peerHost($peer);
        $peerName = $peer->label !== '' ? $peer->label : 'Panel peer';

        $client->ensureDevice($remoteDeviceId, $peerName, 'tcp://'.$peerHost.':22000');

        $permissions = ConnectPermissions::normalize($peer->permissions ?? []);
        $shareEnv = $permissions['share_env'];

        foreach ($this->selectedFolders($peer) as $folder) {
            $this->assertShareableFolder($folder);

            if (! is_dir($folder) && ! @mkdir($folder, 0755, true) && ! is_dir($folder)) {
                throw new ConnectException('Folder does not exist and could not be created on this server: '.$folder);
            }

            $client->ensureFolder(
                $this->folderId($folder),
                basename($folder),
                $folder,
                $localDeviceId,
                $remoteDeviceId,
            );

            $this->writeStignore($folder, $shareEnv);
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function exchangeOrWait(ConnectPeer $peer): ?array
    {
        try {
            $response = $this->exchange($peer);

            if ($peer->sync_error !== null) {
                $peer->sync_error = null;
                $peer->save();
            }

            return $response;
        } catch (ConnectException $exception) {
            $peer->sync_status = self::STATUS_WAITING;
            $peer->sync_error = 'Waiting for the other server: '.$exception->getMessage();
            $peer->save();

            return null;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function exchange(ConnectPeer $peer): array
    {
        $plan = $this->plan($peer);
        $response = $this->client->sync($peer, $this->publicPlan($plan));
        $remotePlan = $response['plan'] ?? null;

        if (is_array($remotePlan)) {
            $peer->sync_plan = $this->mergePublicPlan($plan, $remotePlan);
        }

        $peer->peer_sync_status = is_string($response['sync_status'] ?? null) ? $response['sync_status'] : null;
        $peer->peer_sync_error = is_string($response['sync_error'] ?? null) ? $response['sync_error'] : null;
        $peer->peer_sync_steps = is_array($response['sync_steps'] ?? null) ? $response['sync_steps'] : null;
        $peer->peer_sync_at = now();
        $peer->last_seen_at = now();
        $peer->save();

        return $response;
    }

    /**
     * @return array{replication_user: string, replication_password: string}
     */
    private function ensureReplicationCredentials(ConnectPeer $peer): array
    {
        $plan = $this->plan($peer);
        $user = $plan['replication_user'] ?? null;
        $password = $plan['replication_password'] ?? null;

        if (is_string($user) && preg_match('/^[A-Za-z0-9_]{1,32}$/', $user) === 1
            && is_string($password) && strlen($password) >= 16 && strlen($password) <= 32) {
            return ['replication_user' => $user, 'replication_password' => $password];
        }

        $credentials = [
            'replication_user' => 'panel_repl',
            'replication_password' => bin2hex(random_bytes(16)),
        ];

        $this->updatePlan($peer, $credentials);

        return $credentials;
    }

    private function markSynced(ConnectPeer $peer): void
    {
        $peer->sync_status = self::STATUS_SYNCED;
        $peer->sync_error = null;
        $peer->sync_finished_at = now();
        $peer->save();

        $this->activity->log(
            'connect.synced',
            'Servers synced — MySQL replication and folder sharing are configured',
            [
                'local_role' => $peer->localRole(),
                'databases' => $this->selectedDatabases($peer),
                'folders' => $this->selectedFolders($peer),
            ],
            subject: $peer,
        );
    }

    private function markWaiting(ConnectPeer $peer, string $message): void
    {
        $peer->sync_status = self::STATUS_WAITING;
        $peer->sync_error = $message;
        $peer->save();
    }

    private function fail(ConnectPeer $peer, string $message): void
    {
        $peer->sync_status = self::STATUS_FAILED;
        $peer->sync_error = $message;
        $peer->save();

        $this->activity->log(
            'connect.sync_failed',
            'Sync setup failed: '.$message,
            ['local_role' => $peer->localRole()],
            subject: $peer,
        );
    }

    /**
     * @return array<string, array{status: string, message: ?string}>
     */
    private function initializeSteps(ConnectPeer $peer): array
    {
        $existing = is_array($peer->sync_steps) ? $peer->sync_steps : [];
        $hasFolders = $this->selectedFolders($peer) !== [];
        $hasDatabases = $this->selectedDatabases($peer) !== [];

        $defaults = [
            self::STEP_SYNCTHING => $hasFolders
                ? ['status' => 'pending', 'message' => null]
                : ['status' => 'skipped', 'message' => 'No folders selected for Syncthing.'],
            self::STEP_MYSQL => $hasDatabases
                ? ['status' => 'pending', 'message' => null]
                : ['status' => 'skipped', 'message' => 'No databases selected for MySQL replication.'],
            self::STEP_FOLDERS => $hasFolders
                ? ['status' => 'pending', 'message' => null]
                : ['status' => 'skipped', 'message' => 'No folders selected for Syncthing.'],
        ];

        foreach ($defaults as $key => $default) {
            if (! isset($existing[$key]) || ! is_array($existing[$key])) {
                $existing[$key] = $default;

                continue;
            }

            if (! $hasFolders && in_array($key, [self::STEP_SYNCTHING, self::STEP_FOLDERS], true)
                && ($existing[$key]['status'] ?? null) !== 'done') {
                $existing[$key] = $default;
            }

            if (! $hasDatabases && $key === self::STEP_MYSQL && ($existing[$key]['status'] ?? null) !== 'done') {
                $existing[$key] = $default;
            }
        }

        /** @var array<string, array{status: string, message: ?string}> $existing */
        return $existing;
    }

    /**
     * @return array<string, array{status: string, message: ?string}>
     */
    private function steps(ConnectPeer $peer): array
    {
        $steps = $this->initializeSteps($peer);

        return $steps;
    }

    private function setStep(ConnectPeer $peer, string $key, string $status, ?string $message): void
    {
        $steps = is_array($peer->sync_steps) ? $peer->sync_steps : [];
        $steps[$key] = ['status' => $status, 'message' => $message];
        $peer->sync_steps = $steps;
        $peer->save();
    }

    /**
     * @param  array<string, array{status: string, message: ?string}>  $steps
     */
    private function stepsDone(array $steps): bool
    {
        foreach ($steps as $step) {
            if (! in_array($step['status'] ?? null, ['done', 'skipped'], true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return list<string>
     */
    private function selectedDatabases(ConnectPeer $peer): array
    {
        return ConnectPermissions::normalize($peer->permissions ?? [])['databases'];
    }

    /**
     * @return list<string>
     */
    private function selectedFolders(ConnectPeer $peer): array
    {
        return ConnectPermissions::normalize($peer->permissions ?? [])['folders'];
    }

    private function assertShareableFolder(string $folder): void
    {
        $folder = rtrim($folder, '/');

        if ($folder === '' || $folder[0] !== '/' || preg_match('#^/[A-Za-z0-9._/-]+$#', $folder) !== 1 || str_contains($folder, '..')) {
            throw new ConnectException('The selected folder is not a valid absolute path: '.$folder);
        }

        foreach ((array) config('panel.domain_roots', ['/var/www']) as $root) {
            $root = rtrim((string) $root, '/');

            if ($root !== '' && ($folder === $root || str_starts_with($folder, $root.'/'))) {
                return;
            }
        }

        throw new ConnectException('The selected folder must be under '.implode(', ', (array) config('panel.domain_roots', ['/var/www'])).': '.$folder);
    }

    private function folderId(string $folder): string
    {
        return 'panel-'.substr(hash('sha256', rtrim($folder, '/')), 0, 12);
    }

    private function writeStignore(string $folder, bool $shareEnv): void
    {
        $lines = [
            '.git',
            'node_modules',
            'vendor',
            'bootstrap/cache',
            'storage/logs',
            'storage/framework/cache',
            'storage/framework/sessions',
            'storage/framework/views',
            'storage/app/backups',
            'storage/app/caddy-drafts',
            'storage/app/composer-home',
            'storage/app/file-trash',
            '*.log',
            '*.tmp',
        ];

        if (! $shareEnv) {
            $lines[] = '.env';
            $lines[] = '.env.*';
        }

        if (str_starts_with(basename(rtrim($folder, '/')), 'phpmyadmin')) {
            // phpMyAdmin's config contains server-local panel/phpMyAdmin URLs.
            $lines[] = 'config.inc.php';
        }

        $contents = implode("\n", $lines)."\n";
        $path = rtrim($folder, '/').'/.stignore';

        if (is_file($path) && @file_get_contents($path) === $contents) {
            return;
        }

        if (@file_put_contents($path, $contents) === false) {
            throw new ConnectException('Could not write .stignore inside '.$folder.'. Make the folder writable by www-data.');
        }
    }

    private function peerHost(ConnectPeer $peer): string
    {
        $host = parse_url($peer->url, PHP_URL_HOST);

        if (! is_string($host) || $host === '') {
            throw new ConnectException('The connected peer URL has no host.');
        }

        $host = trim($host, '[]');

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return $host;
        }

        $resolved = gethostbyname($host);

        return filter_var($resolved, FILTER_VALIDATE_IP) !== false ? $resolved : $host;
    }

    /**
     * @param  array<string, mixed>  $changes
     */
    private function updatePlan(ConnectPeer $peer, array $changes): void
    {
        $peer->sync_plan = array_merge($this->plan($peer), $changes);
        $peer->save();
    }

    /**
     * @param  array<string, mixed>  $plan
     * @return array<string, mixed>
     */
    private function publicPlan(array $plan): array
    {
        $public = [];

        foreach (self::PUBLIC_STRING_KEYS as $key) {
            if (isset($plan[$key]) && is_string($plan[$key]) && $plan[$key] !== '') {
                $public[$key] = $plan[$key];
            }
        }

        foreach (self::PUBLIC_BOOL_KEYS as $key) {
            if (array_key_exists($key, $plan)) {
                $public[$key] = (bool) $plan[$key];
            }
        }

        return $public;
    }

    /**
     * @param  array<string, mixed>  $local
     * @param  array<string, mixed>  $incoming
     * @return array<string, mixed>
     */
    private function mergePublicPlan(array $local, array $incoming): array
    {
        foreach ($incoming as $key => $value) {
            if (! is_string($key) || str_starts_with($key, '_')) {
                continue;
            }

            if (in_array($key, self::PUBLIC_BOOL_KEYS, true)) {
                $local[$key] = (bool) $value;

                continue;
            }

            if (! in_array($key, self::PUBLIC_STRING_KEYS, true) || ! is_string($value)) {
                continue;
            }

            $valid = match ($key) {
                'replication_user' => preg_match('/^[A-Za-z0-9_]{1,32}$/', $value) === 1,
                'replication_password' => strlen($value) >= 16 && strlen($value) <= 128 && preg_match('/^[\x21-\x7e]+$/', $value) === 1,
                'master_device_id', 'slave_device_id' => preg_match('/^[A-Z0-9-]{10,80}$/', $value) === 1,
                'permissions_hash' => preg_match('/^[a-f0-9]{64}$/', $value) === 1,
                default => false,
            };

            if (! $valid) {
                throw new ConnectException('The other server sent an invalid sync plan value for '.$key.'.', 422);
            }

            $local[$key] = $value;
        }

        return $local;
    }

    /**
     * @param  array<string, mixed>  $plan
     */
    private function clearReadyFlags(array &$plan): void
    {
        foreach (self::PUBLIC_BOOL_KEYS as $key) {
            unset($plan[$key]);
        }
    }
}
