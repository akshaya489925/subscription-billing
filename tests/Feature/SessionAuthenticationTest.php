<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\Merchant;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use LogicException;
use Tests\Support\AuthDatabaseTestCase;

class SessionAuthenticationTest extends AuthDatabaseTestCase
{
    public function test_login_form_and_valid_credentials_regenerate_the_session(): void
    {
        $password = Str::random(20);
        $user = User::factory()->merchantAdmin(Merchant::factory()->create())->create(['password' => $password]);

        $this->get(route('login'))->assertOk()->assertSee('name="_token"', false);
        $sessionId = session()->getId();

        $this->post(route('login.store'), ['email' => $user->email, 'password' => $password])
            ->assertRedirectToRoute('dashboard');

        $this->assertAuthenticatedAs($user, 'web');
        $this->assertNotSame($sessionId, session()->getId());
        $this->get(route('dashboard'))->assertOk()->assertSeeText($user->name);
    }

    public function test_invalid_credentials_are_rejected(): void
    {
        $user = User::factory()->superAdmin()->create();

        $this->fromRoute('login')->post(route('login.store'), [
            'email' => $user->email,
            'password' => Str::random(20),
        ])->assertRedirectToRoute('login')->assertSessionHasErrors('email');

        $this->assertGuest('web');
    }

    public function test_inactive_user_cannot_log_in_or_use_an_existing_session(): void
    {
        $password = Str::random(20);
        $user = User::factory()->superAdmin()->create(['is_active' => false, 'password' => $password]);

        $this->fromRoute('login')->post(route('login.store'), [
            'email' => $user->email,
            'password' => $password,
        ])->assertSessionHasErrors('email');
        $this->assertGuest('web');

        $this->actingAs($user)->get(route('dashboard'))->assertForbidden();
    }

    public function test_user_for_an_inactive_merchant_cannot_log_in(): void
    {
        $merchant = Merchant::factory()->create(['status' => false]);
        $password = Str::random(20);
        $user = User::factory()->merchantAdmin($merchant)->create(['password' => $password]);

        $this->fromRoute('login')->post(route('login.store'), [
            'email' => $user->email,
            'password' => $password,
        ])->assertSessionHasErrors('email');

        $this->assertGuest('web');
    }

    public function test_logout_invalidates_the_session_and_regenerates_the_csrf_token(): void
    {
        $user = User::factory()->superAdmin()->create();
        $csrfToken = Str::random(40);
        $this->actingAs($user)->withSession(['_token' => $csrfToken, 'private' => 'session value']);
        $sessionId = session()->getId();

        $this->post(route('logout'))->assertRedirectToRoute('login')->assertSessionMissing('private');

        $this->assertGuest('web');
        $this->assertNotSame($sessionId, session()->getId());
        $this->assertNotEmpty(session()->token());
        $this->assertNotSame($csrfToken, session()->token());
    }

    public function test_guests_are_redirected_away_from_protected_web_routes(): void
    {
        $this->get(route('dashboard'))->assertRedirectToRoute('login');
        $this->get(route('admin.home'))->assertRedirectToRoute('login');
        $this->get(route('merchants.workspace', 1))->assertRedirectToRoute('login');
    }

    public function test_repeated_login_attempts_are_rate_limited(): void
    {
        $user = User::factory()->superAdmin()->create();
        $credentials = ['email' => $user->email, 'password' => Str::random(20)];

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->fromRoute('login')->post(route('login.store'), $credentials)->assertSessionHasErrors('email');
        }

        $this->post(route('login.store'), $credentials)->assertTooManyRequests()->assertHeader('Retry-After');
        $this->assertGuest('web');
    }

    public function test_user_mass_assignment_does_not_grant_privileges(): void
    {
        $merchant = Merchant::factory()->create();
        $password = Str::random(20);
        $user = User::create([
            'name' => 'Unprovisioned User',
            'email' => 'unprovisioned@example.test',
            'password' => $password,
            'merchant_id' => $merchant->id,
            'role' => 'super_admin',
            'is_active' => true,
        ]);

        $this->assertNull($user->merchant_id);
        $this->assertNull($user->role);
        $this->assertFalse($user->is_active);
        $this->assertTrue(Hash::check($password, $user->password));
    }

    public function test_merchant_admin_cannot_be_provisioned_without_a_merchant(): void
    {
        $user = User::factory()->make()->forceFill(['role' => UserRole::MerchantAdmin, 'is_active' => true]);

        $this->expectException(LogicException::class);
        $user->save();
    }

    public function test_legacy_user_without_a_role_cannot_authenticate(): void
    {
        $password = Str::random(20);
        $user = User::factory()->create(['password' => $password]);

        $this->fromRoute('login')->post(route('login.store'), [
            'email' => $user->email,
            'password' => $password,
        ])->assertSessionHasErrors('email');

        $this->assertGuest('web');
    }
}
