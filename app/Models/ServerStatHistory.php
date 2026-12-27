<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ServerStatHistory extends Model
{
    protected $table = 'server_stats_history';

    public $timestamps = false;

    protected $fillable = [
        'load_1', 'load_5', 'load_15', 'memory_percent', 'disk_percent', 'captured_at',
    ];

    protected function casts(): array
    {
        return [
            'load_1' => 'float',
            'load_5' => 'float',
            'load_15' => 'float',
            'memory_percent' => 'float',
            'disk_percent' => 'float',
            'captured_at' => 'datetime',
        ];
    }
}
