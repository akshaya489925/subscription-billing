<?php

namespace Tests\Feature;

use App\Models\Merchant;
use App\Models\User;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Hash;
use Tests\Support\AuthDatabaseTestCase;
use Tests\Support\UsageFixtures;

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

    public function test_local_merchant_creation_provisions_a_demo_login(): void
    {
        $this->app->instance('env', 'local');
        $this->withoutMiddleware(ValidateCsrfToken::class);
        $superAdmin = User::factory()->superAdmin()->create();
        $this->actingAs($superAdmin);

        $this->postJson(route('merchants.store'), ['name' => 'Demo Merchant', 'email' => $superAdmin->email])
            ->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->assertDatabaseCount('merchants', 0);

        $this->post(route('merchants.store'), ['name' => 'Demo Merchant', 'email' => 'new-demo@yopmail.com'])
            ->assertSessionHas('success', 'Merchant created.');

        $admin = User::query()->where('email', 'new-demo@yopmail.com')->sole();
        $this->assertSame('Demo Merchant', $admin->merchant->name);
        $this->assertTrue($admin->is_active);
        $this->assertTrue($admin->hasValidRoleAssignment());
        $this->assertTrue(Hash::check('Demo@99', $admin->password));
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

    public function test_super_admin_uses_merchant_tabs_and_merchant_admin_uses_sidebar(): void
    {
        $merchant = Merchant::factory()->create();
        $this->actingAs(User::factory()->superAdmin()->create());

        foreach (['dashboard', 'merchants.index'] as $route) {
            $this->get(route($route))->assertOk()
                ->assertSee('href="'.route('merchants.index').'"', false)
                ->assertDontSee('aria-label="Merchant workspace"', false)
                ->assertDontSee('>Plans</', false);
        }

        $this->get(route('merchants.show', $merchant))->assertOk()
            ->assertSee('aria-label="Merchant workspace"', false)
            ->assertSee('aria-current="page" >Overview', false)
            ->assertSee('href="'.route('merchants.workspace', $merchant).'"', false)
            ->assertSee('href="'.route('merchants.invoices.index', $merchant).'"', false);

        $this->get(route('merchants.plans.index', $merchant))->assertOk()
            ->assertSee('aria-current="page" >Plans', false)
            ->assertSee('href="'.route('dashboard').'"', false);

        $this->actingAs(User::factory()->merchantAdmin($merchant)->create())->get(route('dashboard'))
            ->assertSee('href="'.route('merchants.show', $merchant).'"', false)
            ->assertSeeInOrder(['</aside>', '<header class="admin-header">', '>Profile</a>', '</header>'], false)
            ->assertDontSee('>Merchants</a>', false)
            ->assertSee('href="'.route('merchants.plans.index', $merchant).'"', false)
            ->assertSee('href="'.route('merchants.customers.index', $merchant).'"', false)
            ->assertDontSee('aria-label="Merchant workspace"', false)
            ->assertDontSee('href="'.route('merchants.index').'"', false);
    }

    public function test_super_admin_can_read_merchant_resources_but_cannot_manage_them(): void
    {
        $subscription = UsageFixtures::create();
        $merchant = $subscription->merchant;
        $this->actingAs(User::factory()->superAdmin()->create());

        foreach ([
            'plans' => [$subscription->plan, 'New plan', 'Edit plan'],
            'customers' => [$subscription->customer, 'New customer', 'Edit customer'],
            'subscriptions' => [$subscription, 'New subscription', 'Change plan'],
        ] as $module => [$record, $createLabel, $editLabel]) {
            $this->get(route("merchants.$module.index", $merchant))->assertOk()->assertDontSeeText($createLabel);
            $this->get(route("merchants.$module.show", [$merchant, $record]))->assertOk()->assertDontSeeText($editLabel);
            $this->get(route("merchants.$module.create", $merchant))->assertForbidden();
            $this->post(route("merchants.$module.store", $merchant))->assertForbidden();
        }

        foreach (['plans' => $subscription->plan, 'customers' => $subscription->customer] as $module => $record) {
            $this->get(route("merchants.$module.edit", [$merchant, $record]))->assertForbidden();
            $this->put(route("merchants.$module.update", [$merchant, $record]))->assertForbidden();
            $this->patch(route("merchants.$module.status", [$merchant, $record]))->assertForbidden();
        }

        $params = [$merchant, $subscription];
        $this->get(route('merchants.subscriptions.show', $params))->assertDontSeeText('Cancel subscription');
        $this->get(route('merchants.subscriptions.plan.edit', $params))->assertForbidden();
        $this->patch(route('merchants.subscriptions.plan.update', $params))->assertForbidden();
        $this->patch(route('merchants.subscriptions.cancel', $params))->assertForbidden();
        $this->post(route('merchants.invoices.generate', $params))->assertForbidden();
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
