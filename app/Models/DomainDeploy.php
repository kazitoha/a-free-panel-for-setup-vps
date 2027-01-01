<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DomainDeploy extends Model
{
    protected $fillable = [
        'domain_id', 'requested_by', 'command', 'previous_ref', 'release_ref',
        'rollback_of_id', 'is_rollback', 'release_path', 'health_status',
        'health_message', 'rolled_back_at', 'status', 'exit_code', 'output',
        'duration_ms', 'started_at', 'finished_at',
    ];

    protected function casts(): array
    {
        return [
            'exit_code' => 'integer',
            'is_rollback' => 'boolean',
            'rollback_of_id' => 'integer',
            'rolled_back_at' => 'datetime',
            'duration_ms' => 'integer',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function domain(): BelongsTo
    {
        return $this->belongsTo(Domain::class);
    }
}
