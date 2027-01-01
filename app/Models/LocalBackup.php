<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LocalBackup extends Model
{
    protected $fillable = [
        'requested_by',
        'type',
        'target',
        'status',
        'file_name',
        'file_path',
        'size_bytes',
        'message',
        'offsite_status',
        'offsite_key',
        'offsite_uploaded_at',
        'offsite_error',
        'encrypted',
        'verify_status',
        'verify_message',
        'verified_at',
        'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'size_bytes' => 'integer',
            'encrypted' => 'boolean',
            'offsite_uploaded_at' => 'datetime',
            'verified_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }
}
