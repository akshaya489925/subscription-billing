<?php

namespace Tests\Feature;

use App\Models\Merchant;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\SubscriptionPeriod;
use App\Models\User;
use App\Services\SubscriptionService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\AuthDatabaseTestCase;

class MerchantDashboardTest extends AuthDatabaseTestCase
{
    public function test_top_five_ranks_completed_days_and_breaks_ties_by_customer_id(): void
    {
        $this->at('2026-04-01');
        $merchant = Merchant::factory()->create();
        $plan = $this->plan($merchant);
        $customers = [];
        foreach ([20, 100, 70, 40, 40, 50, 10] as $units) {
            $subscription = $this->subscribe($merchant, $plan);
            $customers[] = $subscription->customer_id;
            $this->record($subscription->periods()->sole(), '2026-04-02', $units);
        }
        $this->record($subscription->periods()->sole(), '2026-04-10', 500);
        $this->at('2026-04-10 12:00:00');
        $this->actingAs(User::factory()->merchantAdmin($merchant)->create());

        DB::enableQueryLog();
        $response = $this->getJson(route('merchants.dashboard', $merchant))->assertOk();
        $queries = array_column(DB::getQueryLog(), 'query');
        DB::disableQueryLog();

        $this->assertSame([$customers[1], $customers[2], $customers[5], $customers[3], $customers[4]],
            array_column($response->json('top_customers'), 'customer_id'));
        $this->assertSame(['100', '70', '50', '40', '40'], array_column($response->json('top_customers'), 'total_usage'));
        $this->assertStringNotContainsString('usage_events', implode(' ', $queries));
        $this->assertCount(2, array_filter($queries, fn (string $query) => str_contains($query, 'daily_usage_summaries')));
    }

    public function test_projection_uses_prorated_snapshot_allowances_and_rates_across_plan_changes(): void
    {
        $this->at('2026-04-03');
        $merchant = Merchant::factory()->create();
        $starter = $this->plan($merchant, 'Starter', 90, '0.500000');
        $premium = $this->plan($merchant, 'Premium', 180, '0.200000');
        $subscription = $this->subscribe($merchant, $starter);
        $this->record($subscription->periods()->sole(), '2026-04-04', 30);

        $this->at('2026-04-06');
        app(SubscriptionService::class)->changePlan($merchant->id, $subscription, $premium->id);
        $open = $subscription->periods()->whereNull('effective_to')->sole();
        $this->record($open, '2026-04-09', 50);
        $this->record($open, '2026-04-11', 1000);
        $premium->update(['overage_rate' => '9.000000']);

        $this->at('2026-04-11 12:00:00');
        config([
            'cache.plan_ttl' => 420,
            'usage.aggregation_chunk_size' => 1234,
            'usage.requests_per_minute' => 87,
        ]);
        $this->actingAs(User::factory()->merchantAdmin($merchant)->create())
            ->getJson(route('merchants.dashboard', $merchant))->assertOk()
            ->assertJsonPath('projected_overage_revenue', ['amount' => '30.50', 'currency' => 'INR'])
            ->assertJsonPath('current_cycle_usage', ['total_units' => '80', 'included_units' => '159'])
            ->assertJsonPath('active_plans.0.plan_name', 'Premium')
            ->assertJsonCount(30, 'daily_usage_trend')
            ->assertJsonPath('daily_usage_trend.0', ['date' => '2026-03-12', 'total_units' => '0'])
            ->assertJsonPath('daily_usage_trend.28', ['date' => '2026-04-09', 'total_units' => '50'])
            ->assertJsonPath('daily_usage_trend.29', ['date' => '2026-04-10', 'total_units' => '0']);

        $this->get(route('merchants.workspace', $merchant))->assertOk()
            ->assertSeeTextInOrder(['Current billing cycle usage', '80', 'units used', '159 prorated included units'])
            ->assertSeeText('INR 30.50')
            ->assertSeeText('Premium')
            ->assertSeeText('420 seconds TTL')
            ->assertSeeText('1,234 rows per batch')
            ->assertSeeText('87 requests per minute per token')
            ->assertSeeText('2026-03-12 to 2026-04-10 UTC');
    }

    public function test_churn_uses_matched_completed_days_and_a_strict_fifty_percent_boundary(): void
    {
        $this->at('2026-03-01');
        $merchant = Merchant::factory()->create();
        $plan = $this->plan($merchant, cycle: 'yearly');
        $risk = $this->subscribe($merchant, $plan);
        $boundary = $this->subscribe($merchant, $plan);
        $stopped = $this->subscribe($merchant, $plan);
        $new = $this->subscribe($merchant, $plan);

        foreach ([$risk, $boundary, $stopped] as $subscription) {
            $this->record($subscription->periods()->sole(), '2026-03-05', 100);
        }
        $this->record($risk->periods()->sole(), '2026-04-05', 49);
        $this->record($risk->periods()->sole(), '2026-04-11', 900);
        $this->record($boundary->periods()->sole(), '2026-04-05', 50);
        $this->record($boundary->periods()->sole(), '2026-03-25', 900);
        $this->record($new->periods()->sole(), '2026-04-05', 5);

        $this->at('2026-04-11 12:00:00');
        $this->actingAs(User::factory()->merchantAdmin($merchant)->create())
            ->getJson(route('merchants.dashboard', $merchant))->assertOk()
            ->assertJsonPath('churn_comparison.days', 10)
            ->assertJsonCount(2, 'churn_risk')
            ->assertJsonPath('churn_risk.0.customer_id', $risk->customer_id)
            ->assertJsonPath('churn_risk.0.previous_month_usage', '100')
            ->assertJsonPath('churn_risk.0.current_month_usage', '49')
            ->assertJsonPath('churn_risk.0.percentage_decrease', '51.00')
            ->assertJsonPath('churn_risk.1.customer_id', $stopped->customer_id)
            ->assertJsonPath('churn_risk.1.current_month_usage', '0')
            ->assertJsonPath('churn_risk.1.percentage_decrease', '100.00');
    }

