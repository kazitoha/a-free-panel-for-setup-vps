<?php

namespace App\Filament\Pages\Concerns;

use App\Models\ActivityLog;
use App\Models\ConnectInvite;
use App\Models\ConnectPeer;
use App\Services\Connect\ConnectInviteManager;
use App\Services\Connect\ConnectManager;
use App\Services\Connect\ConnectPermissions;
use App\Services\Connect\ConnectSyncManager;
use App\Services\Connect\PanelIdentity;
use App\Services\Connect\ServerInventory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Read-only status, inventory and activity presentation for the Connect servers page.
 */
trait PresentsConnectStatus
{
    public function peer(): ?ConnectPeer
    {
        return app(ConnectManager::class)->peer();
    }

    /**
     * @return array{id: string, label: string, url: string}
     */
    public function ownIdentity(): array
    {
        $identity = app(PanelIdentity::class);

        return [
            'id' => $identity->id(),
            'label' => $identity->label(),
            'url' => $identity->ownUrl(),
        ];
    }

    public function activeInvite(): ?ConnectInvite
    {
        return app(ConnectInviteManager::class)->active();
    }

    /**
     * @return list<array{label: string, self: string, peer: string, status: string, detail: ?string}>
     */
    public function comparisonRows(): array
    {
        $peer = $this->peer();

        if ($peer === null) {
            return [];
        }

        return app(ServerInventory::class)->compare(
            app(ServerInventory::class)->build(),
            is_array($peer->remote_inventory) ? $peer->remote_inventory : [],
        );
    }

    /**
     * @return list<string>
     */
    public function sourceDatabases(): array
    {
        $peer = $this->peer();

        if ($peer === null) {
            return [];
        }

        $inventory = app(ServerInventory::class);

        return $inventory->shareableDatabases(
            app(ConnectManager::class)->masterSourceInventory($peer),
        );
    }

    /**
     * @return list<string>
     */
    public function sourceFolders(): array
    {
        $peer = $this->peer();

        if ($peer === null) {
            return [];
        }

        $inventory = app(ServerInventory::class);

        return $inventory->shareableFolders(
            app(ConnectManager::class)->masterSourceInventory($peer),
        );
    }

    /**
     * @return Collection<int, ActivityLog>
     */
    public function recentEvents(): Collection
    {
        return ActivityLog::query()
            ->where('event', 'like', 'connect.%')
            ->latest('id')
            ->limit(15)
            ->get();
    }

    public function statusLabel(): string
    {
        $peer = $this->peer();

        if ($peer === null) {
            return 'Not connected';
        }

        return match ($peer->status) {
            ConnectPeer::STATUS_CONNECTED => 'Connected',
            ConnectPeer::STATUS_AWAITING_PEER => 'Waiting for confirmation',
            default => 'Awaiting data permission',
        };
    }

    public function syncStatusLabel(): string
    {
        $peer = $this->peer();

        if ($peer === null || ! $peer->isConnected()) {
            return 'Not started';
        }

        return match ($peer->sync_status) {
            ConnectSyncManager::STATUS_PENDING => 'Sync queued',
            ConnectSyncManager::STATUS_APPLYING => 'Syncing…',
            ConnectSyncManager::STATUS_WAITING => 'Waiting for peer',
            ConnectSyncManager::STATUS_SYNCED => 'Synced',
            ConnectSyncManager::STATUS_FAILED => 'Sync failed',
            default => 'Not started',
        };
    }

    public function syncStatusBadgeClass(): string
    {
        $peer = $this->peer();

        return match ($peer?->sync_status) {
            ConnectSyncManager::STATUS_SYNCED => 'panel-badge--ok',
            ConnectSyncManager::STATUS_FAILED => 'panel-badge--bad',
            ConnectSyncManager::STATUS_APPLYING, ConnectSyncManager::STATUS_WAITING => 'panel-badge--warn',
            default => 'panel-badge--gray',
        };
    }

