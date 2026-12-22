<?php

namespace Tests\Support;

use App\Models\Merchant;
use App\Models\Subscription;
use App\Services\SubscriptionService;

final class UsageFixtures
{
    public static function create(): Subscription
    {
        $merchant = Merchant::factory()->create();
        $customer = $merchant->customers()->create(['name' => 'Billing Customer', 'email' => 'customer@example.test']);
        $plan = $merchant->plans()->create([
            'name' => 'Metered', 'billing_cycle' => 'monthly', 'base_price' => '100.00',
            'included_units' => 100, 'overage_rate' => '0.100000',
        ]);

        return app(SubscriptionService::class)->create($merchant->id, $customer->id, $plan->id);
    }
}
