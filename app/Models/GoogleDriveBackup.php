<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class GoogleDriveBackup extends Model
{
    protected $fillable = [
        'requested_by',
        'database_name',
        'status',
        'file_name',
        'drive_file_id',
        'size_bytes',
        'message',
        'verify_status',
        'verify_message',
        'verify_tables',
        'verified_at',
        'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'size_bytes' => 'integer',
            'verify_tables' => 'integer',
            'verified_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }
}
