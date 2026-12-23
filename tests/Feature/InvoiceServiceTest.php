<?php

namespace Tests\Feature;

use App\Enums\InvoiceStatus;
use App\Enums\SubscriptionStatus;
use App\Exceptions\BillingUsageNotReady;
use App\Jobs\GenerateInvoiceJob;
use App\Models\Invoice;
use App\Models\Subscription;
use App\Services\InvoiceService;
use App\Services\SubscriptionService;
use App\Services\UsageAggregationService;
use App\Services\UsageIngestionService;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Support\AuthDatabaseTestCase;
use Tests\Support\UsageFixtures;

class InvoiceServiceTest extends AuthDatabaseTestCase
{
    public function test_monthly_invoice_catches_up_stale_usage_and_renews_only_once(): void
    {
        $subscription = $this->subscription();
        $this->event($subscription, 'first', 100, '2026-06-30T10:00:00Z');
        app(UsageAggregationService::class)->aggregate($subscription->merchant_id, '2026-06-30');
        $this->event($subscription, 'late', 3, '2026-06-30T23:59:59Z', '2026-07-02T12:00:00Z');
        $this->assertSame(0, $this->service()->generateDue($subscription->merchant_id, $subscription->id));
        $this->assertFalse(app(SubscriptionService::class)->rollOver($subscription->merchant_id, $subscription, now()->toImmutable()));

        $this->at('2026-07-04T00:00:00Z');
        $invoice = $this->generateJune($subscription);
        $item = $invoice->items()->sole();
        $this->assertSame('100.00', $invoice->base_amount);
        $this->assertSame('0.30', $invoice->overage_amount);
        $this->assertSame('100.30', $invoice->total_amount);
        $this->assertSame(103, $invoice->total_units);
        $this->assertSame(InvoiceStatus::Issued, $invoice->status);
        $this->assertNotNull($invoice->finalized_at);
        $this->assertSame($invoice->total_amount, $item->total_amount);
        $this->assertSame('100.00', $item->original_base_price);
        $this->assertSame('100', $item->original_included_units);
        $this->assertSame('3.000000', $item->overage_units);
        $this->assertDatabaseHas('daily_usage_summaries', ['total_units' => 103, 'event_count' => 2]);

        $this->assertSame('2026-07-01', $subscription->refresh()->cycle_start_at->toDateString());
        $this->assertSame('2026-08-01', $subscription->cycle_end_at->toDateString());
        $this->assertSame($invoice->id, $this->generateJune($subscription)->id);
        $this->assertSame(0, $this->service()->generateDue($subscription->merchant_id, $subscription->id));
        $this->assertSame(2, $subscription->periods()->count());
        $this->assertDatabaseCount('invoices', 1);
        $this->assertDatabaseCount('invoice_items', 1);
    }

    public function test_midcycle_start_upgrade_and_downgrade_persist_exact_period_lines(): void
    {
        $subscription = $this->subscription('2026-06-02T00:00:00Z');
        $basic = $subscription->plan;
        $premium = $subscription->merchant->plans()->create([
            'name' => 'Premium', 'billing_cycle' => 'monthly', 'base_price' => '300.00',
            'included_units' => 300, 'overage_rate' => '0.250000',
        ]);
        $this->event($subscription, 'first', 20, '2026-06-15T23:59:59Z');
        $this->at('2026-06-16T00:00:00Z');
        $service = app(SubscriptionService::class);
        $service->changePlan($subscription->merchant_id, $subscription, $premium->id);
        $this->event($subscription, 'upgrade', 6, '2026-06-16T00:00:00Z');
        $this->at('2026-06-16T12:00:00Z');
        $basic->update(['base_price' => '120.00']);
        $service->changePlan($subscription->merchant_id, $subscription, $basic->id);
        $this->event($subscription, 'downgrade', 8, '2026-06-16T12:00:00Z');
        $this->at('2026-07-04T00:00:00Z');

        $invoice = $this->generateJune($subscription);
        $lines = $invoice->items()->orderBy('period_start_at')->get();
        $this->assertSame(['Metered', 'Premium', 'Metered'], $lines->pluck('description')->all());
        $this->assertSame(['100.00', '300.00', '120.00'], $lines->pluck('original_base_price')->all());
        $this->assertSame(['46.67', '5.00', '58.00'], $lines->pluck('base_amount')->all());
        $this->assertSame(['0.00', '0.25', '0.00'], $lines->pluck('overage_amount')->all());
        $this->assertSame([20, 6, 8], $lines->pluck('used_units')->all());
        $this->assertSame('109.92', $invoice->total_amount);
        $this->assertSame('2026-06-02', $lines[0]->period_start_at->toDateString());
        $this->assertSame($lines[1]->period_end_at->format('c'), $lines[2]->period_start_at->format('c'));
    }

