<?php

namespace Tests\Feature;

use App\Enums\BillingCycle;
use App\Models\Merchant;
use App\Models\Subscription;
use App\Models\User;
use Tests\Support\AuthDatabaseTestCase;

class PlanManagementTest extends AuthDatabaseTestCase
{
    public function test_merchant_admin_can_manage_plans_and_price_changes_preserve_snapshots(): void
    {
        $merchant = Merchant::factory()->create();
        $other = Merchant::factory()->create();
        $this->actingAs(User::factory()->merchantAdmin($merchant)->create());
        $this->get(route('merchants.plans.create', $merchant))->assertOk()->assertSeeText('New plan');

        $this->post(route('merchants.plans.store', $merchant), $this->details() + [
            'merchant_id' => $other->id,
            'is_active' => false,
        ])->assertSessionHas('success', 'Plan created.');
        $plan = $merchant->plans()->sole();
        $this->assertTrue($plan->is_active);
        $this->assertSame('499.95', $plan->base_price);
        $this->assertSame('0.015678', $plan->overage_rate);
        $this->assertSame(BillingCycle::Monthly, $plan->billing_cycle);
        $this->assertSame(1000, $plan->included_units);
        $this->assertSame(0, $other->plans()->count());
        $this->get(route('merchants.plans.index', $merchant))->assertOk()->assertSeeText('Starter');
        $this->get(route('merchants.plans.show', [$merchant, $plan]))->assertOk()->assertSeeText('INR 0.015678');
        $this->get(route('merchants.plans.edit', [$merchant, $plan]))->assertOk()->assertSeeText('saved prices');

        $customer = $merchant->customers()->create(['name' => 'Sample Customer', 'email' => 'sample@example.test']);
        $subscription = (new Subscription)->forceFill([
            'customer_id' => $customer->id,
            'plan_id' => $plan->id,
            'started_at' => '2026-12-01 00:00:00',
            'cycle_start_at' => '2026-12-01 00:00:00',
            'cycle_end_at' => '2027-01-01 00:00:00',
        ]);
        $merchant->subscriptions()->save($subscription);
        $period = $subscription->periods()->make([
            'plan_name' => $plan->name,
            'base_price' => $plan->base_price,
            'included_units' => $plan->included_units,
            'overage_rate' => $plan->overage_rate,
            'billing_cycle' => $plan->billing_cycle,
            'effective_from' => '2026-12-01 00:00:00',
        ]);
        $period->merchant()->associate($merchant);
        $period->plan()->associate($plan);
        $period->save();
        $merchant->customers()->create(['name' => 'New Customer', 'email' => 'new@example.test']);
        $createSubscription = route('merchants.subscriptions.create', $merchant);
        $this->get($createSubscription)->assertOk()->assertSeeText('INR 499.95');

        $this->put(route('merchants.plans.update', [$merchant, $plan]), $this->details([
            'base_price' => '650.00',
            'included_units' => '2500',
            'billing_cycle' => 'yearly',
            'overage_rate' => '0.123456',
        ]))->assertRedirectToRoute('merchants.plans.show', [$merchant, $plan]);
        $this->assertSame('650.00', $plan->refresh()->base_price);
        $this->assertSame(BillingCycle::Yearly, $plan->billing_cycle);
        $this->assertSame('499.95', $period->refresh()->base_price);
        $this->assertSame(1000, $period->included_units);
        $this->assertSame(BillingCycle::Monthly, $period->billing_cycle);
        $this->assertSame('0.015678', $period->overage_rate);
        $this->get($createSubscription)->assertOk()->assertSeeText('INR 650.00')->assertDontSeeText('INR 499.95');

        $this->patch(route('merchants.plans.status', [$merchant, $plan]), ['active' => '0'])
            ->assertSessionHas('success', 'Plan deactivated.');
        $this->assertFalse($plan->refresh()->is_active);
        $this->assertTrue($subscription->periods()->whereKey($period->id)->exists());
        $this->patch(route('merchants.plans.status', [$merchant, $plan]), ['active' => '1'])
            ->assertSessionHas('success', 'Plan activated.');
        $this->assertTrue($plan->refresh()->is_active);
        $this->delete(route('merchants.plans.show', [$merchant, $plan]))->assertMethodNotAllowed();
    }

