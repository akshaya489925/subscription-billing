<?php

namespace Tests\Feature;

use App\Enums\BillingCycle;
use App\Enums\InvoiceStatus;
use App\Enums\SubscriptionStatus;
use App\Models\DailyUsageSummary;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Merchant;
use App\Models\Subscription;
use App\Models\SubscriptionPeriod;
use App\Models\UsageEvent;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\TestCase;

class BillingDatabaseTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'billing_test',
            'database.connections.billing_test' => [
                'driver' => 'sqlite',
                'database' => ':memory:',
                'foreign_key_constraints' => true,
            ],
        ]);

        $this->artisan('migrate', ['--database' => 'billing_test'])->assertSuccessful();
    }

    public function test_billing_relationships_tenant_scopes_and_casts(): void
    {
        $subscription = $this->subscriptionFor($this->merchant('primary'));
        $other = $this->subscriptionFor($this->merchant('other'));
        $period = $this->periodFor($subscription);
        $event = $this->recordUsage($period);
        $invoice = $this->issueInvoice($subscription);
        $item = $this->invoiceItem($invoice, $period);

        $this->assertTrue($subscription->merchant->plans()->firstOrFail()->is($subscription->plan));
        $this->assertTrue($subscription->customer->subscriptions()->firstOrFail()->is($subscription));
        $this->assertTrue($subscription->periods()->firstOrFail()->is($period));
        $this->assertTrue($period->usageEvents()->firstOrFail()->is($event));
        $this->assertTrue($invoice->subscription->is($subscription));
        $this->assertTrue($invoice->items()->firstOrFail()->is($item));
        $this->assertTrue($item->subscriptionPeriod->is($period));
        $this->assertSame([$subscription->id], Subscription::forMerchant($subscription->merchant_id)->pluck('id')->all());
        $this->assertSame([$other->id], Subscription::forMerchant($other->merchant_id)->pluck('id')->all());
        $this->assertSame(BillingCycle::Monthly, $period->fresh()->billing_cycle);
        $this->assertSame('0.001250', $period->fresh()->overage_rate);
        $this->assertSame(InvoiceStatus::Issued, $invoice->fresh()->status);
        $this->assertSame('50.00', $invoice->fresh()->total_amount);
        $this->assertSame('123456', $event->fresh()->occurred_at->format('u'));
        $this->assertSame('2026-12-12', $event->fresh()->usage_date->toDateString());
        $this->assertSame('2026-12-12', $event->fresh()->getRawOriginal('usage_date'));
        $this->assertArrayNotHasKey('updated_at', $event->fresh()->getAttributes());
        $this->assertNotNull($event->fresh()->created_at);
    }

    public function test_subscription_rejects_a_plan_from_another_merchant(): void
    {
        $subscription = $this->subscriptionFor($this->merchant('primary'));
        $other = $this->subscriptionFor($this->merchant('other'));

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('FOREIGN KEY constraint failed');
        DB::table('subscriptions')->where('id', $subscription->id)->update(['plan_id' => $other->plan_id]);
    }

    public function test_subscription_rejects_a_customer_from_another_merchant(): void
    {
        $subscription = $this->subscriptionFor($this->merchant('primary'));
        $other = $this->merchant('other')->customers()->create([
            'name' => 'Other customer',
            'email' => 'other-customer@example.test',
        ]);

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('FOREIGN KEY constraint failed');
        DB::table('subscriptions')->where('id', $subscription->id)->update(['customer_id' => $other->id]);
    }

    public function test_subscription_period_rejects_a_plan_from_another_merchant(): void
    {
        $subscription = $this->subscriptionFor($this->merchant('primary'));
        $other = $this->subscriptionFor($this->merchant('other'));
        $period = $this->periodFor($subscription);

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('FOREIGN KEY constraint failed');
        DB::table('subscription_periods')->where('id', $period->id)->update(['plan_id' => $other->plan_id]);
    }

    public function test_usage_rejects_a_period_from_another_subscription_even_in_the_same_merchant(): void
    {
        $merchant = $this->merchant('primary');
        $subscription = $this->subscriptionFor($merchant);
        $other = $this->subscriptionFor($merchant, 'second');
        $event = $this->recordUsage($this->periodFor($subscription));
        $otherPeriod = $this->periodFor($other);

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('FOREIGN KEY constraint failed');
        DB::table('usage_events')->where('id', $event->id)->update(['subscription_period_id' => $otherPeriod->id]);
    }

    public function test_invoice_item_rejects_a_period_from_another_subscription(): void
    {
        $merchant = $this->merchant('primary');
        $subscription = $this->subscriptionFor($merchant);
        $other = $this->subscriptionFor($merchant, 'second');
        $invoice = $this->issueInvoice($subscription);
        $otherPeriod = $this->periodFor($other);

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('FOREIGN KEY constraint failed');
        $this->invoiceItem($invoice, $otherPeriod);
    }

    public function test_customer_can_retain_history_but_cannot_have_two_active_subscriptions(): void
    {
        $first = $this->subscriptionFor($this->merchant('primary'));
        $attributes = $first->only([
            'merchant_id', 'customer_id', 'plan_id', 'started_at', 'cycle_start_at', 'cycle_end_at',
        ]);
        $first->update(['status' => SubscriptionStatus::Cancelled]);
        $second = (new Subscription)->forceFill($attributes);
        $second->save();
        $this->assertSame(SubscriptionStatus::Active, $second->fresh()->status);
        $this->assertSame(2, $first->customer->subscriptions()->count());

        $this->expectException(UniqueConstraintViolationException::class);
        $first->update(['status' => SubscriptionStatus::Active]);
    }

    public function test_subscription_cannot_have_two_open_periods(): void
    {
        $subscription = $this->subscriptionFor($this->merchant('primary'));
        $this->periodFor($subscription);

        $this->expectException(UniqueConstraintViolationException::class);
        $this->periodFor($subscription, '2026-12-12 15:00:00.000000');
    }

    public function test_old_prices_survive_plan_edits_and_same_day_plan_changes(): void
    {
        $subscription = $this->subscriptionFor($this->merchant('primary'));
        $first = $this->periodFor($subscription);
        $boundary = '2026-12-12 15:00:00.000000';
        $first->update(['effective_to' => $boundary]);
        $subscription->plan->update(['base_price' => '120.00']);
        $second = $this->periodFor($subscription, $boundary);

        foreach ([$first, $second] as $period) {
            $summary = new DailyUsageSummary([
                'usage_date' => '2026-12-12',
                'total_units' => 5,
                'event_count' => 1,
            ]);
            $summary->forceFill($period->only(['merchant_id', 'subscription_id']) + [
                'customer_id' => $subscription->customer_id,
                'subscription_period_id' => $period->id,
            ])->save();
        }

        $this->assertSame('100.00', $first->fresh()->base_price);
        $this->assertSame('120.00', $second->fresh()->base_price);
        $this->assertSame(10, (int) $subscription->dailyUsageSummaries()->sum('total_units'));

        $this->expectException(LogicException::class);
        $first->update(['base_price' => '120.00']);
    }

    public function test_usage_event_keys_are_unique_per_merchant_and_case_sensitive(): void
    {
        $period = $this->periodFor($this->subscriptionFor($this->merchant('primary')));
        $otherPeriod = $this->periodFor($this->subscriptionFor($this->merchant('other')));
        $this->recordUsage($period);
        $this->recordUsage($period, 'EVENT-123');
        $this->recordUsage($otherPeriod);

        $this->expectException(UniqueConstraintViolationException::class);
        $this->recordUsage($period);
    }

    public function test_repeated_summary_upserts_replace_absolute_totals(): void
    {
        $subscription = $this->subscriptionFor($this->merchant('primary'));
        $period = $this->periodFor($subscription);
        $row = $subscription->only(['merchant_id', 'customer_id']) + [
            'subscription_id' => $subscription->id,
            'subscription_period_id' => $period->id,
            'usage_date' => '2026-12-12',
        ];

        foreach ([5, 9, 9] as $totalUnits) {
            DailyUsageSummary::upsert(
                [$row + ['total_units' => $totalUnits, 'event_count' => 1]],
                ['subscription_period_id', 'usage_date'],
                ['total_units', 'event_count'],
            );
        }

        $this->assertSame(1, $period->dailyUsageSummaries()->count());
        $this->assertSame(9, $period->dailyUsageSummaries()->firstOrFail()->total_units);
    }

    public function test_usage_events_cannot_be_updated_through_model_instances(): void
    {
        $event = $this->recordUsage($this->periodFor($this->subscriptionFor($this->merchant('primary'))));

        $this->expectException(LogicException::class);
        $event->update(['units' => 50]);
    }

    public function test_invoice_cycle_is_unique_even_if_the_retry_uses_a_new_invoice_number(): void
    {
        $subscription = $this->subscriptionFor($this->merchant('primary'));
        $this->issueInvoice($subscription);

        $this->expectException(UniqueConstraintViolationException::class);
        $this->issueInvoice($subscription, 'INV-002');
    }

    public function test_invoice_number_is_unique_within_a_merchant(): void
    {
        $merchant = $this->merchant('primary');
        $this->issueInvoice($this->subscriptionFor($merchant));
        $this->issueInvoice($this->subscriptionFor($this->merchant('other')));

        $this->expectException(UniqueConstraintViolationException::class);
        $this->issueInvoice($this->subscriptionFor($merchant, 'second'));
    }

    private function merchant(string $name): Merchant
    {
        return Merchant::create(['name' => $name, 'email' => "$name@example.test"]);
    }

    private function subscriptionFor(Merchant $merchant, string $customerName = 'first'): Subscription
    {
        $plan = $merchant->plans()->first() ?? $merchant->plans()->create([
            'name' => 'Standard',
            'base_price' => '100.00',
            'billing_cycle' => BillingCycle::Monthly,
            'included_units' => 1000,
            'overage_rate' => '0.001250',
        ]);
        $customer = $merchant->customers()->create(['name' => $customerName, 'email' => "$customerName@example.test"]);

        $subscription = new Subscription([
            'started_at' => '2026-12-01 00:00:00.000000',
            'cycle_start_at' => '2026-12-01 00:00:00.000000',
            'cycle_end_at' => '2027-01-01 00:00:00.000000',
        ]);
        $subscription->customer()->associate($customer);
        $subscription->plan()->associate($plan);
        $merchant->subscriptions()->save($subscription);

        return $subscription->refresh();
    }

    private function periodFor(Subscription $subscription, string $start = '2026-12-01 00:00:00.000000'): SubscriptionPeriod
    {
        $period = new SubscriptionPeriod($subscription->plan->only([
            'base_price', 'included_units', 'overage_rate', 'billing_cycle',
        ]) + [
            'plan_name' => $subscription->plan->name,
            'effective_from' => $start,
        ]);
        $period->merchant()->associate($subscription->merchant);
        $period->plan()->associate($subscription->plan);
        $subscription->periods()->save($period);

        return $period;
    }

    private function recordUsage(SubscriptionPeriod $period, string $eventId = 'event-123'): UsageEvent
    {
        $event = new UsageEvent([
            'event_id' => $eventId,
            'units' => 5,
            'occurred_at' => '2026-12-12 12:30:00.123456',
            'usage_date' => '2026-12-12',
        ]);
        $event->forceFill($period->only(['merchant_id', 'subscription_id']) + [
            'customer_id' => $period->subscription->customer_id,
        ]);
        $period->usageEvents()->save($event);

        return $event;
    }

    private function issueInvoice(Subscription $subscription, string $number = 'INV-001'): Invoice
    {
        $invoice = new Invoice($subscription->only(['cycle_start_at', 'cycle_end_at']) + [
            'invoice_number' => $number,
            'base_amount' => '50.00',
            'overage_amount' => '0.00',
            'total_amount' => '50.00',
            'total_units' => 5,
            'generated_at' => '2027-01-01 00:00:01.000000',
        ]);
        $invoice->forceFill($subscription->only(['merchant_id', 'customer_id']));
        $subscription->invoices()->save($invoice);

        return $invoice;
    }

    private function invoiceItem(Invoice $invoice, SubscriptionPeriod $period): InvoiceItem
    {
        $item = new InvoiceItem([
            'description' => $period->plan_name,
            'period_start_at' => $invoice->cycle_start_at,
            'period_end_at' => $invoice->cycle_end_at,
            'base_amount' => '50.00',
            'included_units' => '500.000000',
            'used_units' => 5,
            'overage_units' => '0.000000',
            'overage_rate' => $period->overage_rate,
            'overage_amount' => '0.00',
            'total_amount' => '50.00',
        ]);
        $item->subscription()->associate($invoice->subscription);
        $item->subscriptionPeriod()->associate($period);
        $invoice->items()->save($item);

        return $item;
    }
}
