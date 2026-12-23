<?php

namespace App\Services;

use App\Enums\SubscriptionStatus;
use App\Models\DailyUsageSummary;
use App\Models\SubscriptionPeriod;
use Brick\Math\BigDecimal;
use Brick\Math\BigInteger;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Query\JoinClause;

final class MerchantDashboard
{
    public function summarize(int $merchantId, CarbonImmutable $now): array
    {
        $cutoff = $now->startOfDay();
        $month = $cutoff->startOfMonth();
        $previous = $month->subMonth();
        $comparisonDays = min($cutoff->day - 1, $previous->daysInMonth);
        $currentCompareEnd = $month->addDays($comparisonDays);
        $previousCompareEnd = $previous->addDays($comparisonDays);
        $monthDate = $month->toDateString();
        $previousDate = $previous->toDateString();
        $previousCompareDate = $previousCompareEnd->toDateString();
        $currentCompareDate = $currentCompareEnd->toDateString();
        $trendStart = $cutoff->subDays(30);
        $trend = [];
        for ($day = $trendStart; $day->lt($cutoff); $day = $day->addDay()) {
            $trend[$day->toDateString()] = BigInteger::zero();
        }

        $customers = [];
        $summaries = DailyUsageSummary::forMerchant($merchantId)
            ->join('customers', function (JoinClause $join): void {
                $join->on('customers.id', 'daily_usage_summaries.customer_id')
                    ->on('customers.merchant_id', 'daily_usage_summaries.merchant_id');
            })
            ->where(function (Builder $query) use ($previous, $previousCompareEnd, $month, $trendStart, $cutoff): void {
                $query->where(fn (Builder $range) => $range->where('usage_date', '>=', $previous->toDateString())
                    ->where('usage_date', '<', $previousCompareEnd->toDateString()))
                    ->orWhere(fn (Builder $range) => $range->where('usage_date', '>=', $month->min($trendStart)->toDateString())
                        ->where('usage_date', '<', $cutoff->toDateString()));
            })
            ->toBase()->select('customer_id', 'customers.name', 'usage_date', 'total_units')->cursor();

        foreach ($summaries as $row) {
            if (isset($trend[$row->usage_date])) {
                $trend[$row->usage_date] = $trend[$row->usage_date]->plus((string) $row->total_units);
            }

            $isCurrent = $row->usage_date >= $monthDate;
            if (! $isCurrent && ($row->usage_date < $previousDate || $row->usage_date >= $previousCompareDate)) {
                continue;
            }

            $id = (int) $row->customer_id;
            $customers[$id] ??= [
                'customer_id' => $id,
                'customer_name' => $row->name,
                'total' => BigInteger::zero(),
                'current' => BigInteger::zero(),
                'previous' => BigInteger::zero(),
            ];

            if ($isCurrent) {
                $customers[$id]['total'] = $customers[$id]['total']->plus((string) $row->total_units);
            }

            if ($row->usage_date < $currentCompareDate) {
                $key = $isCurrent ? 'current' : 'previous';
                $customers[$id][$key] = $customers[$id][$key]->plus((string) $row->total_units);
            }
        }

        $ranking = collect($customers)->filter(fn (array $row) => $row['total']->isPositive())
            ->sort(fn (array $a, array $b) => $b['total']->compareTo($a['total']) ?: $a['customer_id'] <=> $b['customer_id'])
            ->take(5)->values()
            ->map(fn (array $row) => [
                'customer_id' => $row['customer_id'],
                'customer_name' => $row['customer_name'],
                'total_usage' => (string) $row['total'],
            ]);

        ksort($customers);
        $risk = [];
        foreach ($customers as $row) {
            if ($row['current']->multipliedBy(2)->isLessThan($row['previous'])) {
                $risk[] = [
                    'customer_id' => $row['customer_id'],
                    'customer_name' => $row['customer_name'],
                    'previous_month_usage' => (string) $row['previous'],
                    'current_month_usage' => (string) $row['current'],
                    'percentage_decrease' => (string) $row['previous']->minus($row['current'])->multipliedBy(100)
                        ->toBigDecimal()->dividedBy($row['previous'], 2, RoundingMode::HALF_UP),
                ];
            }
        }

        $cycle = $this->currentCycles($merchantId, $now, $cutoff);

        return [
            'merchant_id' => $merchantId,
            'usage_window' => ['start' => $month->toDateString(), 'end_exclusive' => $cutoff->toDateString()],
            'churn_comparison' => [
                'days' => $comparisonDays,
                'current_start' => $month->toDateString(),
                'current_end_exclusive' => $currentCompareEnd->toDateString(),
                'previous_start' => $previous->toDateString(),
                'previous_end_exclusive' => $previousCompareEnd->toDateString(),
            ],
            'top_customers' => $ranking,
            'current_cycle_usage' => ['total_units' => $cycle['usage'], 'included_units' => $cycle['allowance']],
            'projected_overage_revenue' => ['amount' => $cycle['overage'], 'currency' => 'INR'],
            'active_plans' => $this->activePlans($merchantId),
            'daily_usage_trend' => array_map(
                fn (string $date, BigInteger $units) => ['date' => $date, 'total_units' => (string) $units],
                array_keys($trend),
                array_values($trend),
            ),
            'churn_risk' => $risk,
            'system_status' => [
                'cache_store' => config('cache.default'),
                'plan_cache_ttl_seconds' => (int) config('cache.plan_ttl'),
                'aggregation_chunk_size' => max(1, config('usage.aggregation_chunk_size')),
                'usage_requests_per_minute' => max(1, config('usage.requests_per_minute')),
            ],
        ];
    }

