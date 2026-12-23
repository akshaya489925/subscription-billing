<?php

namespace App\Services;

use App\Models\Merchant;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;

final class PlanCatalog
{
    public function activePlans(Merchant $merchant): Collection
    {
        $load = fn () => $merchant->plans()->where('is_active', true)->orderBy('name')->orderBy('id')->get();

        if ($merchant->getConnection()->transactionLevel() > 0) {
            return $load();
        }

        $key = self::key($merchant->id);

        return Cache::get($key) ?? Cache::lock($key.':lock', 30)->block(5, fn () => Cache::remember(
            $key,
            (int) config('cache.plan_ttl'),
            $load,
        ));
    }

    public function invalidate(int $merchantId): void
    {
        $key = self::key($merchantId);

        Cache::lock($key.':lock', 30)->block(5, fn () => Cache::forget($key));
    }

    private static function key(int $merchantId): string
    {
        return "merchant:{$merchantId}:plans:active";
    }
}
