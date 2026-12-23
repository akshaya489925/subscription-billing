<?php

namespace Tests\Feature;

use App\Enums\InvoiceStatus;
use App\Models\Subscription;
use App\Models\User;
use App\Services\SubscriptionService;
use App\Services\UsageAggregationService;
use App\Tenancy\MerchantTokens;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\NewAccessToken;
use Tests\Support\AuthDatabaseTestCase;
use Tests\Support\UsageFixtures;

class UsageIngestionTest extends AuthDatabaseTestCase
{
    private Subscription $subscription;

    private User $admin;

    private NewAccessToken $token;

    protected function setUp(): void
    {
        parent::setUp();

        config(['usage.requests_per_minute' => 120]);

        $this->freezeAt('2026-06-17T09:00:00Z');
        $this->subscription = UsageFixtures::create();
        $this->admin = User::factory()->merchantAdmin($this->subscription->merchant)->create();
        $this->token = $this->issue(['usage:write']);
        $this->freezeAt('2026-06-18T12:30:00Z');
    }

    public function test_root_usage_endpoint_shares_authentication_idempotency_and_rate_limit(): void
    {
        config(['usage.requests_per_minute' => 2]);

        $this->post('/usage')->assertUnauthorized()->assertExactJson(['message' => 'Unauthenticated.']);

        $headers = ['Authorization' => 'Bearer '.$this->token->plainTextToken];
        $created = $this->postJson('/usage', $this->payload(), $headers)->assertCreated();
        $this->send($this->payload())->assertOk()
            ->assertExactJson(['data' => $created->json('data'), 'duplicate' => true]);
        $this->postJson('/usage', $this->payload(), $headers)->assertTooManyRequests();

        $this->assertDatabaseCount('usage_events', 1);
    }

    public function test_valid_usage_maps_all_keys_and_normalizes_utc_without_trusting_input_tenant(): void
    {
        $other = UsageFixtures::create();
        $period = $this->subscription->periods()->sole();
        $this->send($this->payload([
            'occurred_at' => '2026-06-18T01:30:00.123456+02:00',
            'merchant_id' => $other->merchant_id,
            'subscription_id' => $other->id,
        ]))->assertCreated()->assertJson([
            'data' => [
                'event_id' => 'event-001',
                'customer_id' => $this->subscription->customer_id,
                'subscription_id' => $this->subscription->id,
                'subscription_period_id' => $period->id,
                'units' => '2',
                'occurred_at' => '2026-06-17T23:30:00.123456Z',
                'usage_date' => '2026-06-17',
            ],
            'duplicate' => false,
        ])->assertHeader('X-RateLimit-Limit', '120');

        $this->assertDatabaseHas('usage_events', [
            'merchant_id' => $this->subscription->merchant_id,
            'subscription_period_id' => $period->id,
            'occurred_at' => '2026-06-17 23:30:00.123456',
        ]);
        $this->assertDatabaseCount('daily_usage_summaries', 0);
        $this->assertDatabaseCount('invoices', 0);
    }

    public function test_replay_compares_normalized_payload_and_never_increases_usage(): void
    {
        $created = $this->send($this->payload())->assertCreated();
        $this->send($this->payload(['units' => '2', 'occurred_at' => '2026-06-18T14:20:00.100000+02:00']))
            ->assertOk()->assertExactJson(['data' => $created->json('data'), 'duplicate' => true]);
        $this->assertDatabaseCount('usage_events', 1);
        $this->freezeAt('2026-06-19T00:00:00Z');
        app(UsageAggregationService::class)->aggregate($this->subscription->merchant_id, '2026-06-18');

        $summary = $this->subscription->dailyUsageSummaries()->sole();
        $this->assertSame(2, $summary->total_units);
        $this->assertSame(1, $summary->event_count);
    }

    public function test_same_key_with_changed_payload_returns_conflict_and_keeps_original_event(): void
    {
        $this->send($this->payload())->assertCreated();

        foreach ([
            ['units' => 3],
            ['occurred_at' => '2026-06-18T12:20:00.100001Z'],
            ['customer_id' => $this->subscription->customer_id + 1],
        ] as $changed) {
            $this->send($this->payload($changed))->assertConflict()
                ->assertJson(['message' => 'This event ID is already associated with different usage data.']);
        }

        $this->assertDatabaseCount('usage_events', 1);
        $this->assertDatabaseHas('usage_events', ['event_id' => 'event-001', 'units' => 2]);
    }

    public function test_different_merchants_can_use_the_same_key_without_sharing_events(): void
    {
        $this->send($this->payload())->assertCreated();
        $other = UsageFixtures::create();
        $otherAdmin = User::factory()->merchantAdmin($other->merchant)->create();
        $token = app(MerchantTokens::class)->issue($otherAdmin->email, 'Other token', ['usage:write']);

        $this->send($this->payload([
            'customer_id' => $other->customer_id,
            'occurred_at' => '2026-06-18T12:30:00Z',
        ]), $token)->assertCreated()->assertJsonPath('data.subscription_id', $other->id);

        $this->assertDatabaseCount('usage_events', 2);
    }

