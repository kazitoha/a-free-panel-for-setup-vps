<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PanelMeta extends Model
{
    protected $table = 'panel_meta';

    protected $fillable = ['key', 'value'];

    public static function get(string $key, ?string $default = null): ?string
    {
        $record = self::query()->where('key', $key)->first();

        return $record === null ? $default : $record->value;
    }

    public static function put(string $key, ?string $value): void
    {
        self::query()->updateOrCreate(['key' => $key], ['value' => $value]);
    }
}
