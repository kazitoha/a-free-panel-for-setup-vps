<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'google_drive' => [
        'client_id' => env('GOOGLE_DRIVE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_DRIVE_CLIENT_SECRET'),
        'service_account_json' => env('GOOGLE_DRIVE_SERVICE_ACCOUNT_JSON'),
        'folder_id' => env('GOOGLE_DRIVE_FOLDER_ID'),
        'retention_days' => (int) env('GOOGLE_DRIVE_BACKUP_RETENTION_DAYS', 30),
    ],

    /*
    | Credentials used by mysqldump when backing up databases other than the
    | panel database. Falls back to the read-only and default connections.
    */
    'mysql_backup' => [
        'username' => env('DB_BACKUP_USERNAME', env('DB_ADMIN_USERNAME', env('DB_READONLY_USERNAME', env('DB_USERNAME')))),
        'password' => env('DB_BACKUP_PASSWORD', env('DB_ADMIN_PASSWORD', env('DB_READONLY_PASSWORD', env('DB_PASSWORD')))),
    ],

];
