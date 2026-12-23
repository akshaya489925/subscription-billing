<?php

namespace App\Console\Commands;

use App\Jobs\GenerateInvoiceJob;
use App\Models\Merchant;
use App\Models\Subscription;
use App\Services\InvoiceService;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Validator;

final class DispatchInvoices extends Command
{
    protected $signature = 'invoices:generate
        {--merchant= : Limit to a merchant ID}
        {--subscription= : Limit to a subscription ID}';

    protected $description = 'Queue invoice generation for completed subscription cycles';

    public function handle(InvoiceService $invoices): int
    {
        $options = Validator::make([
            'merchant' => $this->option('merchant'),
            'subscription' => $this->option('subscription'),
        ], [
            'merchant' => ['nullable', 'required_with:subscription', 'integer', 'min:1'],
            'subscription' => ['nullable', 'integer', 'min:1'],
        ]);
        if ($options->fails()) {
            $this->error($options->errors()->first());

            return self::INVALID;
        }

        $merchant = $this->option('merchant');
        $subscription = $this->option('subscription');
        $query = $invoices->dueSubscriptions()->select(['id', 'merchant_id']);
        if ($merchant !== null) {
            if (! Merchant::query()->useWritePdo()->whereKey($merchant)->exists()) {
                $this->error('The specified merchant does not exist.');

                return self::INVALID;
            }
            $query->forMerchant((int) $merchant);
        }

        if ($subscription !== null) {
            if (! Subscription::forMerchant((int) $merchant)->useWritePdo()->whereKey($subscription)->exists()) {
                $this->error('The subscription is unavailable for this merchant.');

                return self::INVALID;
            }
            $query->whereKey($subscription);
        }

        $requested = 0;
        $query->chunkById(max(1, config('billing.invoice_dispatch_chunk_size')), function (Collection $subscriptions) use (&$requested): void {
            foreach ($subscriptions as $subscription) {
                GenerateInvoiceJob::dispatch($subscription->merchant_id, $subscription->id);
                $requested++;
            }
        });

        $this->info("Requested invoice generation for {$requested} subscriptions.");

        return self::SUCCESS;
    }
}