    /**
     * @return list<array{key: string, label: string, status: string, message: ?string}>
     */
    public function syncStepRows(): array
    {
        $peer = $this->peer();

        if ($peer === null || ! $peer->isConnected()) {
            return [];
        }

        $isMaster = $peer->localIsMaster();
        $labels = [
            ConnectSyncManager::STEP_SYNCTHING => 'Install and start Syncthing',
            ConnectSyncManager::STEP_MYSQL => $isMaster ? 'Configure MySQL master' : 'Backup and create MySQL replica',
            ConnectSyncManager::STEP_FOLDERS => 'Share selected folders with Syncthing',
        ];

        $permissions = ConnectPermissions::normalize($peer->permissions ?? []);
        $folders = $permissions['folders'];
        $databases = $permissions['databases'];
        $steps = is_array($peer->sync_steps) ? $peer->sync_steps : [];
        $rows = [];

        foreach ($labels as $key => $label) {
            $step = is_array($steps[$key] ?? null) ? $steps[$key] : null;
            $skip = ($folders === [] && in_array($key, [ConnectSyncManager::STEP_SYNCTHING, ConnectSyncManager::STEP_FOLDERS], true))
                || ($databases === [] && $key === ConnectSyncManager::STEP_MYSQL);
            $defaultStatus = $skip ? 'skipped' : 'pending';

            $rows[] = [
                'key' => $key,
                'label' => $label,
                'status' => is_string($step['status'] ?? null) ? $step['status'] : $defaultStatus,
                'message' => is_string($step['message'] ?? null) ? $step['message'] : null,
            ];
        }

        return $rows;
    }

    public function peerSyncStatusLabel(): string
    {
        $peer = $this->peer();

        return match ($peer?->peer_sync_status) {
            ConnectSyncManager::STATUS_PENDING => 'Queued',
            ConnectSyncManager::STATUS_APPLYING => 'Syncing…',
            ConnectSyncManager::STATUS_WAITING => 'Waiting',
            ConnectSyncManager::STATUS_SYNCED => 'Synced',
            ConnectSyncManager::STATUS_FAILED => 'Failed',
            default => 'Not started',
        };
    }

    public function canRetrySync(): bool
    {
        $peer = $this->peer();

        if ($peer === null || ! $peer->isConnected()) {
            return false;
        }

        return in_array($peer->sync_status, [ConnectSyncManager::STATUS_FAILED, ConnectSyncManager::STATUS_WAITING], true)
            || $peer->peerSyncFailed();
    }

    /**
     * One-line health summary shown at the top of the Connect page.
     *
     * @return array{tone: string, title: string, subtitle: string}
     */
    public function syncHealth(?ConnectPeer $peer = null): array
    {
        $peer ??= $this->peer();

        if ($peer === null) {
            return [
                'tone' => 'gray',
                'title' => 'Not connected',
                'subtitle' => 'Generate an invite on Server 1, then paste it on Server 2.',
            ];
        }

        if (! $peer->isConnected()) {
            if ($peer->status === ConnectPeer::STATUS_AWAITING_PERMISSION) {
                return [
                    'tone' => 'warn',
                    'title' => 'Waiting for data permission',
                    'subtitle' => 'Choose the databases and folders to share, then approve them.',
                ];
            }

            if ($peer->permissionsConflict()) {
                return [
                    'tone' => 'warn',
                    'title' => 'Selections differ',
                    'subtitle' => 'Both servers must approve the exact same selection before sync can start.',
                ];
            }

            return [
                'tone' => 'warn',
                'title' => 'Waiting for the other server',
                'subtitle' => 'Approve the same selection on '.($peer->label !== '' ? $peer->label : 'the other server').' to finish pairing.',
            ];
        }

        if ($peer->sync_status === ConnectSyncManager::STATUS_FAILED) {
            return [
                'tone' => 'bad',
                'title' => 'Sync failed',
                'subtitle' => $peer->sync_error ?: 'Open the Data sync section below to retry.',
            ];
        }

        if (! $peer->isSynced()) {
            return [
                'tone' => 'warn',
                'title' => 'Servers connected',
                'subtitle' => $this->syncStatusLabel().' — the scheduler applies the sync plan within a minute.',
            ];
        }

        $mysql = $this->mysqlHealth($peer);

        if ($mysql !== null && ! $mysql['ok']) {
            return [
                'tone' => 'warn',
                'title' => 'Servers connected and synced',
                'subtitle' => 'Folder sync is complete, but MySQL needs attention: '.$mysql['detail'],
            ];
        }

        return [
            'tone' => 'ok',
            'title' => 'Servers connected and synced',
            'subtitle' => 'All approved folders and databases are up to date.',
        ];
    }

