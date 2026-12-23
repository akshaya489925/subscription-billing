<?php

namespace App\Services;

use App\Enums\InvoiceStatus;
use App\Enums\SubscriptionStatus;
use App\Exceptions\BillingUsageNotReady;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Merchant;
use App\Models\Subscription;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as Query;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use OverflowException;

final class InvoiceService
{
    private const CYCLES_PER_JOB = 12;

    public function __construct(
        private BillingCalculationService $billing,
        private UsageAggregationService $aggregation,
        private SubscriptionService $subscriptions,
    ) {}

    public function dueSubscriptions(): Builder
    {
        $cutoff = $this->time($this->readyThrough());

        return Subscription::query()->useWritePdo()->where(function (Builder $query) use ($cutoff): void {
            $query->where(function (Builder $current) use ($cutoff): void {
                $current->where(fn (Builder $date) => $date->where('cycle_end_at', '<=', $cutoff)
                    ->orWhere('cancelled_at', '<=', $cutoff))
                    ->where(function (Builder $unbilled): void {
                        $unbilled->where('status', SubscriptionStatus::Active->value)
                            ->orWhereNotExists(fn (Query $invoice) => $invoice->from('invoices as i')
                                ->whereColumn('i.subscription_id', 'subscriptions.id')
                                ->whereColumn('i.cycle_start_at', 'subscriptions.cycle_start_at')
                                ->whereColumn('i.cycle_end_at', 'subscriptions.cycle_end_at')
                                ->whereNotNull('i.finalized_at'));
                    });
            })->orWhereExists(fn (Query $period) => $this->unbilledPeriods($period, $cutoff)
                ->whereColumn('p.merchant_id', 'subscriptions.merchant_id')
                ->whereColumn('p.subscription_id', 'subscriptions.id')
                ->whereColumn('p.cycle_end_at', '<=', 'subscriptions.cycle_start_at'));
        });
    }

    public function generateDue(int $merchantId, int $subscriptionId): int
    {
        $processed = 0;

        while ($processed < self::CYCLES_PER_JOB) {
            $subscription = Subscription::forMerchant($merchantId)->useWritePdo()->findOrFail($subscriptionId);
            $cycle = $this->nextDueCycle($subscription);

            if ($cycle === null) {
                break;
            }

            $this->generate($merchantId, $subscriptionId, ...$cycle);
            $processed++;
        }

        return $processed;
    }

    public function generate(
        int $merchantId,
        int $subscriptionId,
        CarbonImmutable $cycleStart,
        CarbonImmutable $cycleEnd,
    ): Invoice {
        $cycleStart = $cycleStart->utc();
        $cycleEnd = $cycleEnd->utc();

        try {
            try {
                return $this->finalize($merchantId, $subscriptionId, $cycleStart, $cycleEnd);
            } catch (BillingUsageNotReady $exception) {
                // Aggregation acquires date locks before customer locks. Run it outside finalization.
                if ($exception->usageDates === [] || DB::transactionLevel() !== 0) {
                    throw $exception;
                }

                foreach ($exception->usageDates as $date) {
                    $this->aggregation->aggregate($merchantId, $date);
                }

                return $this->finalize($merchantId, $subscriptionId, $cycleStart, $cycleEnd);
            }
        } catch (UniqueConstraintViolationException $exception) {
            $invoice = $this->invoiceQuery($merchantId, $subscriptionId, $cycleStart, $cycleEnd)
                ->whereNotNull('finalized_at')->first();

            return $invoice ?? throw $exception;
        }
    }

    private function finalize(
        int $merchantId,
        int $subscriptionId,
        CarbonImmutable $cycleStart,
        CarbonImmutable $cycleEnd,
    ): Invoice {
        $selected = Subscription::forMerchant($merchantId)->useWritePdo()->findOrFail($subscriptionId, ['id', 'customer_id']);

        return DB::transaction(function () use ($merchantId, $selected, $cycleStart, $cycleEnd): Invoice {
            $merchant = Merchant::query()->sharedLock()->findOrFail($merchantId);
            $customer = Customer::forMerchant($merchantId)->lockForUpdate()->findOrFail($selected->customer_id);
            $subscription = Subscription::forMerchant($merchantId)->where('customer_id', $customer->id)
                ->lockForUpdate()->findOrFail($selected->id);
            $invoice = $this->invoiceQuery($merchantId, $subscription->id, $cycleStart, $cycleEnd)->lockForUpdate()->first();

            if ($invoice === null) {
                $bill = $this->billing->calculate($merchantId, $subscription->id, $cycleStart, $cycleEnd);
                $invoice = $this->persist($merchant, $customer, $subscription, $cycleStart, $cycleEnd, $bill);
            } elseif ($invoice->finalized_at === null) {
                throw new DomainException('An unsealed invoice already exists for this cycle. Review it before retrying.');
            }

            if ($subscription->status === SubscriptionStatus::Active
                && $subscription->cycle_start_at->eq($cycleStart) && $subscription->cycle_end_at->eq($cycleEnd)) {
                $this->subscriptions->rollOver($merchantId, $subscription, $cycleEnd);
            }

            return $invoice;
        }, 3);
    }