    public function test_validation_checks_plan_uniqueness_per_merchant_and_numeric_limits(): void
    {
        $own = Merchant::factory()->create();
        $other = Merchant::factory()->create();
        $this->actingAs(User::factory()->merchantAdmin($own)->create());
        $own->plans()->create($this->details());

        $this->fromRoute('merchants.plans.create', $own)
            ->post(route('merchants.plans.store', $own), $this->details([
                'base_price' => '10000000000.00',
                'billing_cycle' => 'weekly',
                'included_units' => '-1',
                'overage_rate' => '0.0000001',
            ]))->assertSessionHasErrors(['name', 'base_price', 'billing_cycle', 'included_units', 'overage_rate']);
        $this->actingAs(User::factory()->merchantAdmin($other)->create());
        $this->post(route('merchants.plans.store', $other), $this->details())->assertSessionHasNoErrors();
        $this->assertDatabaseCount('plans', 2);
    }

    public function test_plan_access_requires_both_the_authorized_merchant_and_scoped_child(): void
    {
        $own = Merchant::factory()->create();
        $other = Merchant::factory()->create();
        $outside = $other->plans()->create($this->details(['name' => 'Foreign Plan']));
        $this->actingAs(User::factory()->merchantAdmin($own)->create());

        $this->get(route('merchants.plans.index', $other))->assertForbidden();
        $this->get(route('merchants.plans.show', [$other, $outside]))->assertForbidden();
        $this->get(route('merchants.plans.show', [$other, $outside->id + 1]))->assertForbidden();
        $this->post(route('merchants.plans.store', $other), $this->details())->assertForbidden();
        $this->get(route('merchants.plans.edit', [$own, $outside]))->assertNotFound();
        $this->put(route('merchants.plans.update', [$own, $outside]), $this->details())->assertNotFound();
        $this->patch(route('merchants.plans.status', [$own, $outside]), ['active' => '0'])->assertNotFound();

        $this->actingAs(User::factory()->superAdmin()->create())
            ->get(route('merchants.plans.show', [$own, $outside]))->assertNotFound();
        $this->get(route('merchants.plans.show', [$other, $outside]))->assertOk();
        $this->assertTrue($outside->refresh()->is_active);
    }

    public function test_plan_list_search_and_status_filters_remain_in_the_selected_merchant(): void
    {
        $own = Merchant::factory()->create();
        $other = Merchant::factory()->create();
        $own->plans()->create($this->details(['name' => 'Starter_100%', 'is_active' => false]));
        $own->plans()->create($this->details(['name' => 'StarterX100Y', 'is_active' => false]));
        $own->plans()->create($this->details(['name' => 'Other Active']));
        $other->plans()->create($this->details(['name' => 'Starter_100%', 'is_active' => false]));
        $this->actingAs(User::factory()->merchantAdmin($own)->create());

        $this->get(route('merchants.plans.index', ['merchant' => $own, 'q' => '_100%', 'status' => 'inactive']))
            ->assertOk()
            ->assertViewHas('plans', fn ($plans) => $plans->total() === 1 && $plans->first()->merchant_id === $own->id)
            ->assertSeeText('Starter_100%')->assertDontSeeText('StarterX100Y')->assertDontSeeText('Other Active');
    }

    private function details(array $overrides = []): array
    {
        return $overrides + [
            'name' => 'Starter',
            'billing_cycle' => 'monthly',
            'base_price' => '499.95',
            'included_units' => '1000',
            'overage_rate' => '0.015678',
        ];
    }
}