    private function currentCycles(int $merchantId, CarbonImmutable $now, CarbonImmutable $cutoff): array
    {
        $timestamp = $now->format('Y-m-d H:i:s.u');
        $periods = SubscriptionPeriod::forMerchant($merchantId)
            ->join('subscriptions', function (JoinClause $join): void {
                $join->on('subscriptions.id', 'subscription_periods.subscription_id')
                    ->on('subscriptions.merchant_id', 'subscription_periods.merchant_id');
            })
            ->where('subscriptions.merchant_id', $merchantId)
            ->where('subscriptions.cycle_start_at', '<=', $timestamp)
            ->where('subscriptions.cycle_end_at', '>', $timestamp)
            ->whereColumn('subscription_periods.effective_from', '<', 'subscriptions.cycle_end_at')
            ->where(fn (Builder $query) => $query->whereNull('subscription_periods.effective_to')
                ->orWhereColumn('subscription_periods.effective_to', '>', 'subscriptions.cycle_start_at'))
            ->select('subscription_periods.*', 'subscriptions.cycle_start_at as current_cycle_start',
                'subscriptions.cycle_end_at as current_cycle_end', 'subscriptions.cancelled_at')
            ->withCasts([
                'current_cycle_start' => 'immutable_datetime',
                'current_cycle_end' => 'immutable_datetime',
                'cancelled_at' => 'immutable_datetime',
            ])
            ->with(['dailyUsageSummaries' => fn (HasMany $query) => $query->forMerchant($merchantId)
                ->where('usage_date', '<', $cutoff->toDateString())
                ->select('subscription_period_id', 'usage_date', 'total_units')])
            ->lazyById(200, 'subscription_periods.id', 'id');

        $total = BigDecimal::of('0.00');
        $totalUsage = BigInteger::zero();
        $totalAllowance = BigDecimal::zero();
        foreach ($periods as $period) {
            $start = $period->effective_from->max($period->current_cycle_start);
            $end = $period->current_cycle_end->min($period->effective_to ?? $period->current_cycle_end);
            if ($period->cancelled_at !== null) {
                $end = $end->min($period->cancelled_at);
            }

            $duration = (int) $start->diffInMicroseconds($end);
            if ($duration <= 0) {
                continue;
            }

            $observed = (int) $start->diffInMicroseconds($end->min($cutoff));
            $usage = BigInteger::zero();
            $startDate = $start->toDateString();
            foreach ($period->dailyUsageSummaries as $summary) {
                if ($summary->getRawOriginal('usage_date') >= $startDate) {
                    $usage = $usage->plus((string) $summary->getRawOriginal('total_units'));
                }
            }

            $nominalStart = $period->billing_cycle->calendarStart($period->current_cycle_start);
            $nominalDuration = (int) $nominalStart->diffInMicroseconds($period->current_cycle_end);
            $projectedUsage = $observed > 0
                ? $usage->multipliedBy($duration)->toBigDecimal()->dividedBy($observed, 0, RoundingMode::HALF_UP)
                : BigDecimal::zero();
            $amounts = BillingPeriodAmounts::calculate(
                $period->base_price,
                (string) $period->getRawOriginal('included_units'),
                $period->overage_rate,
                (string) $projectedUsage,
                $duration,
                $nominalDuration,
            );
            $total = $total->plus($amounts['overage_amount']);
            $totalUsage = $totalUsage->plus($usage);
            $totalAllowance = $totalAllowance->plus($amounts['prorated_included_units']);
        }

        return ['usage' => (string) $totalUsage, 'allowance' => (string) $totalAllowance->stripTrailingZeros(), 'overage' => (string) $total];
    }

    private function activePlans(int $merchantId): array
    {
        return SubscriptionPeriod::forMerchant($merchantId)
            ->join('subscriptions', 'subscriptions.id', '=', 'subscription_periods.subscription_id')
            ->where('subscriptions.merchant_id', $merchantId)
            ->where('subscriptions.status', SubscriptionStatus::Active->value)
            ->whereNull('subscription_periods.effective_to')
            ->toBase()
            ->select('subscription_periods.plan_id', 'plan_name', 'billing_cycle')
            ->selectRaw('COUNT(*) AS subscription_count')
            ->groupBy('subscription_periods.plan_id', 'plan_name', 'billing_cycle')
            ->orderByDesc('subscription_count')->orderBy('plan_name')->orderBy('billing_cycle')->orderBy('subscription_periods.plan_id')
            ->get()->all();
    }
}
