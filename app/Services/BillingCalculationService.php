<?php

namespace App\Services;

use App\Exceptions\BillingUsageNotReady;
use App\Models\Customer;
use App\Models\DailyUsageSummary;
use App\Models\Subscription;
use App\Models\SubscriptionPeriod;
use App\Models\UsageEvent;
use Brick\Math\BigDecimal;
use Brick\Math\BigInteger;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;

final class BillingCalculationService
{
    public function calculate(
        int $merchantId,
        int $subscriptionId,
        CarbonImmutable $cycleStart,
        CarbonImmutable $cycleEnd,
    ): array {
        $cycleStart = $cycleStart->utc();
        $cycleEnd = $cycleEnd->utc();

        if ($cycleStart->gte($cycleEnd) || ! $cycleStart->eq($cycleStart->startOfMonth())) {
            throw new DomainException('Supply a positive billing cycle starting at a UTC calendar month boundary.');
        }

        $selected = Subscription::forMerchant($merchantId)->useWritePdo()->findOrFail($subscriptionId, ['id', 'customer_id']);

        return DB::transaction(function () use ($merchantId, $selected, $cycleStart, $cycleEnd): array {
            // Billing, aggregation publication, and ingestion coordinate on this customer.
            Customer::forMerchant($merchantId)->lockForUpdate()->findOrFail($selected->customer_id, ['id']);
            $subscription = Subscription::forMerchant($merchantId)->where('customer_id', $selected->customer_id)
                ->lockForUpdate()->findOrFail($selected->id);

            return $this->calculateCycle($subscription, $cycleStart, $cycleEnd);
        }, 3);
    }

    private function calculateCycle(Subscription $subscription, CarbonImmutable $cycleStart, CarbonImmutable $cycleEnd): array
    {
        $activeStart = $subscription->started_at->max($cycleStart);
        $activeEnd = $subscription->cancelled_at?->min($cycleEnd) ?? $cycleEnd;

        if ($activeStart->gte($activeEnd)) {
            throw new DomainException('The subscription has no active time in the requested cycle.');
        }

        $periods = $subscription->periods()->forMerchant($subscription->merchant_id)
            ->where('effective_from', '<', $this->sqlTime($cycleEnd))
            ->where(fn (Builder $query) => $query->whereNull('effective_to')
                ->orWhere('effective_to', '>', $this->sqlTime($cycleStart)))
            ->orderBy('effective_from')->get();
        $frequency = $periods->first()?->billing_cycle;

        if ($frequency === null || ! $frequency->calendarEnd($cycleStart)->eq($cycleEnd)) {
            throw new DomainException('The requested cycle end does not match the historical billing frequency.');
        }

        $nominalStart = $frequency->calendarStart($cycleStart);
        $nominalDuration = $this->microseconds($nominalStart, $cycleEnd);
        $bounds = [];
        $nextStart = $activeStart;
        $isCurrentCycle = $subscription->cycle_start_at->eq($cycleStart) && $subscription->cycle_end_at->eq($cycleEnd);

        foreach ($periods as $period) {
            $this->requireCycle($period, $cycleStart, $cycleEnd, $nominalStart, $isCurrentCycle);
            $end = $period->effective_to ?? $cycleEnd;

            if ($period->billing_cycle !== $frequency || ! $period->effective_from->eq($nextStart)
                || $end->lte($nextStart) || $end->gt($activeEnd)) {
                throw new DomainException('Pricing periods overlap, leave a gap, or fall outside the billable interval.');
            }

            $bounds[$period->id] = ['start' => $nextStart, 'end' => $end];
            $nextStart = $end;
        }

        if (! $nextStart->eq($activeEnd)) {
            throw new DomainException('Pricing periods do not cover the full billable interval.');
        }

        // A cutoff at the exclusive end plus the grace interval seals the last possible event.
        if (Date::now('UTC')->lt($activeEnd->addHours(config('usage.late_window_hours')))) {
            throw new BillingUsageNotReady('The late-arrival window for this billing interval is still open.');
        }

        $usage = $this->verifiedUsage($subscription, $cycleStart, $cycleEnd, $bounds);

        return $this->breakdown($subscription, $cycleStart, $cycleEnd, $nominalDuration, $periods, $bounds, $usage);
    }

    private function requireCycle(
        SubscriptionPeriod $period,
        CarbonImmutable $cycleStart,
        CarbonImmutable $cycleEnd,
        CarbonImmutable $nominalStart,
        bool $isCurrentCycle,
    ): void {
        if ($period->effective_to === null && ! $isCurrentCycle) {
            throw new DomainException('An open pricing period can bill only its recorded current cycle.');
        }

        if ($period->cycle_start_at === null && $period->cycle_end_at === null && $nominalStart->eq($cycleStart)) {
            return;
        }

        if (! $period->cycle_start_at?->eq($cycleStart) || ! $period->cycle_end_at?->eq($cycleEnd)) {
            throw new DomainException('Pricing periods must belong to the requested cycle. Legacy transition bounds require review.');
        }
    }