    private function persist(
        Merchant $merchant,
        Customer $customer,
        Subscription $subscription,
        CarbonImmutable $cycleStart,
        CarbonImmutable $cycleEnd,
        array $bill,
    ): Invoice {
        $this->requireFits($bill['total_usage_units'], (string) PHP_INT_MAX);
        foreach (['total_base_amount', 'total_overage_amount', 'total_amount'] as $field) {
            $this->requireFits($bill[$field], '999999999999.99');
        }

        $now = Date::now('UTC')->toImmutable();
        $invoice = $subscription->invoices()->make([
            'invoice_number' => 'INV-'.$subscription->id.'-'.$cycleStart->format('Ymd'),
            'cycle_start_at' => $cycleStart,
            'cycle_end_at' => $cycleEnd,
            'base_amount' => $bill['total_base_amount'],
            'overage_amount' => $bill['total_overage_amount'],
            'total_amount' => $bill['total_amount'],
            'total_units' => $bill['total_usage_units'],
            'generated_at' => $now,
            'status' => InvoiceStatus::Issued,
            'currency' => $bill['currency'],
            'billing_parties' => [
                'merchant' => ['name' => $merchant->name, 'email' => $merchant->email],
                'customer' => ['name' => $customer->name, 'email' => $customer->email],
            ],
        ]);
        $invoice->merchant()->associate($merchant);
        $invoice->customer()->associate($customer);
        $invoice->save();

        foreach (array_chunk($bill['periods'], 50) as $batch) {
            $rows = [];
            foreach ($batch as $line) {
                $this->requireFits($line['prorated_included_units'], '99999999999999.999999');
                $this->requireFits($line['overage_units'], '99999999999999.999999');
                $this->requireFits($line['usage_units'], (string) PHP_INT_MAX);
                $rows[] = [
                    'invoice_id' => $invoice->id,
                    'subscription_id' => $subscription->id,
                    'subscription_period_id' => $line['subscription_period_id'],
                    'description' => $line['plan_name'],
                    'period_start_at' => $this->time(CarbonImmutable::parse($line['period_start_at'])),
                    'period_end_at' => $this->time(CarbonImmutable::parse($line['period_end_at'])),
                    'original_base_price' => $line['original_base_price'],
                    'original_included_units' => $line['original_included_units'],
                    'base_amount' => $line['prorated_base_amount'],
                    'included_units' => $line['prorated_included_units'],
                    'used_units' => $line['usage_units'],
                    'overage_units' => $line['overage_units'],
                    'overage_rate' => $line['overage_rate'],
                    'overage_amount' => $line['overage_amount'],
                    'total_amount' => $line['total_amount'],
                    'created_at' => $this->time($now),
                    'updated_at' => $this->time($now),
                ];
            }

            DB::table('invoice_items')->insert($rows);
        }

        $invoice->forceFill(['finalized_at' => $now])->save();

        return $invoice;
    }

    /** @return array{CarbonImmutable, CarbonImmutable}|null */
    private function nextDueCycle(Subscription $subscription): ?array
    {
        $cutoff = $this->readyThrough();
        $history = $this->unbilledPeriods(DB::query()->useWritePdo(), $this->time($cutoff))
            ->where('p.merchant_id', $subscription->merchant_id)
            ->where('p.subscription_id', $subscription->id)
            ->where('p.cycle_end_at', '<=', $this->time($subscription->cycle_start_at))
            ->orderBy('p.cycle_end_at')->first(['p.cycle_start_at', 'p.cycle_end_at']);

        if ($history !== null) {
            return [CarbonImmutable::parse($history->cycle_start_at, 'UTC'), CarbonImmutable::parse($history->cycle_end_at, 'UTC')];
        }

        $start = $subscription->cycle_start_at;
        $end = $subscription->cycle_end_at;
        $effectiveEnd = $subscription->cancelled_at?->min($end) ?? $end;

        if ($effectiveEnd->gt($cutoff) || ($subscription->status !== SubscriptionStatus::Active
            && $this->invoiceQuery($subscription->merchant_id, $subscription->id, $start, $end)->whereNotNull('finalized_at')->exists())) {
            return null;
        }

        return [$start, $end];
    }

    private function unbilledPeriods(Query $query, string $cutoff): Query
    {
        return $query->from('subscription_periods as p')->whereNotNull('p.cycle_start_at')
            ->where('p.cycle_end_at', '<=', $cutoff)
            ->whereNotExists(fn (Query $invoice) => $invoice->from('invoices as i')
                ->whereColumn('i.subscription_id', 'p.subscription_id')
                ->whereColumn('i.cycle_start_at', 'p.cycle_start_at')
                ->whereColumn('i.cycle_end_at', 'p.cycle_end_at')
                ->whereNotNull('i.finalized_at'));
    }

    private function invoiceQuery(int $merchantId, int $subscriptionId, CarbonImmutable $start, CarbonImmutable $end): Builder
    {
        return Invoice::forMerchant($merchantId)->useWritePdo()->where('subscription_id', $subscriptionId)
            ->where('cycle_start_at', $this->time($start))->where('cycle_end_at', $this->time($end));
    }

    private function readyThrough(): CarbonImmutable
    {
        return Date::now('UTC')->toImmutable()->subHours(config('usage.late_window_hours'));
    }

    private function requireFits(string $value, string $limit): void
    {
        if (BigDecimal::of($value)->isGreaterThan($limit)) {
            throw new OverflowException('A calculated quantity exceeds the invoice storage precision.');
        }
    }

    private function time(CarbonImmutable $value): string
    {
        return $value->utc()->format('Y-m-d H:i:s.u');
    }
}
