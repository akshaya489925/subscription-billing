<?php

namespace Tests\Feature;

use App\Enums\SubscriptionStatus;
use App\Models\Customer;
use App\Models\Merchant;
use App\Models\Plan;
use App\Models\User;
use App\Services\SubscriptionService;
use Carbon\CarbonImmutable;
use Tests\Support\AuthDatabaseTestCase;

class SubscriptionManagementTest extends AuthDatabaseTestCase
{
    public function test_merchant_admin_can_create_search_view_change_and_cancel_with_confirmation(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-06-12 12:00:00', 'UTC'));
        [$merchant, $customer, $plan] = $this->catalog();
        $premium = $merchant->plans()->create([
            'name' => 'Premium', 'billing_cycle' => 'monthly', 'base_price' => '200.00',
            'included_units' => 100, 'overage_rate' => '0.100000',
        ]);
        $this->actingAs(User::factory()->merchantAdmin($merchant)->create());

        $this->get(route('merchants.subscriptions.create', $merchant))->assertOk()
            ->assertSeeText($customer->name)->assertSeeText('Standard');
        $this->post(route('merchants.subscriptions.store', $merchant), [
            'customer_id' => $customer->id, 'plan_id' => $plan->id,
        ])->assertSessionHas('success', 'Subscription created.');
        $subscription = $merchant->subscriptions()->sole();

        $this->get(route('merchants.subscriptions.index', ['merchant' => $merchant, 'q' => $customer->email, 'status' => 'active']))
            ->assertOk()->assertViewHas('subscriptions', fn ($rows) => $rows->total() === 1)
            ->assertSeeText('Standard');
        $this->get(route('merchants.subscriptions.show', [$merchant, $subscription]))
            ->assertOk()->assertSeeText('Pricing period history')->assertSeeText('Cycle end (UTC, exclusive)');
        $this->get(route('merchants.subscriptions.plan.edit', [$merchant, $subscription]))
            ->assertOk()->assertSeeText('Confirm plan change');

        $this->travelTo(CarbonImmutable::parse('2026-06-13 12:00:00', 'UTC'));
        $this->patch(route('merchants.subscriptions.plan.update', [$merchant, $subscription]), ['plan_id' => $premium->id])
            ->assertSessionHasErrors('confirmed');
        $this->patch(route('merchants.subscriptions.plan.update', [$merchant, $subscription]), ['plan_id' => $premium->id, 'confirmed' => 1])
            ->assertSessionHas('success', 'Plan changed immediately.');

        $this->travelTo(CarbonImmutable::parse('2026-06-14 12:00:00', 'UTC'));
        $this->patch(route('merchants.subscriptions.cancel', [$merchant, $subscription]))->assertSessionHasErrors('confirmed');
        $this->patch(route('merchants.subscriptions.cancel', [$merchant, $subscription]), ['confirmed' => 1])
            ->assertSessionHas('success', 'Subscription cancelled.');

        $this->get(route('merchants.subscriptions.index', ['merchant' => $merchant, 'q' => 'premium', 'status' => 'cancelled']))
            ->assertOk()->assertViewHas('subscriptions', fn ($rows) => $rows->total() === 1)
            ->assertSeeText('Cancelled');
        $this->assertSame(SubscriptionStatus::Cancelled, $subscription->refresh()->status);
    }

