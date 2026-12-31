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
}