    public function test_missed_yearly_cycles_are_invoiced_in_order_and_renewed_without_overage(): void
    {
        $subscription = $this->subscription('2024-01-01T00:00:00Z');
        $annual = $subscription->plan;
        $annual->update(['billing_cycle' => 'yearly', 'base_price' => '1200.00']);
        // Provision a separate customer using the yearly plan from the outset.
        $customer = $subscription->merchant->customers()->create(['name' => 'Annual', 'email' => 'annual@example.test']);
        $yearly = app(SubscriptionService::class)->create($subscription->merchant_id, $customer->id, $annual->id);
        $this->at('2026-01-04T00:00:00Z');

        $this->assertSame(2, $this->service()->generateDue($yearly->merchant_id, $yearly->id));
        $this->assertSame(0, $this->service()->generateDue($yearly->merchant_id, $yearly->id));
        $invoices = $yearly->invoices()->orderBy('cycle_start_at')->get();
        $this->assertSame(['1200.00', '1200.00'], $invoices->pluck('total_amount')->all());
        $this->assertSame(['0.00', '0.00'], $invoices->pluck('overage_amount')->all());
        $this->assertSame('2025-01-01', $invoices[1]->cycle_start_at->toDateString());
        $this->assertSame('2026-01-01', $yearly->refresh()->cycle_start_at->toDateString());
        $this->assertSame('2027-01-01', $yearly->cycle_end_at->toDateString());
    }

    public function test_legacy_already_rolled_cycles_can_be_discovered_without_renewing_the_current_one(): void
    {
        $subscription = $this->subscription();
        $old = $subscription->periods()->sole();
        $old->update(['effective_to' => '2026-07-01 00:00:00.000000']);
        $subscription->update([
            'cycle_start_at' => '2026-07-01 00:00:00.000000', 'cycle_end_at' => '2026-08-01 00:00:00.000000',
        ]);
        $new = $old->replicate(['open_subscription_id'])->fill([
            'effective_from' => '2026-07-01 00:00:00.000000', 'effective_to' => null,
            'cycle_start_at' => '2026-07-01 00:00:00.000000', 'cycle_end_at' => '2026-08-01 00:00:00.000000',
        ]);
        $new->save();
        $this->at('2026-07-04T00:00:00Z');

        $this->assertTrue($this->service()->dueSubscriptions()->whereKey($subscription->id)->exists());
        $this->assertSame(1, $this->service()->generateDue($subscription->merchant_id, $subscription->id));
        $this->assertSame('2026-06-01', $subscription->invoices()->sole()->cycle_start_at->toDateString());
        $this->assertSame('2026-08-01', $subscription->refresh()->cycle_end_at->toDateString());
        $this->assertSame(2, $subscription->periods()->count());
    }

    public function test_cancelled_subscriptions_bill_the_partial_cycle_without_renewing(): void
    {
        $subscription = $this->subscription();
        $this->at('2026-06-16T00:00:00Z');
        app(SubscriptionService::class)->cancel($subscription->merchant_id, $subscription);
        $this->at('2026-06-19T00:00:00Z');

        $this->assertSame(1, $this->service()->generateDue($subscription->merchant_id, $subscription->id));
        $invoice = $subscription->invoices()->sole();
        $this->assertSame('50.00', $invoice->total_amount);
        $this->assertSame('2026-06-16', $invoice->items()->sole()->period_end_at->toDateString());
        $this->assertSame(SubscriptionStatus::Cancelled, $subscription->refresh()->status);
        $this->assertSame(1, $subscription->periods()->count());
        $this->assertSame(0, $this->service()->generateDue($subscription->merchant_id, $subscription->id));
    }

    public function test_an_unverifiable_summary_blocks_finalization_and_renewal(): void
    {
        $subscription = $this->subscription();
        $period = $subscription->periods()->sole();
        DB::table('daily_usage_summaries')->insert([
            'merchant_id' => $subscription->merchant_id, 'customer_id' => $subscription->customer_id,
            'subscription_id' => $subscription->id, 'subscription_period_id' => $period->id,
            'usage_date' => '2026-06-30', 'total_units' => 100, 'event_count' => 1,
        ]);
        $this->at('2026-07-04T00:00:00Z');

        try {
            $this->generateJune($subscription);
            $this->fail('Invoice was generated without verifiable raw usage.');
        } catch (BillingUsageNotReady $exception) {
            $this->assertStringContainsString('no matching raw usage', $exception->getMessage());
        }

        $this->assertDatabaseCount('invoices', 0);
        $this->assertDatabaseCount('invoice_items', 0);
        $this->assertSame('2026-07-01', $subscription->refresh()->cycle_end_at->toDateString());
        $this->assertNull($period->refresh()->effective_to);
    }

