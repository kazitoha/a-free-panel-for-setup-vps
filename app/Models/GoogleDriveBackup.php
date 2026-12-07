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
        'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'size_bytes' => 'integer',
            'completed_at' => 'datetime',
        ];
    }
}
