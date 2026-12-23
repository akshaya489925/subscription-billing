<?php

namespace Tests\Feature;

use App\Exceptions\BillingUsageNotReady;
use App\Models\Merchant;
use App\Models\Plan;
use App\Models\Subscription;
use App\Services\BillingCalculationService;
use App\Services\InvoiceService;
use App\Services\SubscriptionService;
use App\Services\UsageAggregationService;
use App\Services\UsageIngestionService;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\AuthDatabaseTestCase;

class BillingCalculationTest extends AuthDatabaseTestCase
{
    public static function fullMonthUsage(): array
    {
        return [
            'zero usage' => [0, '0.00', '100.00'],
            'below allowance' => [99, '0.00', '100.00'],
            'equal to allowance' => [100, '0.00', '100.00'],
            'above allowance' => [101, '0.10', '100.10'],
        ];
    }

    #[DataProvider('fullMonthUsage')]
    public function test_full_month_uses_verified_usage_and_historical_price_without_side_effects(
        int $units,
        string $overage,
        string $total,
    ): void {
        $subscription = $this->subscription('2026-06-01T00:00:00Z');
        $hasUsage = $units > 0;
        if ($hasUsage) {
            $this->usage($subscription, 'mid-month-usage', $units, '2026-06-15T11:00:00Z');
            $this->aggregate($subscription, '2026-06-15');
        }
        $subscription->plan->update(['base_price' => '900.00', 'included_units' => 1, 'overage_rate' => '9.000000']);
        $this->at('2026-07-04T00:00:00Z');

        $result = $this->bill($subscription, '2026-06-01', '2026-07-01');

        $this->assertSame($subscription->merchant_id, $result['merchant_id']);
        $this->assertSame($subscription->customer_id, $result['customer_id']);
        $this->assertSame($subscription->id, $result['subscription_id']);
        $this->assertSame('INR', $result['currency']);
        $this->assertSame((string) $units, $result['total_usage_units']);
        $this->assertSame('100.00', $result['periods'][0]['original_base_price']);
        $this->assertSame('100.000000', $result['periods'][0]['prorated_included_units']);
        $this->assertSame('100.00', $result['total_base_amount']);
        $this->assertSame($overage, $result['total_overage_amount']);
        $this->assertSame($total, $result['total_amount']);
        $this->assertSame($result, $this->bill($subscription, '2026-06-01', '2026-07-01'));
        $this->assertDatabaseCount('daily_usage_summaries', (int) $hasUsage);
        $this->assertDatabaseCount('invoices', 0);
        $this->assertDatabaseCount('invoice_items', 0);
    }

    public function test_february_proration_uses_the_actual_month_length(): void
    {
        $price = ['base_price' => '290.00', 'included_units' => 29];
        $leap = $this->subscription('2024-02-15T00:00:00Z', $price);
        $this->at('2024-03-04T00:00:00Z');
        $leapBill = $this->bill($leap, '2024-02-01', '2024-03-01');

        $ordinary = $this->subscription('2025-02-15T00:00:00Z', $price);
        $this->at('2025-03-04T00:00:00Z');
        $ordinaryBill = $this->bill($ordinary, '2025-02-01', '2025-03-01');

        $this->assertSame('150.00', $leapBill['total_amount']);
        $this->assertSame('15.000000', $leapBill['periods'][0]['prorated_included_units']);
        $this->assertSame('145.00', $ordinaryBill['total_amount']);
        $this->assertSame('14.500000', $ordinaryBill['periods'][0]['prorated_included_units']);
        $this->assertSame('0', $ordinaryBill['total_usage_units']);
    }

