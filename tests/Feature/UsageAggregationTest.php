<?php

namespace Tests\Feature;

use App\Jobs\AggregateDailyUsageJob;
use App\Models\DailyUsageSummary;
use App\Models\Subscription;
use App\Services\SubscriptionService;
use App\Services\UsageAggregationService;
use App\Services\UsageIngestionService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Tests\Support\AuthDatabaseTestCase;
use Tests\Support\UsageFixtures;

class UsageAggregationTest extends AuthDatabaseTestCase
{
    private const DAY = '2026-12-17';

    protected function setUp(): void
    {
        parent::setUp();

        config(['usage.aggregation_chunk_size' => 2]);
        $this->at('2026-12-17T00:00:00Z');
    }

    public function test_chunks_combine_absolute_totals_for_multiple_customers_without_crossing_tenants(): void
    {
        $first = UsageFixtures::create();
        $otherMerchant = UsageFixtures::create();
        $customer = $first->merchant->customers()->create(['name' => 'Second customer', 'email' => 'second@example.test']);
        $second = app(SubscriptionService::class)->create($first->merchant_id, $customer->id, $first->plan_id);
        $this->at('2026-12-17T18:00:00Z');

        $this->event($first, 'e1', 3);
        $this->event($second, 'e2', 8);
        $this->event($otherMerchant, 'e1', 200);
        $this->event($first, 'e3', 5);
        $this->event($second, 'e4', 4);
        $this->event($first, 'e5', 12);

        $result = $this->aggregate($first);
        $this->assertSame(['source_events' => 5, 'summaries_written' => 2, 'finalized_groups' => 0], $result);
        $this->assertSame([20, 3], $this->totals($first));
        $this->assertSame([12, 2], $this->totals($second));
        $this->assertFalse(DailyUsageSummary::forMerchant($otherMerchant->merchant_id)->exists());

        $this->assertSame(1, $this->aggregate($otherMerchant)['source_events']);
        $this->assertSame([200, 1], $this->totals($otherMerchant));
        $this->assertDatabaseCount('usage_aggregation_staging', 0);
    }

    public function test_same_day_plan_changes_and_utc_midnight_keep_separate_buckets(): void
    {
        $subscription = UsageFixtures::create();
        $old = $subscription->periods()->sole();
        $premium = $subscription->merchant->plans()->create([
            'name' => 'Premium', 'billing_cycle' => 'monthly', 'base_price' => '500.00',
            'included_units' => 100, 'overage_rate' => '0.100000',
        ]);

        $this->at('2026-12-17T12:00:00.123456Z');
        app(SubscriptionService::class)->changePlan($subscription->merchant_id, $subscription, $premium->id);
        $new = $subscription->periods()->whereNull('effective_to')->sole();
        $this->at('2026-12-18T03:00:00Z');

        $this->event($subscription, 'old-plan', 9, '2026-12-17T12:00:00.123455Z');
        $this->event($subscription, 'new-plan', 5, '2026-12-17T12:00:00.123456Z');
        $this->event($subscription, 'still-yesterday', 2, '2026-12-18T01:59:59.999999+02:00');
        $this->event($subscription, 'next-day', 11, '2026-12-18T02:00:00+02:00');

        $this->aggregate($subscription);
        $this->aggregate($subscription, '2026-12-18');

        $this->assertDatabaseHas('daily_usage_summaries', [
            'subscription_period_id' => $old->id, 'usage_date' => self::DAY, 'total_units' => 9, 'event_count' => 1,
        ]);
        $this->assertDatabaseHas('daily_usage_summaries', [
            'subscription_period_id' => $new->id, 'usage_date' => self::DAY, 'total_units' => 7, 'event_count' => 2,
        ]);
        $this->assertDatabaseHas('daily_usage_summaries', [
            'subscription_period_id' => $new->id, 'usage_date' => '2026-12-18', 'total_units' => 11, 'event_count' => 1,
        ]);
        $this->assertDatabaseCount('daily_usage_summaries', 3);
    }

    public function test_an_empty_run_and_identical_reruns_do_not_create_or_rewrite_summaries(): void
    {
        $subscription = UsageFixtures::create();
        $this->assertSame([
            'source_events' => 0, 'summaries_written' => 0, 'finalized_groups' => 0,
        ], $this->aggregate($subscription));
        $this->assertDatabaseCount('daily_usage_summaries', 0);

        $this->at('2026-12-17T14:00:00Z');
        $this->event($subscription, 'one', 42);
        $this->at('2026-12-18T00:00:00Z');
        AggregateDailyUsageJob::dispatch($subscription->merchant_id, self::DAY);
        $original = DailyUsageSummary::sole();

        $this->at('2026-12-18T00:30:00Z');
        AggregateDailyUsageJob::dispatch($subscription->merchant_id, self::DAY);
        $this->assertDatabaseHas('usage_aggregation_scopes', [
            'merchant_id' => $subscription->merchant_id,
            'usage_date' => self::DAY,
            'completed_at' => '2026-12-18 00:30:00.000000',
        ]);
        $current = DailyUsageSummary::sole();
        $this->assertSame($original->id, $current->id);
        $this->assertEquals($original->updated_at, $current->updated_at);
        $this->assertSame([42, 1], $this->totals($subscription));
    }

