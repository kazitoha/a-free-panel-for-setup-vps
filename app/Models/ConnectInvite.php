<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ConnectInvite extends Model
{
    protected $fillable = [
        'token_hash',
        'created_by',
        'expires_at',
        'used_at',
        'used_by_node_id',
    ];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'used_at' => 'datetime',
        ];
    }

    public function isUsable(): bool
    {
        return $this->used_at === null && $this->expires_at !== null && $this->expires_at->isFuture();
    }
}