    public function test_yearly_proration_counts_leap_year_days(): void
    {
        $subscription = $this->subscription('2024-07-01T00:00:00Z', [
            'billing_cycle' => 'yearly', 'base_price' => '3660.00', 'included_units' => 366,
        ]);
        $this->at('2025-01-04T00:00:00Z');

        $result = $this->bill($subscription, '2024-01-01', '2025-01-01');

        $this->assertSame('1840.00', $result['total_base_amount']);
        $this->assertSame('184.000000', $result['periods'][0]['prorated_included_units']);
        $this->assertSame('yearly', $result['periods'][0]['billing_cycle']);
    }

    public function test_frequency_transition_bills_only_the_new_calendar_tail(): void
    {
        $subscription = $this->subscription('2024-02-01T00:00:00Z');
        $annual = $this->plan($subscription->merchant, [
            'name' => 'Yearly', 'billing_cycle' => 'yearly', 'base_price' => '3660.00', 'included_units' => 366,
        ]);
        $this->at('2024-02-10T00:00:00Z');
        $service = app(SubscriptionService::class);
        $service->changePlan($subscription->merchant_id, $subscription, $annual->id);
        $this->at('2024-03-04T00:00:00Z');
        app(InvoiceService::class)->generateDue($subscription->merchant_id, $subscription->id);
        $this->at('2025-01-04T00:00:00Z');

        $monthly = $this->bill($subscription, '2024-02-01', '2024-03-01');
        $yearly = $this->bill($subscription, '2024-03-01', '2025-01-01');

        $this->assertSame('100.00', $monthly['total_amount']);
        $this->assertSame('3060.00', $yearly['total_amount']);
        $this->assertSame('306.000000', $yearly['periods'][0]['prorated_included_units']);
        $this->assertSame($monthly['cycle_end_at'], $yearly['cycle_start_at']);
    }

    public function test_multiple_same_day_plan_changes_reconcile_rounded_segment_charges(): void
    {
        $subscription = $this->subscription('2026-06-01T00:00:00Z', [
            'base_price' => '3000.00', 'included_units' => 300, 'overage_rate' => '0.500000',
        ]);
        $basic = $subscription->plan;
        $premium = $this->plan($subscription->merchant, [
            'name' => 'Premium', 'base_price' => '6000.00', 'included_units' => 600, 'overage_rate' => '0.250000',
        ]);
        $this->usage($subscription, 'old', 154, '2026-06-15T23:59:59.999999Z');

        $this->at('2026-06-16T00:00:00Z');
        $change = app(SubscriptionService::class);
        $change->changePlan($subscription->merchant_id, $subscription, $premium->id);
        $this->usage($subscription, 'upgrade', 12, '2026-06-16T00:00:00Z');

        $basic->update(['base_price' => '3300.00']);
        $this->at('2026-06-16T12:00:00Z');
        $change->changePlan($subscription->merchant_id, $subscription, $basic->id);
        $this->usage($subscription, 'downgrade', 140, '2026-06-16T12:00:00Z');
        $basic->update(['base_price' => '9999.00', 'overage_rate' => '9.000000']);

        $this->aggregate($subscription, '2026-06-15', '2026-06-16');
        $this->at('2026-07-04T00:00:00Z');
        $bill = $this->bill($subscription, '2026-06-01', '2026-07-01');
        $periods = $bill['periods'];

        $this->assertSame(['1500.00', '100.00', '1595.00'], array_column($periods, 'prorated_base_amount'));
        $this->assertSame(['150.000000', '10.000000', '145.000000'], array_column($periods, 'prorated_included_units'));
        $this->assertSame(['154', '12', '140'], array_column($periods, 'usage_units'));
        $this->assertSame(['2.00', '0.50', '0.00'], array_column($periods, 'overage_amount'));
        $this->assertSame(['1502.00', '100.50', '1595.00'], array_column($periods, 'total_amount'));
        $this->assertSame($periods[1]['period_end_at'], $periods[2]['period_start_at']);
        $this->assertSame('306', $bill['total_usage_units']);
        $this->assertSame('3195.00', $bill['total_base_amount']);
        $this->assertSame('2.50', $bill['total_overage_amount']);
        $this->assertSame('3197.50', $bill['total_amount']);
    }