    public function test_finalized_cycle_summaries_are_never_rewritten(): void
    {
        $subscription = UsageFixtures::create();
        $this->at('2026-12-17T14:00:00Z');
        $this->event($subscription, 'accepted', 19);
        $this->aggregate($subscription);
        DailyUsageSummary::sole()->update(['total_units' => 17, 'event_count' => 1]);

        DB::table('invoices')->insert([
            'merchant_id' => $subscription->merchant_id, 'customer_id' => $subscription->customer_id,
            'subscription_id' => $subscription->id, 'invoice_number' => 'frozen-invoice',
            'cycle_start_at' => '2026-12-01 00:00:00.000000', 'cycle_end_at' => '2027-01-01 00:00:00.000000',
            'status' => 'void', 'base_amount' => '0.00', 'overage_amount' => '0.00',
            'total_amount' => '0.00', 'total_units' => 17, 'generated_at' => '2027-01-01 00:00:00.000000',
        ]);

        $result = $this->aggregate($subscription);
        $this->assertSame(1, $result['finalized_groups']);
        $this->assertSame(0, $result['summaries_written']);
        $this->assertSame([17, 1], $this->totals($subscription));
        $this->assertDatabaseHas('invoices', ['invoice_number' => 'frozen-invoice', 'total_units' => 17]);
    }

    public function test_database_queue_retry_restores_whole_totals_after_a_failed_publication(): void
    {
        $subscription = UsageFixtures::create();
        $this->at('2026-12-17T14:00:00Z');
        $this->event($subscription, 'original', 7);
        $this->aggregate($subscription);
        $this->event($subscription, 'new', 5);
        $this->event($subscription, 'newer', 2);

        config(['queue.default' => 'database', 'queue.connections.database.connection' => 'auth_test', 'queue.failed.database' => 'auth_test']);
        $injected = false;
        DB::connection()->beforeExecuting(function (string $sql) use (&$injected): void {
            if (! $injected && str_starts_with($sql, 'delete from "usage_aggregation_staging"')) {
                $injected = true;
                throw new RuntimeException('Simulated failure after publishing and before commit.');
            }
        });

        AggregateDailyUsageJob::dispatch($subscription->merchant_id, self::DAY);
        $this->artisan('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0])->assertSuccessful();
        $this->assertTrue($injected);
        $this->assertSame([7, 1], $this->totals($subscription));
        $this->assertDatabaseHas('jobs', ['attempts' => 1]);
        $this->assertDatabaseHas('usage_aggregation_scopes', ['source_event_count' => 1]);
        $this->assertDatabaseCount('usage_aggregation_staging', 0);

        $this->travel(31)->seconds();
        $this->artisan('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0])->assertSuccessful();
        $this->assertSame([14, 3], $this->totals($subscription));
        $this->assertDatabaseHas('usage_aggregation_scopes', ['source_event_count' => 3]);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 0);
    }

    public function test_reconciliation_enqueues_only_the_changed_closed_utc_date_and_merchant(): void
    {
        $late = UsageFixtures::create();
        $unchanged = UsageFixtures::create();
        $this->at('2026-12-17T18:00:00Z');
        $this->event($late, 'first', 1);
        $this->event($unchanged, 'other-merchant', 10);
        $this->aggregate($late);
        $this->aggregate($unchanged);
        $this->at('2026-12-19T00:00:00Z');

        $this->event($late, 'late-arrival', 4, '2026-12-17T23:59:59Z');
        $this->event($late, 'today-not-daily-yet', 100);
        Queue::fake();

        $this->artisan('usage:aggregate', ['--reconcile' => true])->assertSuccessful();
        Queue::assertPushed(AggregateDailyUsageJob::class, 1);
        Queue::assertPushed(AggregateDailyUsageJob::class, fn ($job) => $job->merchantId === $late->merchant_id && $job->usageDate === self::DAY);

        Queue::pushed(AggregateDailyUsageJob::class)->sole()->handle(app(UsageAggregationService::class));
        $this->assertSame([5, 2], $this->totals($late));
        $this->assertSame([10, 1], $this->totals($unchanged));
    }

    public function test_default_dispatch_uses_previous_utc_date_and_manual_scope_can_be_empty(): void
    {
        $subscription = UsageFixtures::create();
        $other = UsageFixtures::create();
        $this->at('2026-12-18T02:00:00Z');
        $this->event($subscription, 'yesterday', 5, '2026-12-17T15:00:00Z');
        $this->event($other, 'same-utc-day', 3);
        $this->at('2026-12-19T02:00:00+05:30');
        Queue::fake();

        $this->artisan('usage:aggregate')->assertSuccessful();
        Queue::assertPushed(AggregateDailyUsageJob::class, 1);
        Queue::assertPushed(AggregateDailyUsageJob::class, fn ($job) => $job->merchantId === $subscription->merchant_id && $job->usageDate === self::DAY);
        $this->artisan('usage:aggregate', ['--merchant' => $other->merchant_id, '--date' => '2026-12-16'])->assertSuccessful();
        Queue::assertPushed(AggregateDailyUsageJob::class, fn ($job) => $job->merchantId === $other->merchant_id && $job->usageDate === '2026-12-16');
        $this->artisan('usage:aggregate', ['--date' => '2026-02-30'])->assertExitCode(Command::INVALID);
        $this->artisan('usage:aggregate', ['--merchant' => '999999'])->assertExitCode(Command::INVALID);
    }

    private function at(string $utc): void
    {
        $this->travelTo(CarbonImmutable::parse($utc));
    }

    private function event(Subscription $subscription, string $event, int $units, ?string $occurredAt = null): void
    {
        app(UsageIngestionService::class)->ingest(
            $subscription->merchant_id,
            $event,
            $subscription->customer_id,
            $units,
            CarbonImmutable::parse($occurredAt ?? now('UTC')->format('c')),
        );
    }

    private function aggregate(Subscription $subscription, string $date = self::DAY): array
    {
        return app(UsageAggregationService::class)->aggregate($subscription->merchant_id, $date);
    }

    private function totals(Subscription $subscription): array
    {
        $summary = $subscription->dailyUsageSummaries()->where('usage_date', self::DAY)->sole();

        return [$summary->total_units, $summary->event_count];
    }
}
