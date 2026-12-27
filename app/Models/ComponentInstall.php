<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ComponentInstall extends Model
{
    public const STATUS_REQUESTED = 'requested';

    public const STATUS_RUNNING = 'running';

    public const STATUS_SUCCESS = 'success';

    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'component',
        'options',
        'status',
        'requested_by',
        'exit_code',
        'output',
        'started_at',
        'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'options' => 'array',
            'exit_code' => 'integer',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    public function label(): string
    {
        return 'Install '.match ($this->component) {
            'mysql' => 'MySQL',
            'phpmyadmin' => 'phpMyAdmin',
            'powerdns' => 'PowerDNS',
            'fail2ban' => 'fail2ban',
            'mailu' => 'Mailu',
            default => ucfirst((string) $this->component),
        };
    }
}
