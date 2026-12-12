<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AlertDelivery extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_SENT = 'sent';

    public const STATUS_FAILED = 'failed';

    public const STATUS_SUPPRESSED = 'suppressed';

    public const MAX_ATTEMPTS = 3;

    protected $fillable = [
        'alert_channel_id',
        'incident_id',
        'channel_type',
        'severity',
        'title',
        'body',
        'status',
        'attempts',
        'error',
        'sent_at',
        'next_attempt_at',
    ];

    protected function casts(): array
    {
        return [
            'attempts' => 'integer',
            'sent_at' => 'datetime',
            'next_attempt_at' => 'datetime',
        ];
    }

    public function channel(): BelongsTo
    {
        return $this->belongsTo(AlertChannel::class, 'alert_channel_id');
    }

    public function incident(): BelongsTo
    {
        return $this->belongsTo(Incident::class);
    }

    public function scopeDueForRetry(Builder $query): Builder
    {
        return $query
            ->where('status', self::STATUS_FAILED)
            ->where('attempts', '<', self::MAX_ATTEMPTS)
            ->where(fn (Builder $query): Builder => $query
                ->whereNull('next_attempt_at')
                ->orWhere('next_attempt_at', '<=', now()));
    }

    /**
     * Seconds to wait before the next attempt: 1, 5 then 15 minutes.
     */
    public static function backoffSeconds(int $attempts): int
    {
        return match (true) {
            $attempts <= 1 => 60,
            $attempts === 2 => 300,
            default => 900,
        };
    }

    public function label(): string
    {
        return match ($this->status) {
            self::STATUS_SENT => 'Sent',
            self::STATUS_FAILED => $this->attempts >= self::MAX_ATTEMPTS ? 'Gave up' : 'Retrying',
            self::STATUS_SUPPRESSED => 'Muted',
            default => 'Queued',
        };
    }

    public function color(): string
    {
        return match ($this->status) {
            self::STATUS_SENT => 'success',
            self::STATUS_FAILED => 'danger',
            self::STATUS_SUPPRESSED => 'gray',
            default => 'warning',
        };
    }
}
