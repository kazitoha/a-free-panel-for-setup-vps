<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $session_id
 * @property string|null $requested_by
 * @property string $root
 * @property string $cwd
 * @property string $command
 * @property int|null $timeout_seconds
 * @property string|null $output
 * @property int|null $exit_code
 * @property string $status
 * @property Carbon|null $started_at
 * @property Carbon|null $finished_at
 */
class TerminalCommand extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_RUNNING = 'running';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'session_id', 'requested_by', 'root', 'cwd', 'command', 'timeout_seconds',
        'output', 'exit_code', 'status', 'started_at', 'finished_at',
    ];

    protected $casts = [
        'timeout_seconds' => 'integer',
        'exit_code' => 'integer',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];
}