    public function test_store_and_change_reject_inactive_or_cross_tenant_selections(): void
    {
        [$own, $customer, $plan] = $this->catalog();
        [$other, $otherCustomer, $otherPlan] = $this->catalog();
        $inactive = $own->customers()->create(['name' => 'Inactive Customer', 'email' => 'inactive@example.test', 'status' => false]);
        $inactivePlan = $own->plans()->create([
            'name' => 'Inactive Plan', 'billing_cycle' => 'yearly', 'base_price' => '240.00',
            'included_units' => 100, 'overage_rate' => '0.100000', 'is_active' => false,
        ]);
        $this->actingAs(User::factory()->merchantAdmin($own)->create());

        $this->get(route('merchants.subscriptions.create', $own))->assertOk()->assertDontSeeText('Inactive Customer')
            ->assertDontSeeText('Inactive Plan')->assertDontSeeText($otherCustomer->email);
        $this->post(route('merchants.subscriptions.store', $own), [
            'customer_id' => $otherCustomer->id, 'plan_id' => $plan->id,
        ])->assertSessionHasErrors('customer_id');
        $this->post(route('merchants.subscriptions.store', $own), [
            'customer_id' => $inactive->id, 'plan_id' => $plan->id,
        ])->assertSessionHasErrors('customer_id');
        $this->post(route('merchants.subscriptions.store', $own), [
            'customer_id' => $customer->id, 'plan_id' => $otherPlan->id,
        ])->assertSessionHasErrors('plan_id');
        $this->post(route('merchants.subscriptions.store', $own), [
            'customer_id' => $customer->id, 'plan_id' => $inactivePlan->id,
        ])->assertSessionHasErrors('plan_id');
        $this->post(route('merchants.subscriptions.store', $other), [
            'customer_id' => $otherCustomer->id, 'plan_id' => $otherPlan->id,
        ])->assertForbidden();

        $this->assertDatabaseCount('subscriptions', 0);
        $subscription = app(SubscriptionService::class)->create($own->id, $customer->id, $plan->id);
        $this->patch(route('merchants.subscriptions.plan.update', [$own, $subscription]), [
            'plan_id' => $otherPlan->id, 'confirmed' => 1,
        ])->assertSessionHasErrors('plan_id');
        $this->patch(route('merchants.subscriptions.plan.update', [$own, $subscription]), [
            'plan_id' => $inactivePlan->id, 'confirmed' => 1,
        ])->assertSessionHasErrors('plan_id');
        $this->assertSame(1, $subscription->periods()->count());
    }

    public function test_subscription_paths_reject_foreign_merchants_and_mismatched_parents(): void
    {
        [$own] = $this->catalog();
        [$other, $customer, $plan] = $this->catalog();
        $outside = app(SubscriptionService::class)->create($other->id, $customer->id, $plan->id);
        $this->actingAs(User::factory()->merchantAdmin($own)->create());

        $this->get(route('merchants.subscriptions.index', $other))->assertForbidden();
        $this->get(route('merchants.subscriptions.show', [$other, $outside]))->assertForbidden();
        $this->get(route('merchants.subscriptions.show', [$own, $outside]))->assertNotFound();
        $this->patch(route('merchants.subscriptions.cancel', [$own, $outside]), ['confirmed' => 1])->assertNotFound();
        $this->actingAs(User::factory()->superAdmin()->create())
            ->get(route('merchants.subscriptions.show', [$own, $outside]))->assertNotFound();
        $this->get(route('merchants.subscriptions.show', [$other, $outside]))->assertOk();
        $this->assertSame(SubscriptionStatus::Active, $outside->refresh()->status);
    }

    public function test_subscription_filter_pagination_keeps_the_selected_merchant_and_query(): void
    {
        [$own, $customer, $plan] = $this->catalog();
        [$other, $otherCustomer, $otherPlan] = $this->catalog();
        $service = app(SubscriptionService::class);
        $service->create($other->id, $otherCustomer->id, $otherPlan->id);
        $service->create($own->id, $customer->id, $plan->id);

        for ($number = 1; $number <= 15; $number++) {
            $next = $own->customers()->create(['name' => 'Customer '.$number, 'email' => "customer{$number}@example.test"]);
            $service->create($own->id, $next->id, $plan->id);
        }

        $this->actingAs(User::factory()->merchantAdmin($own)->create());
        $this->get(route('merchants.subscriptions.index', ['merchant' => $own, 'q' => 'standard', 'status' => 'active']))
            ->assertOk()->assertViewHas('subscriptions', fn ($rows) => $rows->total() === 16 && $rows->count() === 15)
            ->assertSee('q=standard&amp;status=active&amp;page=2', false);
        $this->get(route('merchants.subscriptions.index', ['merchant' => $own, 'q' => 'standard', 'status' => 'active', 'page' => 2]))
            ->assertOk()->assertViewHas('subscriptions', fn ($rows) => $rows->count() === 1 && $rows->first()->merchant_id === $own->id);
    }

    /** @return array{Merchant, Customer, Plan} */
    private function catalog(): array
    {
        $merchant = Merchant::factory()->create();
        $customer = $merchant->customers()->create(['name' => $merchant->name.' Customer', 'email' => $merchant->email]);
        $plan = $merchant->plans()->create([
            'name' => 'Standard',
            'billing_cycle' => 'monthly',
            'base_price' => '100.00',
            'included_units' => 100,
            'overage_rate' => '0.200000',
        ]);

        return [$merchant, $customer, $plan];
    }
}
