<?php

use App\Services\Dns\PowerDnsRuntimeConfig;

$pdnsRuntime = PowerDnsRuntimeConfig::load();
$pdnsApiUrl = trim((string) env('PDNS_API_URL', '')) ?: $pdnsRuntime['api_url'] ?: 'http://127.0.0.1:8081';
$pdnsApiKey = trim((string) env('PDNS_API_KEY', '')) ?: $pdnsRuntime['api_key'];
$pdnsServerId = trim((string) env('PDNS_SERVER_ID', '')) ?: $pdnsRuntime['server_id'] ?: 'localhost';
$pdnsDefaultNameservers = trim((string) env('PDNS_DEFAULT_NAMESERVERS', ''));
if ($pdnsDefaultNameservers === '') {
    $pdnsDefaultNameservers = implode(',', $pdnsRuntime['default_nameservers']);
}

return [

    /*
    |--------------------------------------------------------------------------
    | File Manager Roots
    |--------------------------------------------------------------------------
    |
    | Absolute directories that are selectable in the File Manager page. Every
    | operation is confined to these directories (symlinks pointing outside are
    | rejected). Leave empty to expose /var/www and the panel application path.
    |
    */

    'file_manager_roots' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('FILE_MANAGER_ROOTS', '')),
    ))),

    /*
    |--------------------------------------------------------------------------
    | Domain Document Roots
    |--------------------------------------------------------------------------
    |
    | Absolute directories a domain's document root may live under. The
    | Domains page refuses document roots outside these paths so a generated
    | Caddy site block can only point at web directories.
    |
    */

    'domain_roots' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('DOMAIN_ROOTS', '/var/www')),
    ))),

    /*
    |--------------------------------------------------------------------------
    | File Manager Protected Paths
    |--------------------------------------------------------------------------
    |
    | Relative paths or file names that cannot be edited, renamed, moved to the
    | trash, zipped or extracted over. A pattern without a slash matches any
    | path segment (so ".env" protects every .env below a root); a pattern with
    | a slash is matched against the path and its tail.
    |
    */

    'file_manager_protected' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('FILE_MANAGER_PROTECTED', implode(',', [
            '.env',
            '.env.*',
            '.user.ini',
            '.git',
            '.git/*',
            'vendor',
            'vendor/*',
            'node_modules',
            'node_modules/*',
            'bootstrap/cache',
            'bootstrap/cache/*',
            'database/*.sqlite',
            'database/*.sqlite-*',
        ]))),
    ))),

    /*
    |--------------------------------------------------------------------------
    | Log Viewer Directories
    |--------------------------------------------------------------------------
    |
    | Directories whose *.log files are listed in the Log viewer page. Every
    | file is served only when it resolves inside one of these directories.
    |
    */

    'log_viewer_paths' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('LOG_VIEWER_PATHS', '')),
    ))),

    /*
    |--------------------------------------------------------------------------
    | Caddy Configuration Editor
    |--------------------------------------------------------------------------
    |
    | The directory browsed by the Caddy config page and where drafts wait for
    | the root-owned panel-caddy helper. The panel never writes /etc directly;
    | it queues changes and the caddy:apply scheduler command installs them.
    |
    */

    'caddy_config_path' => (string) env('CADDY_CONFIG_PATH', '/etc/caddy'),

    'caddy_drafts_path' => (string) env('CADDY_DRAFTS_PATH', storage_path('app/caddy-drafts')),

    'caddy_agent' => (string) env('PANEL_CADDY_AGENT', '/usr/local/bin/panel-caddy'),

    /*
    |--------------------------------------------------------------------------
    | Package Upgrades
    |--------------------------------------------------------------------------
    |
    | The panel never runs apt itself: the CLI scheduler calls a root-owned
    | agent through sudo. These paths are configurable so tests can point them
    | at fixtures.
    |
    */

    'upgrade_agent' => (string) env('PANEL_UPGRADE_AGENT', '/usr/local/bin/panel-upgrade'),

    'upgrade_allowlist' => (string) env('PANEL_UPGRADE_ALLOWLIST', '/etc/panel-upgrade.allowlist'),

    'phpmyadmin_path' => (string) env('PHPMYADMIN_PATH', '/var/www/phpmyadmin'),

    'phpmyadmin_url' => (string) env('PHPMYADMIN_URL', '/phpmyadmin/'),

    'phpmyadmin_signon_url' => (string) env('PHPMYADMIN_SIGNON_URL', ''),

    'phpmyadmin_logout_url' => (string) env('PHPMYADMIN_LOGOUT_URL', ''),

    'phpmyadmin_session_save_path' => (string) env('PHPMYADMIN_SESSION_SAVE_PATH', ''),

    'phpmyadmin_auth_path' => '/var/lib/phpmyadmin/panel-auth.inc.php',

    /*
    |--------------------------------------------------------------------------
    | Restricted Service Helper
    |--------------------------------------------------------------------------
    |
    | Root-owned helper used by the CLI scheduler to reload/restart allowlisted
    | services, read root's crontab and inspect the Mailu postfix queue.
    |
    */

    'service_agent' => (string) env('PANEL_SERVICE_AGENT', '/usr/local/bin/panel-service'),

    /*
    |--------------------------------------------------------------------------
    | Mailu API (mail management)
    |--------------------------------------------------------------------------
    |
    | Mailu exposes its REST API under /api/v1 and authenticates with the
    | Bearer API_TOKEN from mailu.env. Enable the API in mailu.env first.
    |
    */

    'mailu_api_url' => (string) env('MAILU_API_URL', ''),

    'mailu_api_token' => (string) env('MAILU_API_TOKEN', ''),

    'mailu_web_url' => (string) env('MAILU_WEB_URL', ''),

    'mailu_env_path' => (string) env('MAILU_ENV_PATH', ''),

    /*
    |--------------------------------------------------------------------------
    | PowerDNS (DNS management)
    |--------------------------------------------------------------------------
    |
    | The panel talks to PowerDNS through its HTTP API on the loopback
    | interface. The API key lives only in the server .env (never in Git).
    |
    */

    'pdns_api_url' => $pdnsApiUrl,

    'pdns_api_key' => $pdnsApiKey,

    'pdns_server_id' => $pdnsServerId,

    'pdns_default_nameservers' => array_values(array_filter(array_map(
        'trim',
        explode(',', $pdnsDefaultNameservers),
    ))),

    /*
    |--------------------------------------------------------------------------
    | Cloudflare DNS (optional)
    |--------------------------------------------------------------------------
    |
    | Fallback API token for domains whose DNS is managed by Cloudflare. A
    | domain can also store its own encrypted token from the Domains form.
    |
    */

    'cloudflare_api_url' => (string) env('CLOUDFLARE_API_URL', 'https://api.cloudflare.com/client/v4'),

    'cloudflare_api_token' => (string) env('CLOUDFLARE_API_TOKEN', ''),

    /*
    |--------------------------------------------------------------------------
    | Server IP & provisioning defaults
    |--------------------------------------------------------------------------
    |
    | Used when creating DNS records and starter sites from the panel.
    |
    */

    'server_ip' => (string) env('PANEL_SERVER_IP', ''),

    /*
    |--------------------------------------------------------------------------
    | Local backups
    |--------------------------------------------------------------------------
    |
    | Database and file backups are stored on the server and can be downloaded
    | or deleted from the Backups page.
    |
    */

    'backup_path' => (string) env('PANEL_BACKUP_PATH', storage_path('app/backups')),

    'backup_retention_days' => (int) env('PANEL_BACKUP_RETENTION_DAYS', 14),

    /*
    |--------------------------------------------------------------------------
    | File Manager Upload Limit
    |--------------------------------------------------------------------------
    |
    | Largest single file the File Manager accepts, in kilobytes. This is only
    | the default: the Settings > File uploads page stores an override in the
    | settings table and applies it to the Livewire temporary upload rule at
    | boot, so both stages agree; a mismatch makes the browser drop the file
    | silently and the page then reports "The uploads field is required".
    |
    | PHP's upload_max_filesize and post_max_size must be at least this large.
    |
    */

    'file_manager_upload_max_kb' => (int) env('FILE_MANAGER_MAX_UPLOAD_KB', 51200),

    /*
    |--------------------------------------------------------------------------
    | File Manager Trash
    |--------------------------------------------------------------------------
    |
    | Deleted files are moved here instead of being removed, so they can be
    | restored from the File Manager page.
    |
    */

    'file_manager_trash_path' => (string) env(
        'FILE_MANAGER_TRASH_PATH',
        storage_path('app/file-trash'),
    ),

    /*
    |--------------------------------------------------------------------------
    | Sign-in Throttling
    |--------------------------------------------------------------------------
    |
    | Defaults for the panel login limiter. The Security page stores overrides
    | in the settings table; these values are used until an admin saves it.
    | The short window slows normal guessing, the longer lockout keeps a
    | persistent attacker blocked after the window resets.
    |
    */

    'login_max_attempts' => (int) env('PANEL_LOGIN_MAX_ATTEMPTS', 5),

    'login_decay_seconds' => (int) env('PANEL_LOGIN_DECAY_SECONDS', 60),

    'login_lockout_attempts' => (int) env('PANEL_LOGIN_LOCKOUT_ATTEMPTS', 10),

    'login_lockout_minutes' => (int) env('PANEL_LOGIN_LOCKOUT_MINUTES', 15),

    /*
    |--------------------------------------------------------------------------
    | Activity Log Retention
    |--------------------------------------------------------------------------
    |
    | Activity log entries older than this many days are removed by the daily
    | activity:prune scheduler command.
    |
    */

    'activity_retention_days' => (int) env('PANEL_ACTIVITY_RETENTION_DAYS', 90),

    /*
    |--------------------------------------------------------------------------
    | Uptime History Retention
    |--------------------------------------------------------------------------
    |
    | Every site check stores one row in site_checks. The daily checks:prune
    | command removes samples older than this window, which keeps the table
    | bounded while still covering the dashboard 24h/7d views.
    |
    */

    'check_retention_days' => (int) env('PANEL_CHECK_RETENTION_DAYS', 30),

    'stats_retention_days' => (int) env('PANEL_STATS_RETENTION_DAYS', 7),

    /*
    |--------------------------------------------------------------------------
    | Scheduler Heartbeat
    |--------------------------------------------------------------------------
    |
    | The scheduler writes a heartbeat every five minutes. A gap longer than
    | stale_after_minutes means the scheduler (and therefore monitoring) was
    | not running, and the panel reports it as soon as it resumes.
    |
    */

    'heartbeat_stale_after_minutes' => (int) env('PANEL_HEARTBEAT_STALE_AFTER', 15),

    /*
    |--------------------------------------------------------------------------
    | Backup Verification Limit
    |--------------------------------------------------------------------------
    |
    | backups:verify downloads a stored dump to prove it restores. Large dumps
    | are skipped instead of filling the disk; raise this limit (in megabytes)
    | when the server has room for bigger databases.
    |
    */

    'backup_verify_max_mb' => (int) env('PANEL_BACKUP_VERIFY_MAX_MB', 2048),

    /*
    |--------------------------------------------------------------------------
    | Server Connect (pairing wizard)
    |--------------------------------------------------------------------------
    |
    | How long a one-time invite key generated on Server 1 stays valid before
    | the second server has to join.
    |
    */

    'connect_invite_ttl_minutes' => (int) env('PANEL_CONNECT_INVITE_TTL_MINUTES', 15),

    'connect_agent' => (string) env('PANEL_CONNECT_AGENT', '/usr/local/bin/panel-connect'),

    /*
    |--------------------------------------------------------------------------
    | First-run Component Installer
    |--------------------------------------------------------------------------
    |
    | Root-owned helper that installs optional components (MySQL, phpMyAdmin,
    | PowerDNS, fail2ban, Mailu) from the Setup page through the CLI scheduler.
    |
    */

    'setup_agent' => (string) env('PANEL_SETUP_AGENT', '/usr/local/bin/panel-setup'),

    'setup_installer' => (string) env('PANEL_SETUP_INSTALLER', '/usr/local/lib/panel/panel-install.sh'),

    /*
    |--------------------------------------------------------------------------
    | Panel self-update from GitHub
    |--------------------------------------------------------------------------
    |
    | The Upcoming Updates page pulls the configured branch through the
    | restricted panel-update helper, then runs composer, npm, migrate and
    | cache rebuilds from the CLI scheduler.
    |
    */

    'update_agent' => (string) env('PANEL_UPDATE_AGENT', '/usr/local/bin/panel-update'),

    'update_repo' => (string) env('PANEL_UPDATE_REPO', 'kazitoha/a-free-panel-for-setup-vps'),

    'update_branch' => (string) env('PANEL_UPDATE_BRANCH', 'main'),

    'update_composer_binary' => (string) env('PANEL_UPDATE_COMPOSER_BINARY', ''),

    'update_npm_binary' => (string) env('PANEL_UPDATE_NPM_BINARY', ''),

    /*
    |--------------------------------------------------------------------------
    | File Manager Terminal Guardrails
    |--------------------------------------------------------------------------
    |
    | Defaults for the terminal worker. The Security > Access & throttling page
    | stores overrides in the settings table (timeout per command and maximum
    | commands running at the same time).
    |
    */

    'terminal_timeout_seconds' => (int) env('PANEL_TERMINAL_TIMEOUT_SECONDS', 120),

    'terminal_max_concurrency' => (int) env('PANEL_TERMINAL_MAX_CONCURRENCY', 2),

    /*
    |--------------------------------------------------------------------------
    | Deploy health checks
    |--------------------------------------------------------------------------
    */

    'deploy_health_attempts' => (int) env('PANEL_DEPLOY_HEALTH_ATTEMPTS', 3),

    'deploy_health_delay_seconds' => (int) env('PANEL_DEPLOY_HEALTH_DELAY_SECONDS', 2),

    'files_agent' => (string) env('PANEL_FILES_AGENT', '/usr/local/bin/panel-files'),

    'sftp_agent' => (string) env('PANEL_SFTP_AGENT', '/usr/local/bin/panel-sftp'),

    'sftp_use_sudo' => filter_var(env('PANEL_SFTP_USE_SUDO', true), FILTER_VALIDATE_BOOL),

    'node_agent' => (string) env('PANEL_NODE_AGENT', '/usr/local/bin/panel-node'),

    'domain_backup_path' => (string) env('PANEL_DOMAIN_BACKUP_PATH', storage_path('app/site-backups')),

    'caddy_access_logs' => filter_var(env('PANEL_CADDY_ACCESS_LOGS', true), FILTER_VALIDATE_BOOL),

    'caddy_log_dir' => (string) env('PANEL_CADDY_LOG_DIR', '/var/log/caddy'),

    /*
    |--------------------------------------------------------------------------
    | Offsite encrypted backups (S3 / R2 / B2 compatible)
    |--------------------------------------------------------------------------
    |
    | When an endpoint, bucket and credentials are configured, finished local
    | backups are encrypted with libsodium (XChaCha20-Poly1305 secretstream)
    | before upload. Use PANEL_BACKUP_ENCRYPTION_KEY (base64, 32 bytes) to pin
    | the encryption key; otherwise one is derived from APP_KEY.
    |
    | Works with Amazon S3, Cloudflare R2, Backblaze B2 and MinIO.
    |
    */

    'backup_encryption_key' => (string) env('PANEL_BACKUP_ENCRYPTION_KEY', ''),

    'offsite_backup' => [
        'enabled' => filter_var(env('PANEL_OFFSITE_BACKUP_ENABLED', false), FILTER_VALIDATE_BOOL) || (
            env('PANEL_OFFSITE_S3_ENDPOINT', '') !== ''
            && env('PANEL_OFFSITE_S3_BUCKET', '') !== ''
            && env('PANEL_OFFSITE_S3_ACCESS_KEY', '') !== ''
            && env('PANEL_OFFSITE_S3_SECRET_KEY', '') !== ''
        ),
        'endpoint' => (string) env('PANEL_OFFSITE_S3_ENDPOINT', ''),
        'region' => (string) env('PANEL_OFFSITE_S3_REGION', 'us-east-1'),
        'bucket' => (string) env('PANEL_OFFSITE_S3_BUCKET', ''),
        'access_key' => (string) env('PANEL_OFFSITE_S3_ACCESS_KEY', ''),
        'secret_key' => (string) env('PANEL_OFFSITE_S3_SECRET_KEY', ''),
        'prefix' => trim((string) env('PANEL_OFFSITE_S3_PREFIX', 'vps-panel-backups'), '/'),
        'path_style' => filter_var(env('PANEL_OFFSITE_S3_PATH_STYLE', true), FILTER_VALIDATE_BOOL),
    ],

    'backup_watchdog_hours' => (int) env('PANEL_BACKUP_WATCHDOG_HOURS', 48),

    'backup_drill_schedule' => (string) env('PANEL_BACKUP_DRILL_SCHEDULE', 'weekly'),

];
