<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PanelUpdateRun extends Model
{
    public const STATUS_REQUESTED = 'requested';

    public const STATUS_RUNNING = 'running';

    public const STATUS_SUCCESS = 'success';

    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'requested_by',
        'status',
        'from_commit',
        'to_commit',
        'current_step',
        'message',
        'output',
        'started_at',
        'finished_at',
    ];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function isActive(): bool
    {
        return in_array($this->status, [self::STATUS_REQUESTED, self::STATUS_RUNNING], true);
    }

    public function shortFrom(): ?string
    {
        return $this->from_commit !== null ? substr($this->from_commit, 0, 12) : null;
    }

    public function shortTo(): ?string
    {
        return $this->to_commit !== null ? substr($this->to_commit, 0, 12) : null;
    }
}
