<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class FilePermissionChange extends Model
{
    public const STATUS_REQUESTED = 'requested';

    public const STATUS_RUNNING = 'running';

    public const STATUS_SUCCESS = 'success';

    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'root',
        'path',
        'mode',
        'owner',
        'group',
        'recursive',
        'requested_by',
        'status',
        'message',
        'output',
        'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'recursive' => 'boolean',
            'completed_at' => 'datetime',
        ];
    }
}
