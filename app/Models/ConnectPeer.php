<?php

namespace App\Models;

use App\Services\Connect\ConnectPermissions;
use Illuminate\Database\Eloquent\Model;

class ConnectPeer extends Model
{
    public const ROLE_MASTER = 'master';

    public const ROLE_SLAVE = 'slave';

    public const STATUS_AWAITING_PERMISSION = 'awaiting_permission';

    public const STATUS_AWAITING_PEER = 'awaiting_peer';

    public const STATUS_CONNECTED = 'connected';

    protected $fillable = [
        'installation_id',
        'label',
        'url',
        'role',
        'status',
        'peer_secret',
        'permissions',
        'peer_permissions',
        'remote_inventory',
        'local_approved_at',
        'peer_approved_at',
        'connected_at',
        'last_seen_at',
        'last_error',
        'sync_status',
        'sync_plan',
        'sync_steps',
        'sync_error',
        'sync_started_at',
        'sync_finished_at',
        'peer_sync_status',
        'peer_sync_error',
        'peer_sync_steps',
        'peer_sync_at',
    ];

    protected function casts(): array
    {
        return [
            'peer_secret' => 'encrypted',
            'permissions' => 'array',
            'peer_permissions' => 'array',
            'remote_inventory' => 'array',
            'local_approved_at' => 'datetime',
            'peer_approved_at' => 'datetime',
            'connected_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'sync_plan' => 'encrypted:array',
            'sync_steps' => 'array',
            'sync_started_at' => 'datetime',
            'sync_finished_at' => 'datetime',
            'peer_sync_steps' => 'array',
            'peer_sync_at' => 'datetime',
        ];
    }

    public function peerSyncFailed(): bool
    {
        return $this->peer_sync_status === 'failed';
    }

    /**
     * The peer row stores the *peer's* role, so this server's role is the
     * opposite: invitee = slave, inviter = master.
     */
    public function localRole(): string
    {
        return $this->role === self::ROLE_MASTER ? self::ROLE_SLAVE : self::ROLE_MASTER;
    }

    public function localIsMaster(): bool
    {
        return $this->localRole() === self::ROLE_MASTER;
    }

    public function isConnected(): bool
    {
        return $this->status === self::STATUS_CONNECTED;
    }

    public function isSynced(): bool
    {
        return $this->sync_status === 'synced';
    }

    public function approvedLocally(): bool
    {
        return $this->local_approved_at !== null;
    }

    public function approvedByPeer(): bool
    {
        return $this->peer_approved_at !== null;
    }

    public function permissionsConflict(): bool
    {
        return $this->permissions !== null
            && $this->peer_permissions !== null
            && ! ConnectPermissions::equal($this->permissions, $this->peer_permissions);
    }

    public static function serverName(string $role): string
    {
        return $role === self::ROLE_MASTER ? 'Server 1' : 'Server 2';
    }

    public static function roleLabel(string $role): string
    {
        return self::serverName($role).' ('.ucfirst($role).')';
    }

    public function localRoleLabel(): string
    {
        return self::roleLabel($this->localRole());
    }

    public function peerRoleLabel(): string
    {
        return self::roleLabel($this->role);
    }
}
