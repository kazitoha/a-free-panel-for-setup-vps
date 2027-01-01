<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ActivityLog extends Model
{
    public const UPDATED_AT = null;

    /**
     * Human readable labels for every audited event.
     *
     * @var array<string, string>
     */
    public const EVENTS = [
        'auth.login' => 'Signed in',
        'auth.login_failed' => 'Failed sign-in',
        'auth.login_throttled' => 'Sign-in throttled',
        'auth.logout' => 'Signed out',
        'auth.session_revoke' => 'Session revoked',
        'file.create' => 'File created',
        'file.create_directory' => 'Folder created',
        'file.update' => 'File edited',
        'file.rename' => 'Renamed',
        'file.delete' => 'Moved to trash',
        'file.restore' => 'Restored from trash',
        'file.delete_forever' => 'Deleted permanently',
        'file.empty_trash' => 'Trash emptied',
        'file.move' => 'Moved',
        'file.permission.request' => 'Permission change queued',
        'file.permission.apply' => 'Permission change applied',
        'file.copy' => 'Copied',
        'file.upload' => 'Uploaded',
        'file.extract' => 'Archive extracted',
        'file.archive' => 'Archive downloaded',
        'terminal.run' => 'Terminal command',
        'backup.request' => 'Backup queued',
        'backup.schedule' => 'Backup schedule changed',
        'backup.run' => 'Backup run',
        'backup.prune' => 'Old backups pruned',
        'backup.verify' => 'Backup verified',
        'backup.offsite.upload' => 'Uploaded offsite backup',
        'backup.offsite.drill' => 'Offsite restore drill',
        'caddy.request' => 'Web server config queued',
        'caddy.cancel' => 'Web server config cancelled',
        'caddy.apply' => 'Web server config applied',
        'firewall.request' => 'Firewall rule queued',
        'firewall.delete_request' => 'Firewall rule removal queued',
        'firewall.apply' => 'Firewall changes applied',
        'update.request' => 'Package update queued',
        'update.request_all' => 'All package updates queued',
        'update.run' => 'Package updates run',
        'php.install' => 'PHP version install queued',
        'php.uninstall' => 'PHP version uninstall queued',
        'php.update' => 'PHP patch updates queued',
        'setup.request' => 'Component install queued',
        'setup.run' => 'Component install finished',
        'domain.deploy.request' => 'Deploy queued',
        'domain.deploy' => 'Deploy finished',
        'domain.deploy.rollback.request' => 'Rollback queued',
        'domain.deploy.rollback' => 'Rollback finished',
        'domain.sync' => 'Domains synced from PowerDNS',
        'task.request' => 'Scheduled task queued',
        'task.run' => 'Scheduled task ran',
        'task.create' => 'Scheduled task created',
        'task.update' => 'Scheduled task changed',
        'task.delete' => 'Scheduled task deleted',
        'site.create' => 'Site created',
        'site.update' => 'Site changed',
        'site.delete' => 'Site deleted',
        'incident.resolve' => 'Incident resolved',
        'settings.update' => 'Alert settings updated',
        'health.cleanup' => 'Maintenance cleanup',
        'security.update' => 'Security settings updated',
        'security.audit' => 'Security audit',
        'security.allowlist' => 'Access allowlist changed',
        'security.ip_blocked' => 'Blocked an IP address',
        'connect.invite' => 'Connection invite generated',
        'connect.invite_revoked' => 'Connection invite revoked',
        'connect.handshake' => 'Server paired',
        'connect.approve' => 'Data sharing approved',
        'connect.connected' => 'Servers connected',
        'connect.disconnected' => 'Server disconnected',
        'connect.sync_started' => 'Sync started',
        'connect.synced' => 'Servers synced',
        'connect.sync_failed' => 'Sync failed',
        'panel.update.request' => 'Panel update queued',
        'panel.update' => 'Panel updated',
        'panel.update.failed' => 'Panel update failed',
        'user.create' => 'User created',
        'user.update' => 'User changed',
        'user.delete' => 'User deleted',
    ];

    protected $fillable = [
        'user_id',
        'actor',
        'event',
        'subject_type',
        'subject_id',
        'description',
        'properties',
        'ip_address',
        'user_agent',
    ];

    protected function casts(): array
    {
        return [
            'properties' => 'array',
            'created_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function label(): string
    {
        return self::EVENTS[$this->event] ?? $this->event;
    }

    public function color(): string
    {
        return match (true) {
            str_starts_with($this->event, 'auth.login_throttled'),
            str_contains($this->event, 'failed'),
            $this->event === 'security.ip_blocked' => 'danger',
            str_starts_with($this->event, 'auth.login'),
            $this->event === 'security.update',
            $this->event === 'security.allowlist' => 'warning',
            str_starts_with($this->event, 'file.'),
            str_starts_with($this->event, 'terminal.'),
            str_starts_with($this->event, 'caddy.'),
            str_starts_with($this->event, 'firewall.'),
            str_starts_with($this->event, 'update.'),
            str_starts_with($this->event, 'php.'),
            str_starts_with($this->event, 'setup.'),
            str_starts_with($this->event, 'task.'),
            str_starts_with($this->event, 'backup.') => 'info',
            $this->event === 'connect.connected',
            $this->event === 'connect.synced' => 'success',
            $this->event === 'connect.sync_failed',
            $this->event === 'panel.update.failed' => 'danger',
            $this->event === 'panel.update' => 'success',
            $this->event === 'panel.update.request' => 'info',
            str_starts_with($this->event, 'connect.') => 'info',
            default => 'gray',
        };
    }

    /**
     * @return array<string, string>
     */
    public static function eventOptions(): array
    {
        return self::EVENTS;
    }
}
