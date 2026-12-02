<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ScheduledTask extends Model
{
    protected $fillable = [
        'name', 'command', 'cron_expression', 'timezone', 'is_active',
        'requested_at', 'requested_by', 'last_run_at', 'last_finished_at',
        'last_status', 'last_exit_code', 'last_output', 'last_duration_ms', 'run_count',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'requested_at' => 'datetime',
        'last_run_at' => 'datetime',
        'last_finished_at' => 'datetime',
        'last_exit_code' => 'integer',
        'last_duration_ms' => 'integer',
        'run_count' => 'integer',
    ];
}
