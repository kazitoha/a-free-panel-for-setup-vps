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

];
