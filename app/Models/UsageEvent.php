<?php

namespace App\Models;

use App\Casts\UtcDate;
use App\Models\Concerns\BelongsToMerchant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class UsageEvent extends Model
{
    use BelongsToMerchant;

    public const UPDATED_AT = null;

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $fillable = [
        'event_id',
        'units',
        'occurred_at',
        'usage_date',
    ];

    protected static function booted(): void
    {
        static::updating(function (): never {
            throw new LogicException('Usage events are append-only.');
        });

        static::deleting(function (): never {
            throw new LogicException('Usage events are append-only.');
        });
    }

    protected function casts(): array
    {
        return [
            'units' => 'integer',
            'occurred_at' => 'immutable_datetime',
            'usage_date' => UtcDate::class,
            'created_at' => 'immutable_datetime',
        ];
    }

    public function merchant(): BelongsTo
    {
        return $this->belongsTo(Merchant::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class);
    }

    public function subscriptionPeriod(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPeriod::class);
    }
}
