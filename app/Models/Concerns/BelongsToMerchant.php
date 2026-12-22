<?php

namespace App\Models\Concerns;

use Illuminate\Database\Eloquent\Builder;

trait BelongsToMerchant
{
    public function scopeForMerchant(Builder $query, int $merchantId): Builder
    {
        return $query->where($query->getModel()->qualifyColumn('merchant_id'), $merchantId);
    }
}
