<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DomainBackup extends Model
{
    protected $fillable = [
        'domain_id',
        'requested_by',
        'status',
        'file_name',
        'file_path',
        'size_bytes',
        'includes_files',
        'includes_database',
        'message',
        'completed_at',
        'restore_requested_at',
        'restore_requested_by',
        'restore_status',
        'restore_message',
        'restore_completed_at',
    ];

    protected function casts(): array
    {
        return [
            'size_bytes' => 'integer',
            'includes_files' => 'boolean',
            'includes_database' => 'boolean',
            'completed_at' => 'datetime',
            'restore_requested_at' => 'datetime',
            'restore_completed_at' => 'datetime',
        ];
    }

    public function domain(): BelongsTo
    {
        return $this->belongsTo(Domain::class);
    }
}
