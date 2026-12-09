<?php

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

    /*
    |--------------------------------------------------------------------------
    | File Manager Upload Limit
    |--------------------------------------------------------------------------
    |
    | Largest single file the File Manager accepts, in kilobytes. This value is
    | also used for Livewire's temporary upload rule (config/livewire.php) so
    | both stages agree; a mismatch makes the browser drop the file silently
    | and the page then reports "The uploads field is required".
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

];
