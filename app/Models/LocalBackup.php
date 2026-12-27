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
