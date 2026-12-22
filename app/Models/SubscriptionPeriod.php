<?php

namespace App\Models;

use App\Enums\BillingCycle;
use App\Models\Concerns\BelongsToMerchant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class SubscriptionPeriod extends Model
{
    use BelongsToMerchant;

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $fillable = [
        'plan_name',
        'base_price',
        'included_units',
        'overage_rate',
        'billing_cycle',
        'cycle_start_at',
        'cycle_end_at',
        'effective_from',
        'effective_to',
    ];

    protected $hidden = ['open_subscription_id'];

    protected static function booted(): void
    {
        static::updating(function (self $period): void {
            $changed = array_diff(array_keys($period->getDirty()), ['effective_to', 'updated_at']);
            $reopening = $period->isDirty('effective_to') && $period->getRawOriginal('effective_to') !== null;

            if ($changed !== [] || $reopening) {
                throw new LogicException('A subscription period can only be updated to close it.');
            }
        });

        static::deleting(function (): never {
            throw new LogicException('Subscription periods are retained for billing history.');
        });
    }

    protected function casts(): array
    {
        return [
            'base_price' => 'decimal:2',
            'included_units' => 'integer',
            'overage_rate' => 'decimal:6',
            'billing_cycle' => BillingCycle::class,
            'cycle_start_at' => 'immutable_datetime',
            'cycle_end_at' => 'immutable_datetime',
            'effective_from' => 'immutable_datetime',
            'effective_to' => 'immutable_datetime',
        ];
    }

    public function merchant(): BelongsTo
    {
        return $this->belongsTo(Merchant::class);
    }

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    public function usageEvents(): HasMany
    {
        return $this->hasMany(UsageEvent::class);
    }

    public function dailyUsageSummaries(): HasMany
    {
        return $this->hasMany(DailyUsageSummary::class);
    }

    public function invoiceItems(): HasMany
    {
        return $this->hasMany(InvoiceItem::class);
    }
}
