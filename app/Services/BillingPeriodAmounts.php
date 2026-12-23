<?php

namespace App\Services;

use Brick\Math\BigDecimal;
use Brick\Math\BigInteger;
use Brick\Math\RoundingMode;
use DomainException;

final class BillingPeriodAmounts
{
    /** @return array<string, string> */
    public static function calculate(
        string $basePrice,
        string $includedUnits,
        string $overageRate,
        string $usageUnits,
        int $activeMicroseconds,
        int $cycleMicroseconds,
    ): array {
        $base = BigDecimal::of($basePrice)->toScale(2);
        $included = BigInteger::of($includedUnits);
        $rate = BigDecimal::of($overageRate)->toScale(6);
        $usage = BigInteger::of($usageUnits);

        if ($activeMicroseconds <= 0 || $activeMicroseconds > $cycleMicroseconds
            || $base->isNegative() || $included->isNegative() || $rate->isNegative() || $usage->isNegative()) {
            throw new DomainException('Billing periods require positive duration and non-negative pricing and usage.');
        }

        $proratedBase = $base->multipliedBy($activeMicroseconds)
            ->dividedBy($cycleMicroseconds, 2, RoundingMode::HALF_UP);
        $allowance = $included->toBigDecimal()->multipliedBy($activeMicroseconds)
            ->dividedBy($cycleMicroseconds, 6, RoundingMode::HALF_UP);
        $overage = BigDecimal::max('0.000000', $usage->toBigDecimal()->minus($allowance));
        $overageAmount = $overage->multipliedBy($rate)->toScale(2, RoundingMode::HALF_UP);

        return [
            'original_base_price' => (string) $base,
            'prorated_base_amount' => (string) $proratedBase,
            'original_included_units' => (string) $included,
            'prorated_included_units' => (string) $allowance,
            'usage_units' => (string) $usage,
            'overage_units' => (string) $overage,
            'overage_rate' => (string) $rate,
            'overage_amount' => (string) $overageAmount,
            'total_amount' => (string) $proratedBase->plus($overageAmount),
        ];
    }
}
