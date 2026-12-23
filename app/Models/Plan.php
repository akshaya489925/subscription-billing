<?php

namespace App\Models;

use App\Enums\BillingCycle;
use App\Models\Concerns\BelongsToMerchant;
use App\Services\PlanCatalog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Plan extends Model
{
    use BelongsToMerchant;

    protected $fillable = [
        'name',
        'base_price',
        'billing_cycle',
        'included_units',
        'overage_rate',
        'is_active',
    ];

    protected static function booted(): void
    {
        static::saved(function (Plan $plan): void {
            $merchantId = (int) $plan->merchant_id;
            $plan->getConnection()->afterCommit(fn () => app(PlanCatalog::class)->invalidate($merchantId));
        });
    }

    protected function casts(): array
    {
        return [
            'base_price' => 'decimal:2',
            'billing_cycle' => BillingCycle::class,
            'included_units' => 'integer',
            'overage_rate' => 'decimal:6',
            'is_active' => 'boolean',
        ];
    }

    public function merchant(): BelongsTo
    {
        return $this->belongsTo(Merchant::class);
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }

    public function subscriptionPeriods(): HasMany
    {
        return $this->hasMany(SubscriptionPeriod::class);
    }
}