    /** @return array<int, BigInteger> */
    private function verifiedUsage(
        Subscription $subscription,
        CarbonImmutable $cycleStart,
        CarbonImmutable $cycleEnd,
        array $bounds,
    ): array {
        $dates = [$cycleStart->toDateString(), $cycleEnd->subMicrosecond()->toDateString()];
        $subscriptionKey = ['customer_id' => $subscription->customer_id, 'subscription_id' => $subscription->id];

        $summaries = DailyUsageSummary::forMerchant($subscription->merchant_id)->where($subscriptionKey)
            ->whereBetween('usage_date', $dates)->toBase()
            ->get(['subscription_period_id', 'usage_date', 'total_units', 'event_count'])
            ->keyBy(fn ($row): string => $row->subscription_period_id.':'.$row->usage_date);

        // Use raw totals only to attest freshness. Charges use the matching daily summary values.
        $raw = UsageEvent::forMerchant($subscription->merchant_id)->where($subscriptionKey)
            ->whereBetween('usage_date', $dates)->toBase()
            ->select(['subscription_period_id', 'usage_date'])
            ->selectRaw('COUNT(*) AS event_count, SUM(units) AS total_units, MIN(occurred_at) AS first_event, MAX(occurred_at) AS last_event')
            ->groupBy('subscription_period_id', 'usage_date')->get();

        $usage = [];
        $staleDates = [];
        foreach ($raw as $bucket) {
            $id = $bucket->subscription_period_id;
            $key = $id.':'.$bucket->usage_date;
            $bound = $bounds[$id] ?? null;
            $summary = $summaries->pull($key);
            $first = CarbonImmutable::parse($bucket->first_event, 'UTC');
            $last = CarbonImmutable::parse($bucket->last_event, 'UTC');

            if ($bound === null || $first->lt($bound['start']) || $last->gte($bound['end'])
                || $first->toDateString() !== $bucket->usage_date || $last->toDateString() !== $bucket->usage_date) {
                throw new BillingUsageNotReady("Usage bucket {$key} contains an event outside its pricing period or UTC date.");
            }

            if ($summary === null || (string) $summary->event_count !== (string) $bucket->event_count
                || (string) $summary->total_units !== (string) $bucket->total_units) {
                $staleDates[$bucket->usage_date] = true;

                continue;
            }

            $usage[$id] = ($usage[$id] ?? BigInteger::zero())->plus((string) $summary->total_units);
        }

        if ($summaries->isNotEmpty()) {
            throw new BillingUsageNotReady('A daily summary has no matching raw usage. Review source retention before billing.');
        }

        if ($staleDates !== []) {
            throw new BillingUsageNotReady(
                'One or more usage buckets are missing or stale. Run daily aggregation and retry.',
                array_keys($staleDates),
            );
        }

        return $usage;
    }

    private function breakdown(
        Subscription $subscription,
        CarbonImmutable $cycleStart,
        CarbonImmutable $cycleEnd,
        int $nominalDuration,
        Collection $periods,
        array $bounds,
        array $usage,
    ): array {
        $lines = [];
        $baseTotal = BigDecimal::of('0.00');
        $overageTotal = BigDecimal::of('0.00');
        $usageTotal = BigInteger::zero();

        foreach ($periods as $period) {
            $bound = $bounds[$period->id];
            $lineUsage = $usage[$period->id] ?? BigInteger::zero();
            $amounts = BillingPeriodAmounts::calculate(
                $period->base_price,
                (string) $period->getRawOriginal('included_units'),
                $period->overage_rate,
                (string) $lineUsage,
                $this->microseconds($bound['start'], $bound['end']),
                $nominalDuration,
            );
            $lines[] = [
                'subscription_period_id' => $period->id,
                'plan_id' => (int) $period->plan_id,
                'plan_name' => $period->plan_name,
                'billing_cycle' => $period->billing_cycle->value,
                'period_start_at' => $this->isoTime($bound['start']),
                'period_end_at' => $this->isoTime($bound['end']),
            ] + $amounts;

            $baseTotal = $baseTotal->plus($amounts['prorated_base_amount']);
            $overageTotal = $overageTotal->plus($amounts['overage_amount']);
            $usageTotal = $usageTotal->plus($lineUsage);
        }

        return [
            'merchant_id' => (int) $subscription->merchant_id,
            'customer_id' => (int) $subscription->customer_id,
            'subscription_id' => $subscription->id,
            'cycle_start_at' => $this->isoTime($cycleStart),
            'cycle_end_at' => $this->isoTime($cycleEnd),
            'currency' => 'INR',
            'periods' => $lines,
            'total_usage_units' => (string) $usageTotal,
            'total_base_amount' => (string) $baseTotal,
            'total_overage_amount' => (string) $overageTotal,
            'total_amount' => (string) $baseTotal->plus($overageTotal),
        ];
    }

    private function microseconds(CarbonImmutable $start, CarbonImmutable $end): int
    {
        return ($end->getTimestamp() - $start->getTimestamp()) * 1_000_000
            + (int) $end->format('u') - (int) $start->format('u');
    }

    private function sqlTime(CarbonImmutable $date): string
    {
        return $date->format('Y-m-d H:i:s.u');
    }

    private function isoTime(CarbonImmutable $date): string
    {
        return $date->format('Y-m-d\TH:i:s.u\Z');
    }
}
