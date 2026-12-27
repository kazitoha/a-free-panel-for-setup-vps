<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ServiceAction extends Model
{
    public const STATUS_REQUESTED = 'requested';

    public const STATUS_RUNNING = 'running';

    public const STATUS_SUCCESS = 'success';

    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'service', 'action', 'status', 'requested_by', 'message', 'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'completed_at' => 'datetime',
        ];
    }

    public function label(): string
    {
        return ucfirst($this->action).' '.$this->service;
    }
}