    public function test_invalid_format_numeric_types_missing_fields_and_future_timestamps_are_rejected(): void
    {
        $this->send([])->assertUnprocessable()->assertJsonValidationErrors(['event_id', 'customer_id', 'units', 'occurred_at']);
        foreach ([
            ['event_id', ' event-001 '], ['event_id', str_repeat('x', 101)],
            ['customer_id', 0], ['customer_id', true], ['units', 0], ['units', -1], ['units', true], ['units', '1e3'],
            ['units', '9223372036854775808'], ['units', 1.25],
            ['occurred_at', '2026-06-18 12:20:00'], ['occurred_at', '2026-06-18T12:20:00.1234567Z'],
            ['occurred_at', '2026-06-31T12:20:00Z'], ['occurred_at', '2026-06-18T12:30:00.000001Z'],
        ] as [$field, $value]) {
            $this->send($this->payload([$field => $value]))->assertUnprocessable()->assertJsonValidationErrors($field);
        }

        $this->assertDatabaseCount('usage_events', 0);
    }

    public function test_full_integer_precision_is_preserved_in_response_and_replay(): void
    {
        $payload = $this->payload(['units' => '9223372036854775807']);
        $this->send($payload)->assertCreated()->assertJsonPath('data.units', '9223372036854775807');
        $this->send($payload)->assertOk()->assertJsonPath('duplicate', true);
    }

    public function test_event_ids_are_case_sensitive_and_query_parameters_cannot_supply_the_payload(): void
    {
        $this->send($this->payload())->assertCreated();
        $this->send($this->payload(['event_id' => 'EVENT-001']))->assertCreated();
        Auth::forgetGuards();
        $this->postJson('/api/usage?'.http_build_query($this->payload()), [], [
            'Authorization' => 'Bearer '.$this->token->plainTextToken,
        ])->assertUnprocessable()->assertJsonValidationErrors(['event_id', 'customer_id', 'units', 'occurred_at']);
        $this->assertDatabaseCount('usage_events', 2);
    }

    public function test_missing_invalid_and_unprivileged_tokens_are_rejected(): void
    {
        $this->postJson('/api/usage', $this->payload())->assertUnauthorized()->assertJson(['message' => 'Unauthenticated.']);
        $this->postJson('/api/usage', $this->payload(), ['Authorization' => 'Bearer invalid'])->assertUnauthorized();
        $this->send($this->payload(), $this->issue(['dashboard:read']))->assertForbidden();
        $this->admin->forceFill(['is_active' => false])->save();
        $this->send($this->payload())->assertForbidden();

        $this->assertDatabaseCount('usage_events', 0);
    }

    public function test_cross_tenant_unknown_and_inactive_customers_are_denied(): void
    {
        $other = UsageFixtures::create();
        $cross = $this->send($this->payload(['customer_id' => $other->customer_id]))->assertForbidden();
        $missing = $this->send($this->payload(['customer_id' => 99999]))->assertForbidden();
        $this->subscription->customer->update(['status' => false]);
        $inactive = $this->send($this->payload())->assertForbidden();

        $this->assertSame($cross->json('message'), $missing->json('message'));
        $this->assertSame($cross->json('message'), $inactive->json('message'));
    }

    public function test_period_resolution_uses_occurrence_at_a_microsecond_plan_change_boundary(): void
    {
        $old = $this->subscription->periods()->sole();
        $plan = $this->subscription->merchant->plans()->create([
            'name' => 'Premium', 'billing_cycle' => 'monthly', 'base_price' => '200.00',
            'included_units' => 400, 'overage_rate' => '0.050000',
        ]);
        $this->freezeAt('2026-06-18T12:20:00.100001Z');
        app(SubscriptionService::class)->changePlan($this->subscription->merchant_id, $this->subscription, $plan->id);
        $current = $this->subscription->periods()->whereNull('effective_to')->sole();
        $this->freezeAt('2026-06-18T12:30:00Z');

        $this->send($this->payload())->assertCreated()->assertJsonPath('data.subscription_period_id', $old->id);
        $this->send($this->payload(['event_id' => 'new-plan', 'occurred_at' => '2026-06-18T12:20:00.100001Z']))
            ->assertCreated()->assertJsonPath('data.subscription_period_id', $current->id);
        $this->send($this->payload(['event_id' => 'too-early', 'occurred_at' => '2026-06-17T08:59:59.999999Z']))
            ->assertUnprocessable()->assertJsonValidationErrors('occurred_at');
    }

    public function test_late_usage_can_use_cancelled_history_but_cannot_use_the_cancellation_boundary(): void
    {
        app(SubscriptionService::class)->cancel($this->subscription->merchant_id, $this->subscription);
        $this->send($this->payload())->assertCreated();
        $this->send($this->payload(['event_id' => 'past-cancellation', 'occurred_at' => '2026-06-18T12:30:00Z']))
            ->assertUnprocessable()->assertJsonValidationErrors('occurred_at');
    }

