<?php

namespace Tests\Unit;

use App\Services\BillingPeriodAmounts;
use DomainException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class BillingPeriodAmountsTest extends TestCase
{
    public static function fullCycleUsage(): array
    {
        return [
            'zero usage' => ['100', '0', '0.000000', '0.00'],
            'below allowance' => ['100', '99', '0.000000', '0.00'],
            'equal allowance' => ['100', '100', '0.000000', '0.00'],
            'above allowance' => ['100', '101', '1.000000', '0.01'],
            'zero allowance' => ['0', '2', '2.000000', '0.01'],
            'both zero' => ['0', '0', '0.000000', '0.00'],
        ];
    }

    #[DataProvider('fullCycleUsage')]
    public function test_full_cycle_usage_never_produces_negative_charges(
        string $allowance,
        string $usage,
        string $overage,
        string $charge,
    ): void {
        $result = BillingPeriodAmounts::calculate('100.00', $allowance, '0.005000', $usage, 10, 10);

        $this->assertSame('100.00', $result['prorated_base_amount']);
        $this->assertSame($overage, $result['overage_units']);
        $this->assertSame($charge, $result['overage_amount']);
    }

    public function test_rounding_is_half_up_at_each_documented_scale(): void
    {
        $half = BillingPeriodAmounts::calculate('0.01', '1', '0.010000', '1', 1, 2);
        $this->assertSame('0.01', $half['prorated_base_amount']);
        $this->assertSame('0.500000', $half['prorated_included_units']);
        $this->assertSame('0.500000', $half['overage_units']);
        $this->assertSame('0.01', $half['overage_amount']);
        $this->assertSame('0.02', $half['total_amount']);

        $allowanceTie = BillingPeriodAmounts::calculate('0.00', '1', '0.000000', '0', 1, 2_000_000);
        $this->assertSame('0.000001', $allowanceTie['prorated_included_units']);
    }

    public function test_large_quantities_and_fractional_prices_are_exact(): void
    {
        $result = BillingPeriodAmounts::calculate('0.00', '0', '0.000001', '9007199254740993', 1, 1);

        $this->assertSame('9007199254740993.000000', $result['overage_units']);
        $this->assertSame('9007199254.74', $result['overage_amount']);
        $this->assertSame('9007199254.74', $result['total_amount']);
    }

    public function test_negative_prices_are_rejected(): void
    {
        $this->expectException(DomainException::class);

        BillingPeriodAmounts::calculate('-1.00', '10', '0.000000', '0', 1, 1);
    }
}
