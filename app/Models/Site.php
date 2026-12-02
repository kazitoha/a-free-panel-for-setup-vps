<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Site extends Model
{
    protected $fillable = [
        'name', 'url', 'type', 'document_root', 'php_version', 'server',
        'is_active', 'sort_order', 'last_status_code', 'last_response_ms',
        'last_checked_at', 'ssl_expires_at', 'last_error', 'notes',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'last_checked_at' => 'datetime',
        'ssl_expires_at' => 'datetime',
    ];

    public function isUp(): bool
    {
        return $this->last_status_code !== null
            && $this->last_status_code >= 200
            && $this->last_status_code < 400;
    }

    public function sslDaysLeft(): ?int
    {
        return $this->ssl_expires_at
            ? (int) now()->diffInDays($this->ssl_expires_at, false)
            : null;
    }
}