    public function test_grace_window_boundary_is_inclusive_and_replays_survive_the_window(): void
    {
        $this->freezeAt('2026-06-20T09:00:00.000001Z');
        $this->send($this->payload(['occurred_at' => '2026-06-17T09:00:00.000000Z']))
            ->assertUnprocessable()->assertJsonValidationErrors('occurred_at');
        $payload = $this->payload(['occurred_at' => '2026-06-17T09:00:00.000001Z']);
        $this->send($payload)->assertCreated();
        $this->freezeAt('2026-06-21T09:00:00Z');
        $this->send($payload)->assertOk()->assertJsonPath('duplicate', true);
    }

    public function test_a_request_that_waits_for_a_customer_lock_cannot_extend_its_grace_window(): void
    {
        $this->freezeAt('2026-06-20T09:00:00Z');
        $advanced = false;
        DB::connection()->beforeExecuting(function (string $sql) use (&$advanced): void {
            if (! $advanced && str_starts_with($sql, 'select "id" from "customers"')) {
                $advanced = true;
                Date::setTestNow(CarbonImmutable::parse('2026-06-20T09:00:00.000001Z'));
            }
        });

        $this->send($this->payload(['occurred_at' => '2026-06-17T09:00:00Z']))
            ->assertUnprocessable()->assertJsonValidationErrors('occurred_at');
        $this->assertTrue($advanced);
        $this->assertDatabaseCount('usage_events', 0);
    }

    public function test_finalized_cycles_reject_new_events_but_not_identical_replays(): void
    {
        $this->freezeAt('2026-07-01T00:01:00Z');
        $closingCycle = $this->subscription->periods()->sole();
        $this->send($this->payload(['occurred_at' => '2026-07-01T00:00:00Z']))
            ->assertUnprocessable()->assertJsonValidationErrors('occurred_at');

        $late = $this->payload(['occurred_at' => '2026-06-30T23:59:59.999999Z']);
        $this->send($late)->assertCreated()->assertJsonPath('data.subscription_period_id', $closingCycle->id);
        DB::table('invoices')->insert([
            'merchant_id' => $this->subscription->merchant_id,
            'customer_id' => $this->subscription->customer_id,
            'subscription_id' => $this->subscription->id,
            'invoice_number' => 'finalized-cycle-test',
            'cycle_start_at' => '2026-06-01 00:00:00.000000',
            'cycle_end_at' => '2026-07-01 00:00:00.000000',
            'status' => InvoiceStatus::Void->value,
            'base_amount' => '0.00', 'overage_amount' => '0.00', 'total_amount' => '0.00', 'total_units' => 2,
            'generated_at' => '2026-07-01 00:00:00.000000',
            'finalized_at' => '2026-07-01 00:00:00.000000',
        ]);

        $this->send(['event_id' => 'another-late'] + $late)->assertConflict()
            ->assertJson(['message' => 'The billing cycle for this event is finalized.']);
        $this->send($late)->assertOk()->assertJsonPath('duplicate', true);
        $this->send(['units' => 3] + $late)->assertConflict()
            ->assertJson(['message' => 'This event ID is already associated with different usage data.']);

        app(SubscriptionService::class)->rollOver($this->subscription->merchant_id, $this->subscription, now()->toImmutable());
        $this->send(['event_id' => 'new-cycle', 'occurred_at' => '2026-07-01T00:00:00Z'] + $late)
            ->assertCreated();
    }

    public function test_rate_limit_is_configurable_and_independent_per_token(): void
    {
        config(['usage.requests_per_minute' => 2]);
        $this->send($this->payload())->assertCreated()->assertHeader('X-RateLimit-Remaining', '1');
        $this->send($this->payload())->assertOk()->assertHeader('X-RateLimit-Remaining', '0');
        $this->send($this->payload())->assertTooManyRequests()
            ->assertHeader('Retry-After')->assertHeader('X-RateLimit-Remaining', '0')
            ->assertHeader('X-RateLimit-Limit', '2')->assertHeader('X-RateLimit-Reset');
        $this->send($this->payload(), $this->issue(['usage:write']))->assertOk()->assertHeader('X-RateLimit-Remaining', '1');
    }

    private function payload(array $fields = []): array
    {
        return $fields + [
            'event_id' => 'event-001',
            'customer_id' => $this->subscription->customer_id,
            'units' => 2,
            'occurred_at' => '2026-06-18T12:20:00.1Z',
        ];
    }

    private function issue(array $abilities): NewAccessToken
    {
        return app(MerchantTokens::class)->issue($this->admin->email, 'Integration token', $abilities);
    }

    private function send(array $payload, ?NewAccessToken $token = null): TestResponse
    {
        Auth::forgetGuards();

        return $this->postJson('/api/usage', $payload, ['Authorization' => 'Bearer '.($token ?? $this->token)->plainTextToken]);
    }

    private function freezeAt(string $value): void
    {
        $this->travelTo(CarbonImmutable::parse($value, 'UTC'));
    }
}
