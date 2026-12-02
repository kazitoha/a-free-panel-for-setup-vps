<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AlertChannel extends Model
{
    protected $fillable = [
        'name', 'type', 'config', 'is_active', 'last_sent_at',
    ];

    protected $casts = [
        'config' => 'encrypted:array',
        'is_active' => 'boolean',
        'last_sent_at' => 'datetime',
    ];
}
