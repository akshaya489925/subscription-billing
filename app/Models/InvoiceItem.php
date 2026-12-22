<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InvoiceItem extends Model
{
    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $fillable = [
        'description',
        'period_start_at',
        'period_end_at',
        'base_amount',
        'included_units',
        'used_units',
        'overage_units',
        'overage_rate',
        'overage_amount',
        'total_amount',
    ];

    protected function casts(): array
    {
        return [
            'period_start_at' => 'immutable_datetime',
            'period_end_at' => 'immutable_datetime',
            'base_amount' => 'decimal:2',
            'included_units' => 'decimal:6',
            'used_units' => 'integer',
            'overage_units' => 'decimal:6',
            'overage_rate' => 'decimal:6',
            'overage_amount' => 'decimal:2',
            'total_amount' => 'decimal:2',
        ];
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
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
