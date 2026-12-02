<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class PackageUpdate extends Model
{
    protected $fillable = [
        'package', 'requested_by', 'status', 'exit_code', 'output',
    ];

    protected $casts = [
        'exit_code' => 'integer',
    ];

    public function scopeSuccessful(Builder $query): Builder
    {
        return $query->where('status', 'success');
    }
}
