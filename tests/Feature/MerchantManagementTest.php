<?php

namespace Tests\Feature;

use App\Models\Merchant;
use App\Models\User;
use Tests\Support\AuthDatabaseTestCase;

class MerchantManagementTest extends AuthDatabaseTestCase
{
    public function test_super_admin_can_create_view_edit_and_change_merchant_status(): void
    {
        $this->actingAs(User::factory()->superAdmin()->create());
        $this->get(route('merchants.create'))->assertOk()->assertSeeText('New merchant');

        $this->post(route('merchants.store'), [
            'name' => 'Clover Systems',
            'email' => 'Clover@Example.test',
            'status' => false,
        ])->assertSessionHas('success', 'Merchant created.');

        $merchant = Merchant::query()->where('email', 'clover@example.test')->sole();
        $this->assertTrue($merchant->status);
        $this->get(route('merchants.index'))->assertOk()->assertSeeText('Clover Systems');
        $this->get(route('merchants.show', $merchant))->assertOk()->assertSeeText($merchant->email);
        $this->get(route('merchants.edit', $merchant))->assertOk()->assertSeeText('Edit merchant');

        $this->put(route('merchants.update', $merchant), [
            'name' => 'Clover Co.',
            'email' => $merchant->email,
        ])->assertRedirectToRoute('merchants.show', $merchant)->assertSessionHas('success', 'Merchant updated.');
        $this->assertSame('Clover Co.', $merchant->refresh()->name);

        $this->patch(route('merchants.status', $merchant), ['active' => '0'])
            ->assertRedirectToRoute('merchants.show', $merchant)->assertSessionHas('success', 'Merchant deactivated.');
        $this->assertFalse($merchant->refresh()->status);
        $this->get(route('merchants.show', $merchant))->assertOk()->assertDontSee(route('merchants.plans.index', $merchant));
        $this->get(route('merchants.plans.index', $merchant))->assertForbidden();

        $this->patch(route('merchants.status', $merchant), ['active' => '1'])
            ->assertSessionHas('success', 'Merchant activated.');
        $this->assertTrue($merchant->refresh()->status);
        $this->delete(route('merchants.show', $merchant))->assertMethodNotAllowed();
    }

    public function test_merchant_validation_checks_required_fields_unique_email_and_status(): void
    {
        $merchant = Merchant::factory()->create(['email' => 'merchant@example.test']);
        $this->actingAs(User::factory()->superAdmin()->create());

        $this->fromRoute('merchants.create')->post(route('merchants.store'), [
            'name' => '',
            'email' => 'MERCHANT@example.test',
        ])->assertSessionHasErrors(['name', 'email']);
        $this->fromRoute('merchants.show', $merchant)
            ->patch(route('merchants.status', $merchant), ['active' => 'maybe'])
            ->assertSessionHasErrors('active');

        $this->assertDatabaseCount('merchants', 1);
        $this->assertTrue($merchant->refresh()->status);
    }

    public function test_merchant_admin_has_read_only_access_to_their_merchant(): void
    {
        $own = Merchant::factory()->create();
        $other = Merchant::factory()->create();
        $this->actingAs(User::factory()->merchantAdmin($own)->create());

        $this->get(route('merchants.show', $own))->assertOk()->assertSeeText($own->name)
            ->assertDontSee(route('merchants.edit', $own))
            ->assertDontSee(route('merchants.status', $own));
        $this->get(route('merchants.show', $other))->assertNotFound();
        $this->get(route('merchants.index'))->assertForbidden();
        $this->get(route('merchants.create'))->assertForbidden();
        $this->post(route('merchants.store'), ['name' => 'New', 'email' => 'new@example.test'])->assertForbidden();
        $this->get(route('merchants.edit', $own))->assertForbidden();
        $this->put(route('merchants.update', $own), ['name' => 'Changed', 'email' => $own->email])->assertForbidden();
        $this->patch(route('merchants.status', $own), ['active' => '0'])->assertForbidden();
        $this->assertTrue($own->refresh()->status);
    }

    public function test_sidebar_links_only_to_modules_available_in_the_current_context(): void
    {
        $merchant = Merchant::factory()->create();
        $this->actingAs(User::factory()->superAdmin()->create());

        $this->get(route('dashboard'))->assertOk()
            ->assertSee('href="'.route('merchants.index').'"', false)
            ->assertSee('aria-disabled="true">Plans', false)
            ->assertSee('aria-disabled="true">Subscriptions', false)
            ->assertSee('aria-disabled="true">Usage Events', false)
            ->assertSee('aria-disabled="true">Invoices', false);

        $this->actingAs(User::factory()->merchantAdmin($merchant)->create())->get(route('dashboard'))
            ->assertSee('href="'.route('merchants.show', $merchant).'"', false)
            ->assertSee('href="'.route('merchants.plans.index', $merchant).'"', false)
            ->assertSee('href="'.route('merchants.customers.index', $merchant).'"', false)
            ->assertDontSee('href="'.route('merchants.index').'"', false);
    }

    public function test_merchant_list_combines_search_status_and_page_links(): void
    {
        Merchant::factory()->count(17)->create(['name' => 'Atlas Active']);
        Merchant::factory()->create(['name' => 'Atlas Inactive', 'status' => false]);
        Merchant::factory()->create(['name' => 'Other Merchant']);
        $this->actingAs(User::factory()->superAdmin()->create());

        $this->get(route('merchants.index', ['q' => 'ATLAS', 'status' => 'active']))
            ->assertOk()
            ->assertViewHas('merchants', fn ($merchants) => $merchants->total() === 17 && $merchants->count() === 15)
            ->assertSee('q=ATLAS&amp;status=active&amp;page=2', false)
            ->assertDontSeeText('Atlas Inactive');
        $this->get(route('merchants.index', ['q' => 'ATLAS', 'status' => 'active', 'page' => 2]))
            ->assertOk()->assertViewHas('merchants', fn ($merchants) => $merchants->count() === 2);
    }
}
