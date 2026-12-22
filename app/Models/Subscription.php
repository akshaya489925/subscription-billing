<?php

namespace App\Models;

use App\Enums\PlanChangeStatus;
use App\Enums\SubscriptionStatus;
use App\Models\Concerns\BelongsToMerchant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Subscription extends Model
{
    use BelongsToMerchant;

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $fillable = [
        'started_at',
        'cycle_start_at',
        'cycle_end_at',
        'cancelled_at',
        'status',
    ];

    protected $hidden = ['active_customer_id'];

    protected function casts(): array
    {
        return [
            'started_at' => 'immutable_datetime',
            'cycle_start_at' => 'immutable_datetime',
            'cycle_end_at' => 'immutable_datetime',
            'cancelled_at' => 'immutable_datetime',
            'status' => SubscriptionStatus::class,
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

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    public function periods(): HasMany
    {
        return $this->hasMany(SubscriptionPeriod::class);
    }

    public function latestPeriod(): HasOne
    {
        return $this->hasOne(SubscriptionPeriod::class)->latestOfMany('effective_from');
    }

    public function scheduledPlanChanges(): HasMany
    {
        return $this->hasMany(SubscriptionPlanChange::class);
    }

    public function pendingPlanChange(): HasOne
    {
        return $this->hasOne(SubscriptionPlanChange::class)->where('status', PlanChangeStatus::Scheduled->value);
    }

    public function usageEvents(): HasMany
    {
        return $this->hasMany(UsageEvent::class);
    }

    public function dailyUsageSummaries(): HasMany
    {
        return $this->hasMany(DailyUsageSummary::class);
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }
}
