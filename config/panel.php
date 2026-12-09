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
