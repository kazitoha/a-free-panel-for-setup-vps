<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AppInstall extends Model
{
    public const TEMPLATES = [
        'laravel' => 'Laravel',
        'wordpress' => 'WordPress',
        'static' => 'Static HTML',
        'ghost' => 'Ghost (reverse proxy)',
        'node' => 'Node.js (reverse proxy)',
    ];

    protected $fillable = [
        'template',
        'domain',
        'document_root',
        'app_root',
        'php_version',
        'database_name',
        'node_port',
        'create_dns',
        'status',
        'message',
        'requested_by',
        'domain_id',
    ];

    protected function casts(): array
    {
        return [
            'node_port' => 'integer',
            'create_dns' => 'boolean',
        ];
    }

    public function domainRecord(): BelongsTo
    {
        return $this->belongsTo(Domain::class, 'domain_id');
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }
}