    /**
     * Live MySQL master/replica health for this server. Returns null when the
     * admin database connection is unavailable (for example during tests).
     *
     * @return array{ok: bool, label: string, detail: string}|null
     */
    public function mysqlHealth(?ConnectPeer $peer = null): ?array
    {
        $peer ??= $this->peer();

        if ($peer === null || ! config('database.connections.mysql_admin')) {
            return null;
        }

        try {
            $connection = DB::connection('mysql_admin');

            if ($peer->localIsMaster()) {
                $row = null;

                foreach (['SHOW BINARY LOG STATUS', 'SHOW MASTER STATUS'] as $statement) {
                    try {
                        $result = $connection->select($statement);

                        if ($result !== []) {
                            $row = (array) $result[0];

                            break;
                        }
                    } catch (Throwable) {
                        // MySQL 8.4 renamed SHOW MASTER STATUS; try the next form.
                    }
                }

                if ($row === null || empty($row['File']) || empty($row['Position'])) {
                    return null;
                }

                return [
                    'ok' => true,
                    'label' => 'MySQL master active',
                    'detail' => $row['File'].':'.$row['Position'],
                ];
            }

            $result = $connection->select('SHOW REPLICA STATUS');

            if ($result === []) {
                $result = $connection->select('SHOW SLAVE STATUS');
            }

            if ($result === []) {
                return [
                    'ok' => false,
                    'label' => 'MySQL replica not configured',
                    'detail' => 'Run the sync again to configure replication.',
                ];
            }

            $row = (array) $result[0];
            $io = (string) ($row['Replica_IO_Running'] ?? $row['Slave_IO_Running'] ?? '');
            $sql = (string) ($row['Replica_SQL_Running'] ?? $row['Slave_SQL_Running'] ?? '');
            $lag = $row['Seconds_Behind_Source'] ?? $row['Seconds_Behind_Master'] ?? null;
            $error = trim((string) ($row['Last_SQL_Error'] ?? $row['Last_IO_Error'] ?? ''));
            $ok = $io === 'Yes' && $sql === 'Yes' && $error === '';

            $detail = 'IO '.($io !== '' ? $io : '?').' · SQL '.($sql !== '' ? $sql : '?');

            if ($lag !== null && $lag !== '') {
                $detail .= ' · lag '.$lag.'s';
            }

            if ($error !== '') {
                $detail .= ' · '.$error;
            }

            return [
                'ok' => $ok,
                'label' => $ok ? 'MySQL replica running' : 'MySQL replica needs attention',
                'detail' => $detail,
            ];
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @return list<string>
     */
    public function unsharedDatabases(): array
    {
        $peer = $this->peer();

        if ($peer === null) {
            return [];
        }

        $shared = ConnectPermissions::normalize($peer->permissions ?? [])['databases'];

        return array_values(array_diff($this->sourceDatabases(), $shared));
    }

    /**
     * @return list<string>
     */
    public function unsharedFolders(): array
    {
        $peer = $this->peer();

        if ($peer === null) {
            return [];
        }

        $shared = ConnectPermissions::normalize($peer->permissions ?? [])['folders'];

        return array_values(array_diff($this->sourceFolders(), $shared));
    }

    /**
     * Items that exist only on this server (Server 2) and therefore cannot be
     * copied from Server 1. Shown as a clear explanation instead of an add button.
     *
     * @return list<string>
     */
    public function localOnlyDatabases(): array
    {
        $peer = $this->peer();

        if ($peer === null || $peer->localIsMaster()) {
            return [];
        }

        $inventory = app(ServerInventory::class);
        $master = $inventory->shareableDatabases(app(ConnectManager::class)->masterSourceInventory($peer));
        $local = $inventory->shareableDatabases($inventory->build());

        return array_values(array_diff($local, $master));
    }

    /**
     * @return list<string>
     */
    public function localOnlyFolders(): array
    {
        $peer = $this->peer();

        if ($peer === null || $peer->localIsMaster()) {
            return [];
        }

        $inventory = app(ServerInventory::class);
        $master = $inventory->shareableFolders(app(ConnectManager::class)->masterSourceInventory($peer));
        $local = $inventory->shareableFolders($inventory->build());

        return array_values(array_diff($local, $master));
    }

    public function hasUnsharedItems(): bool
    {
        return $this->unsharedDatabases() !== []
            || $this->unsharedFolders() !== []
            || $this->localOnlyDatabases() !== []
            || $this->localOnlyFolders() !== [];
    }
}
