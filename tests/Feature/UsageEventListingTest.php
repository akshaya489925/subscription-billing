<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\UsageIngestionService;
use Carbon\CarbonImmutable;
use Tests\Support\AuthDatabaseTestCase;
use Tests\Support\UsageFixtures;

class UsageEventListingTest extends AuthDatabaseTestCase
{
    public function test_listing_filters_by_tenant_date_customer_and_exact_id(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-08T08:00:00Z'));
        $own = UsageFixtures::create();
        $other = UsageFixtures::create();
        $own->customer->update(['name' => 'Local Customer']);
        $other->customer->update(['name' => 'Foreign Customer']);
        $this->travelTo(CarbonImmutable::parse('2026-12-10T08:00:00Z'));

        $service = app(UsageIngestionService::class);
        $service->ingest($own->merchant_id, 'event-local', $own->customer_id, 2, CarbonImmutable::parse('2026-12-09T10:00:00Z'));
        $service->ingest($own->merchant_id, 'event-local-other-date', $own->customer_id, 2, CarbonImmutable::parse('2026-12-10T01:00:00Z'));
        $service->ingest($other->merchant_id, 'event-foreign', $other->customer_id, 2, CarbonImmutable::parse('2026-12-09T10:00:00Z'));

        $this->actingAs(User::factory()->merchantAdmin($own->merchant)->create());
        $this->get(route('merchants.usage-events.index', $other->merchant_id))->assertForbidden();
        $this->get(route('merchants.usage-events.index', [
            'merchant' => $own->merchant_id, 'from' => '2026-12-09', 'to' => '2026-12-09',
            'customer' => $own->customer->email, 'event_id' => 'event-local',
        ]))->assertOk()->assertSeeText('Local Customer')->assertSeeText('event-local')
            ->assertDontSeeText('event-local-other-date')->assertDontSeeText('event-foreign')
            ->assertSee(route('merchants.subscriptions.show', [$own->merchant_id, $own->id]));

        $this->get(route('merchants.usage-events.index', ['merchant' => $own->merchant_id, 'customer' => $other->customer_id]))
            ->assertOk()->assertSeeText('No usage events match these filters.');
        $this->get(route('merchants.usage-events.index', ['merchant' => $own->merchant_id, 'to' => '2026-12-09']))
            ->assertOk()->assertSeeText('event-local')->assertDontSeeText('event-local-other-date');
    }

    public function test_cursor_pagination_preserves_date_filters_and_does_not_repeat_the_last_row(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-11-18T08:00:00Z'));
        $subscription = UsageFixtures::create();
        $merchant = $subscription->merchant;
        $this->actingAs(User::factory()->merchantAdmin($merchant)->create());
        $time = CarbonImmutable::parse('2026-11-18T09:00:00Z');
        $this->travelTo($time);
        $service = app(UsageIngestionService::class);

        for ($i = 1; $i <= 26; $i++) {
            $service->ingest($merchant->id, 'cursor-test-'.$i, $subscription->customer_id, 1, $time);
        }

        $first = $this->get(route('merchants.usage-events.index', ['merchant' => $merchant, 'from' => '2026-11-18', 'to' => '2026-11-18']))
            ->assertOk()->viewData('events');

        $this->assertCount(25, $first);
        $this->assertStringContainsString('from=2026-11-18', $first->nextPageUrl());
        $second = $this->get($first->nextPageUrl())->assertOk()->viewData('events');

        $this->assertCount(1, $second);
        $this->assertSame('cursor-test-1', $second->items()[0]->event_id);
        $this->assertNull($second->nextPageUrl());
        $this->get($second->previousPageUrl())->assertOk()->assertViewHas('events', fn ($rows) => count($rows) === 25);
    }

    public function test_malformed_cursor_is_treated_as_filter_validation_failure(): void
    {
        $subscription = UsageFixtures::create();
        $this->actingAs(User::factory()->merchantAdmin($subscription->merchant)->create());
        $badCursor = rtrim(strtr(base64_encode('{}'), '+/', '-_'), '=');
        $this->get(route('merchants.usage-events.index', ['merchant' => $subscription->merchant_id, 'cursor' => $badCursor]))
            ->assertRedirectToRoute('merchants.usage-events.index', $subscription->merchant_id)->assertSessionHasErrors('cursor');
    }
}