    public function test_partial_day_cancellation_stops_charges_at_its_utc_instant(): void
    {
        $subscription = $this->subscription('2026-06-01T00:00:00Z', [
            'base_price' => '3000.00', 'included_units' => 300, 'overage_rate' => '0.500000',
        ]);
        $this->usage($subscription, 'before-cancellation', 17, '2026-06-02T11:59:59.999999Z');
        $this->at('2026-06-02T17:30:00+05:30');
        app(SubscriptionService::class)->cancel($subscription->merchant_id, $subscription);
        $this->aggregate($subscription, '2026-06-02');

        $this->at('2026-06-05T11:59:59.999999Z');
        $this->assertUsageNotReady($subscription, 'late-arrival window');
        $this->at('2026-06-05T12:00:00Z');
        $bill = $this->bill($subscription, '2026-06-01', '2026-07-01');

        $this->assertSame('2026-06-02T12:00:00.000000Z', $bill['periods'][0]['period_end_at']);
        $this->assertSame('150.00', $bill['total_base_amount']);
        $this->assertSame('15.000000', $bill['periods'][0]['prorated_included_units']);
        $this->assertSame('1.00', $bill['total_overage_amount']);
        $this->assertSame('151.00', $bill['total_amount']);
    }

    public function test_missing_usage_requires_aggregation_even_after_the_grace_window(): void
    {
        $subscription = $this->subscription('2026-06-01T00:00:00Z');
        $this->usage($subscription, 'missing', 30, '2026-06-30T10:00:00Z');
        $this->at('2026-07-04T00:00:00Z');

        $this->assertUsageNotReady($subscription, 'missing or stale');
        $this->aggregate($subscription, '2026-06-30');
        $this->assertSame('30', $this->bill($subscription, '2026-06-01', '2026-07-01')['total_usage_units']);
    }

    public function test_late_usage_and_wrong_totals_fail_until_summaries_match(): void
    {
        $subscription = $this->subscription('2026-06-01T00:00:00Z', ['included_units' => 0]);
        $this->usage($subscription, 'first', 25, '2026-06-30T10:00:00Z');
        $this->aggregate($subscription, '2026-06-30');

        $this->at('2026-07-02T10:00:00Z');
        $this->usage($subscription, 'late', 4, '2026-06-30T11:00:00Z', '2026-07-02T10:00:00Z');
        $this->at('2026-07-04T00:00:00Z');
        $this->assertUsageNotReady($subscription, 'missing or stale');

        $this->aggregate($subscription, '2026-06-30');
        $this->assertSame('102.90', $this->bill($subscription, '2026-06-01', '2026-07-01')['total_amount']);
        $subscription->dailyUsageSummaries()->update(['total_units' => 1]);
        $this->assertUsageNotReady($subscription, 'missing or stale');
    }

    public function test_overlapping_pricing_periods_fail_without_a_partial_total(): void
    {
        $subscription = $this->subscription('2026-06-01T00:00:00Z');
        $first = $subscription->periods()->sole();
        $attributes = $first->getAttributes();
        unset($attributes['id'], $attributes['open_subscription_id']);
        $attributes['effective_from'] = '2026-06-03 00:00:00.000000';
        $attributes['effective_to'] = '2026-06-05 00:00:00.000000';
        DB::table('subscription_periods')->insert($attributes);
        $this->at('2026-07-04T00:00:00Z');

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('overlap');
        $this->bill($subscription, '2026-06-01', '2026-07-01');
    }

    public function test_non_contiguous_pricing_periods_fail(): void
    {
        $subscription = $this->subscription('2026-06-01T00:00:00Z');
        $subscription->periods()->sole()->update(['effective_to' => '2026-06-29 00:00:00.000000']);
        $this->at('2026-07-04T00:00:00Z');

        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('do not cover');
        $this->bill($subscription, '2026-06-01', '2026-07-01');
    }