    public function test_worker_retries_after_renewal_error_rolls_back_a_sealed_header_and_its_items(): void
    {
        $subscription = $this->subscription();
        $this->at('2026-07-04T00:00:00Z');
        config(['queue.default' => 'database', 'queue.connections.database.connection' => 'auth_test', 'queue.failed.database' => 'auth_test']);
        $injected = false;
        DB::connection()->beforeExecuting(function (string $sql) use (&$injected): void {
            if (! $injected && str_starts_with($sql, 'insert into "subscription_periods"')) {
                $injected = true;
                throw new RuntimeException('Simulated renewal failure.');
            }
        });

        GenerateInvoiceJob::dispatch($subscription->merchant_id, $subscription->id);
        $this->artisan('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0])->assertSuccessful();
        $this->assertTrue($injected);
        $this->assertDatabaseCount('invoices', 0);
        $this->assertDatabaseCount('invoice_items', 0);
        $this->assertDatabaseHas('jobs', ['attempts' => 1]);
        $this->assertSame('2026-07-01', $subscription->refresh()->cycle_end_at->toDateString());
        $this->assertNull($subscription->periods()->sole()->effective_to);

        $this->travel(61)->seconds();
        $this->artisan('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0])->assertSuccessful();
        $invoice = $subscription->invoices()->sole();
        $this->assertNotNull($invoice->finalized_at);
        $this->assertSame('2026-08-01', $subscription->refresh()->cycle_end_at->toDateString());

        GenerateInvoiceJob::dispatch($subscription->merchant_id, $subscription->id);
        $this->assertDatabaseCount('jobs', 1);
        $this->artisan('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0])->assertSuccessful();
        $this->assertSame($invoice->id, $subscription->invoices()->sole()->id);
        $this->assertSame(2, $subscription->periods()->count());
        $this->assertDatabaseCount('invoice_items', 1);
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 0);
    }

    public function test_finalized_financial_records_cannot_be_edited_deleted_or_extended(): void
    {
        $subscription = $this->subscription();
        $this->at('2026-07-04T00:00:00Z');
        $invoice = $this->generateJune($subscription);
        $item = $invoice->items()->sole();
        $insert = $item->getAttributes();
        unset($insert['id']);
        $replacement = $invoice->getAttributes();
        $replacement['finalized_at'] = null;
        $columns = implode(', ', array_keys($replacement));
        $bindings = implode(', ', array_fill(0, count($replacement), '?'));

        foreach ([
            fn () => DB::table('invoices')->where('id', $invoice->id)->update(['total_amount' => '1.00']),
            fn () => DB::table('invoices')->where('id', $invoice->id)->delete(),
            fn () => DB::table('invoice_items')->where('id', $item->id)->update(['total_amount' => '1.00']),
            fn () => DB::table('invoice_items')->where('id', $item->id)->delete(),
            fn () => DB::table('invoice_items')->insert($insert),
            fn () => DB::statement("insert or replace into invoices ({$columns}) values ({$bindings})", array_values($replacement)),
        ] as $write) {
            try {
                $write();
                $this->fail('A finalized financial record was modified.');
            } catch (QueryException $exception) {
                $this->assertMatchesRegularExpression('/immutable|cannot accept items/i', $exception->getMessage());
            }
        }

        $this->assertSame('100.00', $invoice->refresh()->total_amount);
        $this->assertSame('100.00', $item->refresh()->total_amount);
    }

    private function service(): InvoiceService
    {
        return app(InvoiceService::class);
    }

    private function subscription(string $start = '2026-06-01T00:00:00Z'): Subscription
    {
        $this->at($start);

        return UsageFixtures::create();
    }

    private function generateJune(Subscription $subscription): Invoice
    {
        return $this->service()->generate(
            $subscription->merchant_id, $subscription->id,
            CarbonImmutable::parse('2026-06-01', 'UTC'), CarbonImmutable::parse('2026-07-01', 'UTC'),
        );
    }

    private function at(string $date): void
    {
        $this->travelTo(CarbonImmutable::parse($date, 'UTC'));
    }

    private function event(Subscription $subscription, string $key, int $units, string $at, ?string $receivedAt = null): void
    {
        $this->at($receivedAt ?? $at);
        app(UsageIngestionService::class)->ingest(
            $subscription->merchant_id, $key, $subscription->customer_id, $units, CarbonImmutable::parse($at, 'UTC'),
        );
    }
}
