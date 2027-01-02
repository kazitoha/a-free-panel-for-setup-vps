<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SftpUser extends Model
{
    protected $fillable = [
        'domain_id',
        'username',
        'home_path',
        'status',
        'is_enabled',
        'message',
        'password_changed_at',
        'provisioned_at',
    ];

    protected function casts(): array
    {
        return [
            'is_enabled' => 'boolean',
            'password_changed_at' => 'datetime',
            'provisioned_at' => 'datetime',
        ];
    }

    public function domain(): BelongsTo
    {
        return $this->belongsTo(Domain::class);
    }
}