    public function test_usage_totals_can_exceed_the_native_integer_across_days(): void
    {
        $subscription = $this->subscription('2026-06-01T00:00:00Z', ['overage_rate' => '0.000000']);
        $this->usage($subscription, 'large-first-day', PHP_INT_MAX, '2026-06-01T08:00:00Z');
        $this->usage($subscription, 'large-second-day', PHP_INT_MAX, '2026-06-02T08:00:00Z');
        $this->aggregate($subscription, '2026-06-01', '2026-06-02');
        $this->at('2026-07-04T00:00:00Z');
        $bill = $this->bill($subscription, '2026-06-01', '2026-07-01');

        $this->assertSame('18446744073709551614', $bill['total_usage_units']);
        $this->assertSame('100.00', $bill['total_amount']);
    }

    public function test_legacy_period_with_matching_nominal_cycle_remains_billable(): void
    {
        $subscription = $this->subscription('2026-06-01T00:00:00Z');
        DB::table('subscription_periods')->where('subscription_id', $subscription->id)
            ->update(['cycle_start_at' => null, 'cycle_end_at' => null]);
        $this->at('2026-07-04T00:00:00Z');

        $this->assertSame('100.00', $this->bill($subscription, '2026-06-01', '2026-07-01')['total_amount']);
    }

    public function test_other_merchants_cannot_calculate_a_subscription(): void
    {
        $subscription = $this->subscription('2026-06-01T00:00:00Z');
        $other = Merchant::factory()->create();
        $this->at('2026-07-04T00:00:00Z');

        $this->expectException(ModelNotFoundException::class);
        app(BillingCalculationService::class)->calculate($other->id, $subscription->id, $this->utc('2026-06-01'), $this->utc('2026-07-01'));
    }

    private function subscription(string $start, array $values = []): Subscription
    {
        $this->at($start);
        $merchant = Merchant::factory()->create();
        $customer = $merchant->customers()->create(['name' => 'Test Customer', 'email' => 'test@example.test']);
        $plan = $this->plan($merchant, $values);

        return app(SubscriptionService::class)->create($merchant->id, $customer->id, $plan->id);
    }

    private function plan(Merchant $merchant, array $values): Plan
    {
        return $merchant->plans()->create($values + [
            'name' => 'Standard', 'base_price' => '100.00', 'billing_cycle' => 'monthly',
            'included_units' => 100, 'overage_rate' => '0.100000',
        ]);
    }

    private function usage(Subscription $subscription, string $key, int $units, string $occurredAt, ?string $receivedAt = null): void
    {
        $this->at($receivedAt ?? $occurredAt);
        app(UsageIngestionService::class)->ingest(
            $subscription->merchant_id, $key, $subscription->customer_id, $units, $this->utc($occurredAt),
        );
    }

    private function aggregate(Subscription $subscription, string ...$dates): void
    {
        foreach ($dates as $date) {
            app(UsageAggregationService::class)->aggregate($subscription->merchant_id, $date);
        }
    }

    private function bill(Subscription $subscription, string $start, string $end): array
    {
        return app(BillingCalculationService::class)
            ->calculate($subscription->merchant_id, $subscription->id, $this->utc($start), $this->utc($end));
    }

    private function assertUsageNotReady(Subscription $subscription, string $message): void
    {
        try {
            $this->bill($subscription, '2026-06-01', '2026-07-01');
            $this->fail('Billing unexpectedly accepted incomplete usage.');
        } catch (BillingUsageNotReady $exception) {
            $this->assertStringContainsString($message, $exception->getMessage());
        }
    }

    private function at(string $date): void
    {
        $this->travelTo($this->utc($date));
    }

    private function utc(string $date): CarbonImmutable
    {
        return CarbonImmutable::parse($date, 'UTC')->utc();
    }
}
