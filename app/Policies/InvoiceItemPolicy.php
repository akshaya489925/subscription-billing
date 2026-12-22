<?php

namespace App\Policies;

use App\Models\InvoiceItem;
use Illuminate\Database\Eloquent\Model;

final class InvoiceItemPolicy extends MerchantResourcePolicy
{
    protected function merchantId(Model $record): ?int
    {
        return $record instanceof InvoiceItem ? $record->invoice?->merchant_id : null;
    }
}
