<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class FirewallRuleChange extends Model
{
    protected $fillable = [
        'operation',
        'port',
        'protocol',
        'source',
        'rule_key',
        'requested_by',
        'status',
        'message',
        'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'port' => 'integer',
            'completed_at' => 'datetime',
        ];
    }
}
