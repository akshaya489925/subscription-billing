<?php

namespace Tests\Feature;

use App\Enums\BillingCycle;
use App\Enums\PlanChangeStatus;
use App\Enums\SubscriptionStatus;
use App\Models\Customer;
use App\Models\Merchant;
use App\Models\Plan;
use App\Services\InvoiceService;
use App\Services\SubscriptionService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\Support\AuthDatabaseTestCase;

class SubscriptionServiceTest extends AuthDatabaseTestCase
{
    public function test_monthly_and_yearly_creation_use_utc_calendar_bounds(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-03-18 11:26:43.123456', 'UTC'));
        [$merchant, $customer, $monthly] = $this->catalog();
        $yearly = $this->plan($merchant, 'Annual', '950.00', BillingCycle::Yearly);
        $second = $merchant->customers()->create(['name' => 'Second', 'email' => 'second@example.test']);

        $month = $this->service()->create($merchant->id, $customer->id, $monthly->id);
        $year = $this->service()->create($merchant->id, $second->id, $yearly->id);

        $this->assertSame('2026-03-01 00:00:00', $month->cycle_start_at->toDateTimeString());
        $this->assertSame('2026-04-01 00:00:00', $month->cycle_end_at->toDateTimeString());
        $this->assertSame('2026-01-01 00:00:00', $year->cycle_start_at->toDateTimeString());
        $this->assertSame('2027-01-01 00:00:00', $year->cycle_end_at->toDateTimeString());

        foreach ([$month, $year] as $subscription) {
            $period = $subscription->periods()->sole();
            $this->assertSame('2026-03-18 11:26:43.123456', $period->effective_from->format('Y-m-d H:i:s.u'));
            $this->assertTrue($subscription->started_at->eq($period->effective_from));
            $this->assertTrue($subscription->cycle_start_at->eq($period->cycle_start_at));
            $this->assertTrue($subscription->cycle_end_at->eq($period->cycle_end_at));
            $this->assertNull($period->effective_to);
        }
    }