    public function test_empty_dashboard_does_not_include_other_merchants_and_access_is_scoped(): void
    {
        $this->at('2026-03-01');
        $merchant = Merchant::factory()->create();
        $other = Merchant::factory()->create();
        $subscription = $this->subscribe($other, $this->plan($other, cycle: 'yearly'));
        $period = $subscription->periods()->sole();
        $this->record($period, '2026-03-02', 3000);
        $this->record($period, '2026-04-02', 1000);
        $this->at('2026-04-10');
        $this->getJson(route('merchants.dashboard', $merchant))->assertUnauthorized();
        $this->actingAs(User::factory()->merchantAdmin($merchant)->create())
            ->getJson(route('merchants.dashboard', $merchant))->assertOk()
            ->assertJsonPath('top_customers', [])
            ->assertJsonPath('churn_risk', [])
            ->assertJsonPath('current_cycle_usage.total_units', '0')
            ->assertJsonPath('active_plans', [])
            ->assertJsonPath('daily_usage_trend.22.total_units', '0')
            ->assertJsonPath('projected_overage_revenue.amount', '0.00');
        $this->getJson(route('merchants.dashboard', $other))->assertForbidden();
        $this->get(route('merchants.workspace', $other))->assertForbidden();
        $this->get(route('dashboard'))->assertOk()
            ->assertSeeText('No active subscriptions.')
            ->assertSeeText('No usage recorded this month.')
            ->assertSeeText('No usage recorded in the last 30 days.')
            ->assertSeeText('No customers meet the churn threshold.')
            ->assertDontSeeText('1,000');
        $this->actingAs(User::factory()->superAdmin()->create())
            ->getJson(route('merchants.dashboard', $other))->assertOk()
            ->assertJsonPath('top_customers.0.total_usage', '1000')
            ->assertJsonPath('churn_risk.0.customer_id', $subscription->customer_id)
            ->assertJsonPath('daily_usage_trend.22', ['date' => '2026-04-02', 'total_units' => '1000']);
        $this->get(route('merchants.workspace', $other))->assertOk()->assertSeeText('1,000');
    }

    public function test_workspace_shows_an_error_and_retry_link_when_analytics_fail(): void
    {
        $merchant = Merchant::factory()->create();
        Schema::drop('daily_usage_summaries');

        $this->actingAs(User::factory()->merchantAdmin($merchant)->create())
            ->get(route('merchants.workspace', $merchant))->assertServiceUnavailable()
            ->assertSeeText('Dashboard data is temporarily unavailable.')
            ->assertSeeText('Try again')
            ->assertDontSeeText('Projected overage revenue');
    }

    public function test_churn_comparison_caps_the_window_at_the_shorter_month(): void
    {
        $this->at('2026-02-01');
        $merchant = Merchant::factory()->create();
        $subscription = $this->subscribe($merchant, $this->plan($merchant, cycle: 'yearly'));
        $period = $subscription->periods()->sole();
        $this->record($period, '2026-02-28', 100);
        $this->record($period, '2026-03-28', 10);
        $this->record($period, '2026-03-29', 100);
        $this->actingAs(User::factory()->merchantAdmin($merchant)->create());

        $this->at('2026-03-01');
        $this->getJson(route('merchants.dashboard', $merchant))->assertOk()
            ->assertJsonPath('churn_comparison.days', 0)
            ->assertJsonPath('churn_risk', []);

        $this->at('2026-03-31');
        $this->getJson(route('merchants.dashboard', $merchant))->assertOk()
            ->assertJsonPath('churn_comparison.days', 28)
            ->assertJsonPath('top_customers.0.total_usage', '110')
            ->assertJsonPath('churn_risk.0.current_month_usage', '10')
            ->assertJsonPath('churn_risk.0.percentage_decrease', '90.00');
    }

    private function at(string $time): void
    {
        $this->travelTo(CarbonImmutable::parse($time, 'UTC'));
    }

    private function plan(
        Merchant $merchant,
        string $name = 'Metered',
        int $allowance = 100,
        string $rate = '0.100000',
        string $cycle = 'monthly',
    ): Plan {
        return $merchant->plans()->create([
            'name' => $name,
            'billing_cycle' => $cycle,
            'base_price' => '100.00',
            'included_units' => $allowance,
            'overage_rate' => $rate,
        ]);
    }

    private function subscribe(Merchant $merchant, Plan $plan): Subscription
    {
        $customer = $merchant->customers()->create(['name' => 'Customer', 'email' => fake()->unique()->safeEmail()]);

        return app(SubscriptionService::class)->create($merchant->id, $customer->id, $plan->id);
    }

    private function record(SubscriptionPeriod $period, string $date, int $units): void
    {
        $period->dailyUsageSummaries()->make(['usage_date' => $date, 'total_units' => $units, 'event_count' => 1])
            ->forceFill(['merchant_id' => $period->merchant_id, 'subscription_id' => $period->subscription_id,
                'customer_id' => Subscription::findOrFail($period->subscription_id)->customer_id])
            ->save();
    }
}
