<?php

namespace App\Models;

use App\Enums\BillingCycle;
use App\Enums\PlanChangeStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SubscriptionPlanChange extends Model
{
    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $fillable = [
        'plan_name',
        'billing_cycle',
        'status',
        'requested_at',
        'effective_at',
        'resolved_at',
    ];

    protected $hidden = ['pending_subscription_id'];

    protected function casts(): array
    {
        return [
            'billing_cycle' => BillingCycle::class,
            'status' => PlanChangeStatus::class,
            'requested_at' => 'immutable_datetime',
            'effective_at' => 'immutable_datetime',
            'resolved_at' => 'immutable_datetime',
        ];
    }

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }
}
