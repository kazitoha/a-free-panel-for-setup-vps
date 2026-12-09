<?php

/*
|--------------------------------------------------------------------------
| Livewire overrides
|--------------------------------------------------------------------------
|
| Only the keys that differ from the package defaults are listed here; the
| rest are merged in from vendor/livewire/livewire/config/livewire.php.
|
*/

return [

    /*
    |--------------------------------------------------------------------------
    | Temporary File Uploads
    |--------------------------------------------------------------------------
    |
    | Livewire validates the file in the browser upload request before the
    | component ever sees it. Its default (max:12288, i.e. 12 MB) is smaller
    | than the File Manager limit, which silently drops bigger files and then
    | makes the page complain that the upload is required. Both now read the
    | same limit.
    |
    */

    'temporary_file_upload' => [
        'disk' => env('LIVEWIRE_TEMPORARY_FILE_UPLOAD_DISK'),
        'rules' => ['required', 'file', 'max:'.(int) env('FILE_MANAGER_MAX_UPLOAD_KB', 51200)],
        'directory' => null,
        'middleware' => null,
        'preview_mimes' => [
            'png', 'gif', 'bmp', 'svg', 'wav', 'mp4',
            'mov', 'avi', 'wmv', 'mp3', 'm4a',
            'jpg', 'jpeg', 'mpga', 'webp', 'wma',
        ],
        'max_upload_time' => 30,
        'cleanup' => true,
    ],

];
