<?php

namespace Tests\Feature;

use App\Enums\BillingCycle;
use App\Models\Customer;
use App\Models\DailyUsageSummary;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Merchant;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\SubscriptionPeriod;
use App\Models\UsageEvent;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Tests\Support\AuthDatabaseTestCase;

class TenantAuthorizationTest extends AuthDatabaseTestCase
{
    public function test_merchant_admin_can_only_open_their_own_workspace(): void
    {
        $own = Merchant::factory()->create();
        $other = Merchant::factory()->create();
        $admin = User::factory()->merchantAdmin($own)->create();

        $this->actingAs($admin)->get(route('merchants.workspace', ['merchant' => $own, 'merchant_id' => $other->id]))
            ->assertOk()->assertSeeText($own->name)->assertDontSeeText($other->name);
        $this->get(route('merchants.workspace', ['merchant' => $other, 'merchant_id' => $own->id]))
            ->assertForbidden();
        $this->get(route('admin.home'))->assertForbidden();
    }

    public function test_super_admin_can_access_the_admin_area_and_select_an_active_merchant(): void
    {
        $merchant = Merchant::factory()->create();
        $inactive = Merchant::factory()->create(['status' => false]);
        $admin = User::factory()->superAdmin()->create();

        $this->actingAs($admin)->get(route('admin.home'))->assertOk();
        $this->get(route('merchants.workspace', $merchant))->assertOk()->assertSeeText($merchant->name);
        $this->get(route('merchants.workspace', $inactive))->assertForbidden();
        $this->assertTrue(Gate::forUser($admin)->allows('changeStatus', $inactive));
    }

    public function test_inactive_merchant_blocks_existing_web_sessions(): void
    {
        $merchant = Merchant::factory()->create(['status' => false]);
        $admin = User::factory()->merchantAdmin($merchant)->create();

        $this->actingAs($admin)->get(route('dashboard'))->assertForbidden();
        $this->get(route('merchants.workspace', $merchant))->assertForbidden();
    }

    public function test_policy_checks_tenant_and_both_nested_parents(): void
    {
        $own = Merchant::factory()->create();
        $other = Merchant::factory()->create();
        $admin = User::factory()->merchantAdmin($own)->create();
        $superAdmin = User::factory()->superAdmin()->create();

        $ownPlan = $this->plan($own);
        $otherPlan = $this->plan($other);
        $ownSubscription = (new Subscription)->forceFill(['id' => 10, 'merchant_id' => $own->id]);
        $differentSubscription = (new Subscription)->forceFill(['id' => 11, 'merchant_id' => $own->id]);
        $ownPeriod = (new SubscriptionPeriod)->forceFill(['subscription_id' => 10, 'merchant_id' => $own->id]);

        $this->assertTrue(Gate::forUser($admin)->allows('viewAny', [Plan::class, $own]));
        $this->assertFalse(Gate::forUser($admin)->allows('viewAny', [Plan::class, $other]));
        $this->assertTrue(Gate::forUser($admin)->allows('view', $ownPlan));
        $this->assertFalse(Gate::forUser($admin)->allows('view', $otherPlan));
        $this->assertTrue(Gate::forUser($superAdmin)->allows('view', $otherPlan));
        $this->assertTrue(Gate::forUser($admin)->allows('view', [$ownPeriod, $own, $ownSubscription]));
        $this->assertFalse(Gate::forUser($superAdmin)->allows('view', [$ownPeriod, $own, $differentSubscription]));
        $this->assertFalse(Gate::forUser($superAdmin)->allows('view', [$ownPeriod, $other, $ownSubscription]));
    }

    public function test_every_resource_policy_limits_merchant_admin_reads_and_preserves_history(): void
    {
        $own = Merchant::factory()->create();
        $other = Merchant::factory()->create();
        $admin = User::factory()->merchantAdmin($own)->create();
        $superAdmin = User::factory()->superAdmin()->create();
        $history = [SubscriptionPeriod::class, UsageEvent::class, DailyUsageSummary::class, Invoice::class];

        foreach ([Customer::class, Subscription::class, ...$history] as $modelClass) {
            $sameTenant = (new $modelClass)->forceFill(['merchant_id' => $own->id]);
            $differentTenant = (new $modelClass)->forceFill(['merchant_id' => $other->id]);

            $this->assertTrue(Gate::forUser($admin)->allows('view', $sameTenant));
            $this->assertFalse(Gate::forUser($admin)->allows('view', $differentTenant));

            if (in_array($modelClass, $history, true)) {
                $this->assertFalse(Gate::forUser($superAdmin)->allows('update', $sameTenant));
                $this->assertFalse(Gate::forUser($superAdmin)->allows('delete', $sameTenant));
            }
        }

        $invoice = (new Invoice)->forceFill(['merchant_id' => $own->id]);
        $item = (new InvoiceItem)->setRelation('invoice', $invoice);
        $this->assertTrue(Gate::forUser($admin)->allows('view', $item));
        $this->assertFalse(Gate::forUser($admin)->allows('view', $other));
        $this->assertFalse(Gate::forUser($superAdmin)->allows('view', [$item, $other]));
        $this->assertFalse(Gate::forUser($superAdmin)->allows('update', $item));
        $this->assertFalse(Gate::forUser($superAdmin)->allows('delete', $item));
    }

    private function plan(Merchant $merchant): Plan
    {
        return $merchant->plans()->create([
            'name' => 'Standard',
            'base_price' => '100.00',
            'billing_cycle' => BillingCycle::Monthly,
            'included_units' => 1000,
            'overage_rate' => '0.10',
        ]);
    }
}