    public function test_second_active_subscription_for_same_customer_is_rejected(): void
    {
        [$merchant, $customer, $plan] = $this->catalog();
        $this->service()->create($merchant->id, $customer->id, $plan->id);

        try {
            $this->service()->create($merchant->id, $customer->id, $plan->id);
            $this->fail('A duplicate subscription was accepted.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('customer_id', $exception->errors());
        }

        $this->assertDatabaseCount('subscriptions', 1);
        $this->assertDatabaseCount('subscription_periods', 1);
    }

    public function test_multiple_same_frequency_changes_close_adjacent_periods_and_keep_old_pricing(): void
    {
        $this->freezeAt('2026-07-12 12:00:00.100001');
        [$merchant, $customer, $basic] = $this->catalog();
        $premium = $this->plan($merchant, 'Premium', '240.00');
        $subscription = $this->service()->create($merchant->id, $customer->id, $basic->id);
        $basic->update(['base_price' => '105.00', 'included_units' => 700, 'overage_rate' => '0.400000']);

        $this->freezeAt('2026-07-12 12:00:00.100002');
        $this->assertNull($this->service()->changePlan($merchant->id, $subscription, $premium->id));
        $premium->update(['base_price' => '275.00']);
        $this->freezeAt('2026-07-12 12:00:00.100003');
        $this->assertNull($this->service()->changePlan($merchant->id, $subscription, $basic->id));

        $periods = $subscription->periods()->orderBy('effective_from')->get();
        $this->assertCount(3, $periods);
        $this->assertSame([$basic->id, $premium->id, $basic->id], $periods->pluck('plan_id')->all());
        $this->assertSame(['100.00', '240.00', '105.00'], $periods->pluck('base_price')->all());
        $this->assertSame([100, 100, 700], $periods->pluck('included_units')->all());
        $this->assertSame(['0.200000', '0.200000', '0.400000'], $periods->pluck('overage_rate')->all());
        $this->assertTrue($periods[0]->effective_to->eq($periods[1]->effective_from));
        $this->assertTrue($periods[1]->effective_to->eq($periods[2]->effective_from));
        $this->assertNull($periods[2]->effective_to);
        $this->assertSame('2026-07-01 00:00:00', $subscription->refresh()->cycle_start_at->toDateTimeString());
        $this->assertSame('2026-08-01 00:00:00', $subscription->cycle_end_at->toDateTimeString());
    }

    public function test_overlapping_period_conflict_rolls_back_plan_change(): void
    {
        $this->freezeAt('2026-07-12 12:00:00.000000');
        [$merchant, $customer, $basic] = $this->catalog();
        $premium = $this->plan($merchant, 'Premium', '200.00');
        $subscription = $this->service()->create($merchant->id, $customer->id, $basic->id);

        $conflict = $subscription->periods()->make([
            'plan_name' => $premium->name,
            'base_price' => $premium->base_price,
            'included_units' => $premium->included_units,
            'overage_rate' => $premium->overage_rate,
            'billing_cycle' => $premium->billing_cycle,
            'effective_from' => '2026-07-16 00:00:00.000000',
            'effective_to' => '2026-07-17 00:00:00.000000',
        ]);
        $conflict->forceFill(['merchant_id' => $merchant->id]);
        $conflict->plan()->associate($premium);
        $conflict->save();

        $this->freezeAt('2026-07-15 00:00:00.000000');
        try {
            $this->service()->changePlan($merchant->id, $subscription, $premium->id);
            $this->fail('An overlapping period was accepted.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('overlaps', $exception->getMessage());
        }

        $this->assertSame($basic->id, $subscription->refresh()->plan_id);
        $open = $subscription->periods()->whereNull('effective_to')->sole();
        $this->assertSame($basic->id, $open->plan_id);
        $this->assertDatabaseCount('subscription_periods', 2);
    }

    public function test_changes_at_the_same_instant_cannot_create_zero_length_periods(): void
    {
        $this->freezeAt('2026-07-12 12:00:00.100001');
        [$merchant, $customer, $basic] = $this->catalog();
        $premium = $this->plan($merchant, 'Premium', '200.00');
        $subscription = $this->service()->create($merchant->id, $customer->id, $basic->id);

        $this->freezeAt('2026-07-12 12:00:00.100002');
        $this->service()->changePlan($merchant->id, $subscription, $premium->id);
        try {
            $this->service()->changePlan($merchant->id, $subscription, $basic->id);
            $this->fail('A zero-length pricing period was accepted.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('subscription', $exception->errors());
        }

        $this->assertSame($premium->id, $subscription->refresh()->plan_id);
        $this->assertSame(2, $subscription->periods()->count());
        $this->assertSame($premium->id, $subscription->periods()->whereNull('effective_to')->sole()->plan_id);
    }

    public function test_frequency_change_applies_at_boundary_once_and_creates_a_short_transition_cycle(): void
    {
        $this->freezeAt('2026-02-18 10:00:00.000000');
        [$merchant, $customer, $monthly] = $this->catalog();
        $yearly = $this->plan($merchant, 'Annual', '950.00', BillingCycle::Yearly);
        $subscription = $this->service()->create($merchant->id, $customer->id, $monthly->id);
        $change = $this->service()->changePlan($merchant->id, $subscription, $yearly->id);

        $this->assertSame(PlanChangeStatus::Scheduled, $change->status);
        $this->assertSame('2026-03-01 00:00:00', $change->effective_at->toDateTimeString());
        $this->assertSame($monthly->id, $subscription->refresh()->plan_id);
        $this->assertSame(1, $subscription->periods()->count());
        $yearly->update(['base_price' => '975.00']);

        $this->freezeAt('2026-02-28 23:59:59.999999');
        $this->assertSame(0, app(InvoiceService::class)->generateDue($merchant->id, $subscription->id));
        $this->assertSame(PlanChangeStatus::Scheduled, $change->refresh()->status);

        $this->freezeAt('2026-03-01 00:00:00.000000');
        $this->assertFalse($this->service()->rollOver($merchant->id, $subscription, now('UTC')->toImmutable()));
        $this->freezeAt('2026-03-04 00:00:00.000000');
        $this->assertSame(1, app(InvoiceService::class)->generateDue($merchant->id, $subscription->id));
        $this->assertSame(0, app(InvoiceService::class)->generateDue($merchant->id, $subscription->id));
        $this->assertSame(PlanChangeStatus::Applied, $change->refresh()->status);
        $this->assertNull($subscription->pendingPlanChange()->first());

        $subscription->refresh();
        $this->assertSame($yearly->id, $subscription->plan_id);
        $this->assertSame('2026-03-01 00:00:00', $subscription->cycle_start_at->toDateTimeString());
        $this->assertSame('2027-01-01 00:00:00', $subscription->cycle_end_at->toDateTimeString());
        [$old, $current] = $subscription->periods()->orderBy('effective_from')->get()->all();
        $this->assertTrue($old->effective_to->eq($current->effective_from));
        $this->assertTrue($old->cycle_end_at->eq($current->cycle_start_at));
        $this->assertSame('975.00', $current->base_price);
        $this->assertSame(BillingCycle::Yearly, $current->billing_cycle);
        $this->assertTrue($current->cycle_end_at->eq($subscription->cycle_end_at));
    }

    public function test_yearly_to_monthly_changes_apply_at_january_boundary_even_when_run_late(): void
    {
        $this->freezeAt('2026-10-15 08:00:00.000000');
        [$merchant, $customer, $monthly] = $this->catalog();
        $yearly = $this->plan($merchant, 'Yearly', '950.00', BillingCycle::Yearly);
        $subscription = $this->service()->create($merchant->id, $customer->id, $yearly->id);
        $change = $this->service()->changePlan($merchant->id, $subscription, $monthly->id);
        $this->assertSame('2027-01-01 00:00:00', $change->effective_at->toDateTimeString());

        $this->freezeAt('2027-02-04 08:00:00.000000');
        $this->assertSame(2, app(InvoiceService::class)->generateDue($merchant->id, $subscription->id));
        $periods = $subscription->periods()->orderBy('effective_from')->get();

        $this->assertCount(3, $periods);
        $this->assertSame('2027-01-01 00:00:00', $periods[1]->effective_from->toDateTimeString());
        $this->assertSame('2027-02-01 00:00:00', $periods[2]->effective_from->toDateTimeString());
        $this->assertTrue($periods[1]->effective_to->eq($periods[2]->effective_from));
        $this->assertSame('2027-03-01 00:00:00', $subscription->refresh()->cycle_end_at->toDateTimeString());
    }

    public function test_renewal_skips_inactive_scheduled_plan_and_records_a_new_current_price(): void
    {
        $this->freezeAt('2026-06-10 12:00:00.000000');
        [$merchant, $customer, $monthly] = $this->catalog();
        $yearly = $this->plan($merchant, 'Annual', '950.00', BillingCycle::Yearly);
        $subscription = $this->service()->create($merchant->id, $customer->id, $monthly->id);
        $change = $this->service()->changePlan($merchant->id, $subscription, $yearly->id);
        $yearly->update(['is_active' => false]);
        $monthly->update(['base_price' => '125.00']);

        $this->freezeAt('2026-07-04 00:00:00.000000');
        $this->assertSame(1, app(InvoiceService::class)->generateDue($merchant->id, $subscription->id));
        $this->assertSame(PlanChangeStatus::Skipped, $change->refresh()->status);
        $this->assertSame($monthly->id, $subscription->refresh()->plan_id);
        $this->assertSame('125.00', $subscription->periods()->whereNull('effective_to')->sole()->base_price);
        $this->assertSame('100.00', $subscription->periods()->orderBy('effective_from')->firstOrFail()->base_price);

        $customer->update(['status' => false]);
        $this->freezeAt('2026-08-04 00:00:00.000000');
        $this->assertSame(1, app(InvoiceService::class)->generateDue($merchant->id, $subscription->id));
        $this->assertSame(SubscriptionStatus::Expired, $subscription->refresh()->status);
        $this->assertFalse($subscription->periods()->whereNull('effective_to')->exists());
    }

    public function test_cancellation_at_boundary_retains_usage_and_discards_pending_change(): void
    {
        $this->freezeAt('2026-06-10 12:00:00.000000');
        [$merchant, $customer, $monthly] = $this->catalog();
        $yearly = $this->plan($merchant, 'Annual', '950.00', BillingCycle::Yearly);
        $subscription = $this->service()->create($merchant->id, $customer->id, $monthly->id);
        $change = $this->service()->changePlan($merchant->id, $subscription, $yearly->id);
        $period = $subscription->periods()->sole();
        DB::table('usage_events')->insert([
            'merchant_id' => $merchant->id, 'customer_id' => $customer->id,
            'subscription_id' => $subscription->id, 'subscription_period_id' => $period->id,
            'event_id' => 'preserved-event', 'units' => 2, 'usage_date' => '2026-06-10',
            'occurred_at' => '2026-06-10 12:01:00.000000', 'created_at' => '2026-06-10 12:01:00.000000',
        ]);

        $this->freezeAt('2026-07-01 00:00:00.000000');
        $cancelled = $this->service()->cancel($merchant->id, $subscription);
        $this->assertSame(SubscriptionStatus::Cancelled, $cancelled->status);
        $this->assertTrue($cancelled->cancelled_at->eq($period->refresh()->effective_to));
        $this->assertSame(PlanChangeStatus::Cancelled, $change->refresh()->status);
        $this->assertSame(0, app(InvoiceService::class)->generateDue($merchant->id, $subscription->id));
        $this->assertSame(1, $subscription->periods()->count());
        $this->assertDatabaseHas('usage_events', ['subscription_period_id' => $period->id, 'event_id' => 'preserved-event']);

        $replacement = $this->service()->create($merchant->id, $customer->id, $monthly->id);
        $this->assertNotSame($cancelled->id, $replacement->id);
        $this->assertSame(SubscriptionStatus::Active, $replacement->status);
    }

    public function test_changing_same_frequency_supersedes_an_outstanding_frequency_change(): void
    {
        $this->freezeAt('2026-04-11 10:00:00.000000');
        [$merchant, $customer, $monthly] = $this->catalog();
        $yearly = $this->plan($merchant, 'Annual', '950.00', BillingCycle::Yearly);
        $premium = $this->plan($merchant, 'Premium', '150.00');
        $subscription = $this->service()->create($merchant->id, $customer->id, $monthly->id);
        $first = $this->service()->changePlan($merchant->id, $subscription, $yearly->id);
        $retry = $this->service()->changePlan($merchant->id, $subscription, $yearly->id);
        $this->assertSame($first->id, $retry->id);

        $this->freezeAt('2026-04-20 00:00:00.000000');
        $this->service()->changePlan($merchant->id, $subscription, $premium->id);
        $this->assertSame(PlanChangeStatus::Superseded, $first->refresh()->status);
        $this->assertNull($subscription->pendingPlanChange()->first());
        $this->assertSame($premium->id, $subscription->refresh()->plan_id);
    }

    private function freezeAt(string $utc): void
    {
        $this->travelTo(CarbonImmutable::parse($utc, 'UTC'));
    }

    private function service(): SubscriptionService
    {
        return app(SubscriptionService::class);
    }

    /** @return array{Merchant, Customer, Plan} */
    private function catalog(): array
    {
        $merchant = Merchant::factory()->create();
        $customer = $merchant->customers()->create(['name' => 'Aster Customer', 'email' => 'aster@example.test']);

        return [$merchant, $customer, $this->plan($merchant, 'Standard', '100.00')];
    }

    private function plan(Merchant $merchant, string $name, string $price, BillingCycle $cycle = BillingCycle::Monthly): Plan
    {
        return $merchant->plans()->create([
            'name' => $name,
            'base_price' => $price,
            'billing_cycle' => $cycle,
            'included_units' => 100,
            'overage_rate' => '0.200000',
        ]);
    }
}
