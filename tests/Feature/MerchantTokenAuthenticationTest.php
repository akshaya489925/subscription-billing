<?php

namespace Tests\Feature;

use App\Models\Merchant;
use App\Models\User;
use App\Tenancy\MerchantTokens;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\NewAccessToken;
use Tests\Support\AuthDatabaseTestCase;

class MerchantTokenAuthenticationTest extends AuthDatabaseTestCase
{
    private const ENDPOINT = '/api/testing/merchant';

    protected function setUp(): void
    {
        parent::setUp();

        Route::middleware(['api', 'merchant-api', 'abilities:dashboard:read'])
            ->get(self::ENDPOINT.'/{merchant?}', function (Request $request): array {
                return ['merchant_id' => TenantContext::fromRequest($request)->merchantId];
            });
    }

    public function test_api_returns_json_401_for_missing_or_invalid_tokens(): void
    {
        $this->get(self::ENDPOINT)->assertUnauthorized()->assertJson(['message' => 'Unauthenticated.']);
        $this->getJson(self::ENDPOINT, ['Authorization' => 'Bearer invalid'])->assertUnauthorized();
    }

    public function test_valid_token_uses_its_merchant_even_if_client_sends_another_id(): void
    {
        $admin = $this->merchantAdmin();
        $other = Merchant::factory()->create();
        $token = $this->issue($admin);
        $row = $token->accessToken->fresh();

        $this->assertSame($admin->merchant_id, (int) $row->merchant_id);
        $this->assertSame(64, strlen($row->getRawOriginal('token')));
        $this->assertNotSame($token->plainTextToken, $row->getRawOriginal('token'));
        $this->getJson(self::ENDPOINT.'?merchant_id='.$other->id, $this->authorization($token))
            ->assertOk()->assertExactJson(['merchant_id' => $admin->merchant_id]);
    }

    public function test_token_cannot_select_another_merchant_using_the_route(): void
    {
        $token = $this->issue($this->merchantAdmin());
        $other = Merchant::factory()->create();

        $this->getJson(self::ENDPOINT.'/'.$other->id, $this->authorization($token))->assertForbidden();
    }

    public function test_token_without_dashboard_ability_gets_403(): void
    {
        $token = $this->issue($this->merchantAdmin(), ['usage:write']);

        $this->getJson(self::ENDPOINT, $this->authorization($token))->assertForbidden();
    }

    public function test_revoked_tokens_get_401(): void
    {
        $token = $this->issue($this->merchantAdmin());
        $this->artisan('billing:token:revoke', ['id' => $token->accessToken->id])->assertSuccessful();

        $this->getJson(self::ENDPOINT, $this->authorization($token))->assertUnauthorized();
    }

    public function test_expired_tokens_get_401(): void
    {
        $token = $this->issue($this->merchantAdmin());
        $this->travel(31)->days();

        $this->getJson(self::ENDPOINT, $this->authorization($token))->assertUnauthorized();
    }

    public function test_inactive_user_cannot_use_an_existing_token(): void
    {
        $admin = $this->merchantAdmin();
        $token = $this->issue($admin);
        $admin->forceFill(['is_active' => false])->save();

        $this->getJson(self::ENDPOINT, $this->authorization($token))->assertForbidden();
    }

    public function test_inactive_merchant_cannot_use_an_existing_token(): void
    {
        $admin = $this->merchantAdmin();
        $token = $this->issue($admin);
        $admin->merchant->update(['status' => false]);

        $this->getJson(self::ENDPOINT, $this->authorization($token))->assertForbidden();
    }

    public function test_token_cannot_follow_an_admin_reassigned_to_another_merchant(): void
    {
        $admin = $this->merchantAdmin();
        $token = $this->issue($admin);
        $admin->merchant()->associate(Merchant::factory()->create());
        $admin->save();

        $this->getJson(self::ENDPOINT, $this->authorization($token))->assertForbidden();
    }

    public function test_web_session_cannot_satisfy_bearer_token_authentication(): void
    {
        $this->actingAs($this->merchantAdmin(), 'web')->getJson(self::ENDPOINT)->assertUnauthorized();
    }

    public function test_issue_command_rejects_wildcard_abilities_and_super_admin_accounts(): void
    {
        $admin = $this->merchantAdmin();
        $superAdmin = User::factory()->superAdmin()->create();

        $this->artisan('billing:token:create', ['email' => $admin->email, 'name' => 'demo', '--ability' => ['*']])
            ->assertFailed();
        $this->artisan('billing:token:create', ['email' => $superAdmin->email, 'name' => 'demo', '--ability' => ['dashboard:read']])
            ->assertFailed();

        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_issue_command_creates_only_the_requested_permission(): void
    {
        $admin = $this->merchantAdmin();

        $this->artisan('billing:token:create', [
            'email' => $admin->email,
            'name' => 'Test reader',
            '--ability' => ['dashboard:read'],
        ])->expectsOutputToContain('Token ID:')->assertSuccessful();

        $token = $admin->tokens()->sole();
        $this->assertSame(['dashboard:read'], $token->abilities);
        $this->assertSame($admin->merchant_id, (int) $token->merchant_id);
    }

    private function merchantAdmin(): User
    {
        return User::factory()->merchantAdmin(Merchant::factory()->create())->create();
    }

    private function issue(User $admin, array $abilities = ['dashboard:read']): NewAccessToken
    {
        return app(MerchantTokens::class)->issue($admin->email, 'Test token', $abilities);
    }

    private function authorization(NewAccessToken $token): array
    {
        return ['Authorization' => 'Bearer '.$token->plainTextToken];
    }
}
