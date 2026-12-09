<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CaddyConfigChange extends Model
{
    protected $fillable = [
        'target_path',
        'draft_path',
        'requested_by',
        'status',
        'message',
        'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'completed_at' => 'datetime',
        ];
    }
}
