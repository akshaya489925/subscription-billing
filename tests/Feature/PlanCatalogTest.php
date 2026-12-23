<?php

namespace Tests\Feature;

use App\Models\Merchant;
use App\Models\Plan;
use App\Services\PlanCatalog;
use App\Services\SubscriptionService;
use Illuminate\Support\Facades\Cache;
use Tests\Support\AuthDatabaseTestCase;

class PlanCatalogTest extends AuthDatabaseTestCase
{
    public function test_catalog_caches_pricing_per_merchant_for_the_configured_ttl(): void
    {
        config(['cache.plan_ttl' => 30]);
        $merchant = Merchant::factory()->create();
        $other = Merchant::factory()->create();
        $plan = $this->plan($merchant);
        $foreign = $this->plan($other);
        $catalog = app(PlanCatalog::class);

        $this->assertSame([$plan->id], $catalog->activePlans($merchant)->modelKeys());
        $this->assertSame([$foreign->id], $catalog->activePlans($other)->modelKeys());

        // Simulate an out-of-band database write that bypasses Eloquent events.
        Plan::whereKey($plan->id)->update(['base_price' => '200.00']);
        Plan::whereKey($foreign->id)->update(['base_price' => '300.00']);
        $this->assertSame('100.00', $catalog->activePlans($merchant)->sole()->base_price);

        $plan->update(['included_units' => 50]);
        $this->assertSame('200.00', $catalog->activePlans($merchant)->sole()->base_price);
        $this->assertSame('100.00', $catalog->activePlans($other)->sole()->base_price);

        $this->travel(31)->seconds();
        $this->assertSame('300.00', $catalog->activePlans($other)->sole()->base_price);
    }

    public function test_catalog_is_invalidated_only_after_the_outer_transaction_commits(): void
    {
        $merchant = Merchant::factory()->create();
        $catalog = app(PlanCatalog::class);
        $key = "merchant:{$merchant->id}:plans:active";
        $connection = $merchant->getConnection();
        $this->assertEmpty($catalog->activePlans($merchant));

        $connection->beginTransaction();
        $plan = $connection->transaction(fn () => $this->plan($merchant));
        $this->assertEmpty(Cache::get($key));
        $this->assertSame([$plan->id], $catalog->activePlans($merchant)->modelKeys());
        $this->assertEmpty(Cache::get($key));
        $connection->commit();

        $this->assertFalse(Cache::has($key));
        $this->assertSame([$plan->id], $catalog->activePlans($merchant)->modelKeys());
        $connection->beginTransaction();
        $plan->update(['is_active' => false]);
        $this->assertEmpty($catalog->activePlans($merchant));
        $connection->rollBack();
        $this->assertTrue(Cache::has($key));
        $this->assertSame([$plan->id], $catalog->activePlans($merchant)->modelKeys());

        $plan->refresh()->update(['is_active' => false]);
        $this->assertEmpty($catalog->activePlans($merchant));
        $plan->update(['is_active' => true]);
        $this->assertSame([$plan->id], $catalog->activePlans($merchant)->modelKeys());
    }

    public function test_new_subscriptions_and_plan_changes_use_database_prices_and_preserve_snapshots(): void
    {
        $this->travelTo(now()->startOfMonth()->addDay());
        $merchant = Merchant::factory()->create();
        $customer = $merchant->customers()->create(['name' => 'Customer', 'email' => 'customer@example.test']);
        $starter = $this->plan($merchant);
        $premium = $this->plan($merchant, 'Premium');
        $catalog = app(PlanCatalog::class);
        $catalog->activePlans($merchant);

        Plan::whereKey($starter->id)->update(['base_price' => '125.00']);
        Plan::whereKey($premium->id)->update(['base_price' => '250.00']);
        $this->assertSame(['100.00', '100.00'], $catalog->activePlans($merchant)->pluck('base_price')->all());

        $service = app(SubscriptionService::class);
        $subscription = $service->create($merchant->id, $customer->id, $starter->id);
        $this->travel(1)->seconds();
        $service->changePlan($merchant->id, $subscription, $premium->id);

        $this->assertSame(
            ['125.00', '250.00'],
            $subscription->periods()->orderBy('effective_from')->pluck('base_price')->all(),
        );
    }

    private function plan(Merchant $merchant, string $name = 'Starter'): Plan
    {
        return $merchant->plans()->create([
            'name' => $name,
            'billing_cycle' => 'monthly',
            'base_price' => '100.00',
            'included_units' => 100,
            'overage_rate' => '0.200000',
        ]);
    }
}
