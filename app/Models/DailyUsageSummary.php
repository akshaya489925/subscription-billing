<?php

namespace App\Models;

use App\Casts\UtcDate;
use App\Models\Concerns\BelongsToMerchant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DailyUsageSummary extends Model
{
    use BelongsToMerchant;

    protected $fillable = [
        'usage_date',
        'total_units',
        'event_count',
    ];

    protected function casts(): array
    {
        return [
            'usage_date' => UtcDate::class,
            'total_units' => 'integer',
            'event_count' => 'integer',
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
