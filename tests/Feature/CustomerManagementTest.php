<?php

namespace Tests\Feature;

use App\Models\Merchant;
use App\Models\User;
use Tests\Support\AuthDatabaseTestCase;

class CustomerManagementTest extends AuthDatabaseTestCase
{
    public function test_merchant_admin_can_create_view_edit_and_change_customer_status(): void
    {
        $merchant = Merchant::factory()->create();
        $other = Merchant::factory()->create();
        $this->actingAs(User::factory()->merchantAdmin($merchant)->create());

        $this->get(route('merchants.customers.create', $merchant))->assertOk()->assertSeeText('New customer');
        $this->post(route('merchants.customers.store', $merchant), [
            'name' => 'Sample Customer',
            'email' => 'CUSTOMER@example.test',
            'merchant_id' => $other->id,
        ])->assertSessionHas('success', 'Customer created.');
        $customer = $merchant->customers()->sole();
        $this->assertSame('customer@example.test', $customer->email);
        $this->assertSame(0, $other->customers()->count());
        $this->get(route('merchants.customers.index', $merchant))->assertOk()->assertSeeText($customer->name);
        $this->get(route('merchants.customers.show', [$merchant, $customer]))->assertOk()->assertSeeText($customer->email);
        $this->get(route('merchants.customers.edit', [$merchant, $customer]))->assertOk()->assertSeeText('Edit customer');

        $this->put(route('merchants.customers.update', [$merchant, $customer]), [
            'name' => 'Renamed Customer',
            'email' => $customer->email,
            'merchant_id' => $other->id,
            'status' => 0,
        ])->assertRedirectToRoute('merchants.customers.show', [$merchant, $customer]);
        $this->assertSame('Renamed Customer', $customer->refresh()->name);
        $this->assertSame($merchant->id, $customer->merchant_id);
        $this->assertTrue($customer->status);

        $this->patch(route('merchants.customers.status', [$merchant, $customer]), ['active' => '0'])
            ->assertSessionHas('success', 'Customer deactivated.');
        $this->assertFalse($customer->refresh()->status);
        $this->patch(route('merchants.customers.status', [$merchant, $customer]), ['active' => '1'])
            ->assertSessionHas('success', 'Customer activated.');
        $this->assertTrue($customer->refresh()->status);
        $this->delete(route('merchants.customers.show', [$merchant, $customer]))->assertMethodNotAllowed();
    }

    public function test_customers_require_valid_emails_unique_within_the_merchant(): void
    {
        $own = Merchant::factory()->create();
        $other = Merchant::factory()->create();
        $own->customers()->create(['name' => 'Existing', 'email' => 'customer@example.test']);
        $this->actingAs(User::factory()->merchantAdmin($own)->create());

        $this->fromRoute('merchants.customers.create', $own)
            ->post(route('merchants.customers.store', $own), ['name' => 'Duplicate', 'email' => 'CUSTOMER@example.test'])
            ->assertSessionHasErrors('email');
        $this->fromRoute('merchants.customers.create', $own)
            ->post(route('merchants.customers.store', $own), ['email' => 'invalid'])
            ->assertSessionHasErrors(['name', 'email']);
        $this->actingAs(User::factory()->merchantAdmin($other)->create());
        $this->post(route('merchants.customers.store', $other), ['name' => 'Other', 'email' => 'customer@example.test'])
            ->assertSessionHasNoErrors();
        $this->assertDatabaseCount('customers', 2);
    }

    public function test_customer_routes_reject_cross_tenant_access_and_mismatched_parents(): void
    {
        $own = Merchant::factory()->create();
        $other = Merchant::factory()->create();
        $outside = $other->customers()->create(['name' => 'Foreign Customer', 'email' => 'outside@example.test']);
        $this->actingAs(User::factory()->merchantAdmin($own)->create());

        $this->get(route('merchants.customers.index', $other))->assertForbidden();
        $this->get(route('merchants.customers.show', [$other, $outside]))->assertForbidden();
        $this->get(route('merchants.customers.show', [$other, $outside->id + 1]))->assertForbidden();
        $this->post(route('merchants.customers.store', $other), ['name' => 'New', 'email' => 'new@example.test'])->assertForbidden();
        $this->get(route('merchants.customers.edit', [$own, $outside]))->assertNotFound();
        $this->put(route('merchants.customers.update', [$own, $outside]), ['name' => 'Changed', 'email' => $outside->email])
            ->assertNotFound();
        $this->patch(route('merchants.customers.status', [$own, $outside]), ['active' => '0'])->assertNotFound();

        $this->actingAs(User::factory()->superAdmin()->create())
            ->get(route('merchants.customers.show', [$own, $outside]))->assertNotFound();
        $this->get(route('merchants.customers.show', [$other, $outside]))->assertOk();
        $this->assertSame('Foreign Customer', $outside->refresh()->name);
    }

    public function test_customer_list_combines_email_search_status_and_tenant_scope(): void
    {
        $own = Merchant::factory()->create();
        $other = Merchant::factory()->create();
        $own->customers()->create(['name' => 'Eligible', 'email' => 'one@needle.example', 'status' => false]);
        $own->customers()->create(['name' => 'Still Active', 'email' => 'two@needle.example']);
        $other->customers()->create(['name' => 'Different Tenant', 'email' => 'three@needle.example', 'status' => false]);
        $this->actingAs(User::factory()->merchantAdmin($own)->create());

        $this->get(route('merchants.customers.index', ['merchant' => $own, 'q' => 'needle', 'status' => 'inactive']))
            ->assertOk()->assertViewHas('customers', fn ($customers) => $customers->total() === 1)
            ->assertSeeText('Eligible')->assertDontSeeText('Still Active')->assertDontSeeText('Different Tenant');
    }
}
