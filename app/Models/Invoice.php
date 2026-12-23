<?php

namespace App\Models;

use App\Enums\InvoiceStatus;
use App\Models\Concerns\BelongsToMerchant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class Invoice extends Model
{
    use BelongsToMerchant;

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $fillable = [
        'invoice_number',
        'cycle_start_at',
        'cycle_end_at',
        'base_amount',
        'overage_amount',
        'total_amount',
        'total_units',
        'status',
        'generated_at',
        'billing_parties',
        'currency',
    ];

    protected function casts(): array
    {
        return [
            'cycle_start_at' => 'immutable_datetime',
            'cycle_end_at' => 'immutable_datetime',
            'base_amount' => 'decimal:2',
            'overage_amount' => 'decimal:2',
            'total_amount' => 'decimal:2',
            'total_units' => 'integer',
            'status' => InvoiceStatus::class,
            'generated_at' => 'immutable_datetime',
            'finalized_at' => 'immutable_datetime',
            'billing_parties' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $invoice): void {
            if ($invoice->getRawOriginal('finalized_at') !== null
                || $invoice->finalized_at === null
                || array_diff(array_keys($invoice->getDirty()), ['finalized_at', 'updated_at']) !== []) {
                throw new LogicException('Invoices may only be sealed once.');
            }
        });

        static::deleting(function (): never {
            throw new LogicException('Invoices are retained for financial history.');
        });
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

    public function items(): HasMany
    {
        return $this->hasMany(InvoiceItem::class);
    }
}
