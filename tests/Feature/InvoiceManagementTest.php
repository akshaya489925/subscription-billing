<?php

namespace Tests\Feature;

use App\Jobs\GenerateInvoiceJob;
use App\Models\Merchant;
use App\Models\User;
use App\Services\InvoiceService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;
use Tests\Support\AuthDatabaseTestCase;
use Tests\Support\UsageFixtures;

class InvoiceManagementTest extends AuthDatabaseTestCase
{
    public function test_invoice_listing_filters_and_print_view_remain_tenant_scoped(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-06-01T00:00:00Z'));
        $own = UsageFixtures::create();
        $own->customer->update(['name' => 'Historic Customer']);
        $other = UsageFixtures::create();
        $this->travelTo(CarbonImmutable::parse('2026-07-04T09:00:00Z'));
        $service = app(InvoiceService::class);
        $service->generateDue($own->merchant_id, $own->id);
        $service->generateDue($other->merchant_id, $other->id);
        $invoice = $own->invoices()->sole();
        $foreign = $other->invoices()->sole();
        $own->customer->update(['name' => 'Renamed Customer']);

        $this->actingAs(User::factory()->merchantAdmin($own->merchant)->create());
        $this->get(route('merchants.invoices.index', [
            'merchant' => $own->merchant_id, 'customer' => $own->customer->email, 'status' => 'issued',
            'from' => '2026-07-04', 'to' => '2026-07-04',
        ]))->assertOk()->assertSeeText($invoice->invoice_number)->assertDontSeeText($foreign->invoice_number)
            ->assertSeeText('Historic Customer');
        $this->get(route('merchants.invoices.index', ['merchant' => $own->merchant_id, 'status' => 'void']))
            ->assertOk()->assertSeeText('No invoices match these filters.');
        $this->get(route('merchants.invoices.index', ['merchant' => $own->merchant_id, 'customer' => $other->customer_id]))
            ->assertOk()->assertSeeText('No invoices match these filters.');

        $this->get(route('merchants.invoices.show', [$own->merchant_id, $invoice]))
            ->assertOk()->assertSeeText('Plan period breakdown')->assertSeeText('Historic Customer')
            ->assertDontSeeText('Renamed Customer');
        $this->get(route('merchants.invoices.print', [$own->merchant_id, $invoice]))
            ->assertOk()->assertSeeText('Print invoice')->assertSeeText('INR 100.00');
        $this->get(route('merchants.invoices.index', $other->merchant_id))->assertForbidden();
        $this->get(route('merchants.invoices.show', [$own->merchant_id, $foreign]))->assertNotFound();
        $this->get(route('merchants.invoices.print', [$other->merchant_id, $foreign]))->assertForbidden();

        $this->actingAs(User::factory()->superAdmin()->create())
            ->get(route('merchants.invoices.print', [$other->merchant_id, $foreign]))->assertOk();
    }

    public function test_manual_http_and_artisan_dispatch_require_a_ready_and_authorized_scope(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-06-01T00:00:00Z'));
        $own = UsageFixtures::create();
        $other = UsageFixtures::create();
        Queue::fake();
        $this->actingAs(User::factory()->merchantAdmin($own->merchant)->create());
        $manual = route('merchants.invoices.generate', [$own->merchant_id, $own]);

        $this->travelTo(CarbonImmutable::parse('2026-07-03T23:59:59Z'));
        $this->fromRoute('merchants.subscriptions.show', [$own->merchant_id, $own])
            ->post($manual)->assertSessionHasErrors('invoice');
        $this->artisan('invoices:generate')->assertSuccessful();
        Queue::assertNothingPushed();

        $this->travelTo(CarbonImmutable::parse('2026-07-04T00:00:00Z'));
        $this->post(route('merchants.invoices.generate', [$other->merchant_id, $other]))->assertForbidden();
        $this->post(route('merchants.invoices.generate', [$own->merchant_id, $other]))->assertNotFound();
        $this->post($manual)->assertRedirectToRoute('merchants.invoices.index', $own->merchant_id);
        $this->artisan('invoices:generate', ['--merchant' => $other->merchant_id, '--subscription' => $other->id])->assertSuccessful();
        $this->artisan('invoices:generate', ['--merchant' => $own->merchant_id, '--subscription' => $other->id])->assertExitCode(2);
        $this->artisan('invoices:generate', ['--subscription' => $own->id])->assertExitCode(2);
        $this->artisan('invoices:generate', ['--merchant' => Merchant::max('id') + 1])->assertExitCode(2);
        Queue::assertPushed(GenerateInvoiceJob::class, 2);
        Queue::assertPushed(GenerateInvoiceJob::class, fn ($job) => $job->merchantId === $own->merchant_id && $job->subscriptionId === $own->id);
        Queue::assertPushed(GenerateInvoiceJob::class, fn ($job) => $job->merchantId === $other->merchant_id && $job->subscriptionId === $other->id);
    }
}
