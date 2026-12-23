<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use OverflowException;
use RuntimeException;

final class UsageAggregationService
{
    private const WRITE_BATCH_SIZE = 100;

    /** @return array{source_events: int, summaries_written: int, finalized_groups: int} */
    public function aggregate(int $merchantId, string $usageDate): array
    {
        if (! preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $usageDate, $parts)
            || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            throw new InvalidArgumentException('The aggregation date must be a valid UTC calendar date.');
        }

        return DB::transaction(function () use ($merchantId, $usageDate): array {
            // Lock before reading source data so a waiting attempt starts with a fresh snapshot.
            $key = ['merchant_id' => $merchantId, 'usage_date' => $usageDate];
            DB::table('usage_aggregation_scopes')->upsert([$key], ['merchant_id', 'usage_date'], ['usage_date']);
            $scope = DB::table('usage_aggregation_scopes')->where($key)->lockForUpdate()->firstOrFail();

            $events = DB::table('usage_events')->where($key);
            $highWaterId = $events->max('id');
            $count = 0;

            if ($highWaterId !== null) {
                $events->where('id', '<=', $highWaterId);
                (clone $events)->select(['id', 'customer_id', 'subscription_id', 'subscription_period_id', 'units'])
                    ->chunkById(max(1, config('usage.aggregation_chunk_size')), function (Collection $chunk) use ($scope, &$count): void {
                        $count += $chunk->count();
                        $this->accumulate($scope->id, $chunk);
                    });

                // Also protects against a scan straddling commits on READ COMMITTED databases.
                if ($count !== $events->count()) {
                    throw new RuntimeException('Usage changed within the aggregation range. Retry from the beginning.');
                }
            }

            if ($scope->source_event_count !== null && $count < (int) $scope->source_event_count) {
                throw new RuntimeException('Raw usage for this date is incomplete. Existing summaries were retained.');
            }

            [$written, $finalized] = $this->publish($scope->id, $merchantId, $usageDate);
            DB::table('usage_aggregation_staging')->where('scope_id', $scope->id)->delete();
            DB::table('usage_aggregation_scopes')->where('id', $scope->id)->update([
                'source_event_count' => $count,
                'completed_at' => Date::now('UTC')->format('Y-m-d H:i:s.u'),
            ]);

            return ['source_events' => $count, 'summaries_written' => $written, 'finalized_groups' => $finalized];
        }, 3);
    }

    private function accumulate(int $scopeId, Collection $events): void
    {
        $groups = [];
        foreach ($events as $event) {
            $periodId = $event->subscription_period_id;
            $units = filter_var($event->units, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
            if ($units === false) {
                throw new OverflowException('A usage event exceeds the supported signed 64-bit total.');
            }

            $groups[$periodId] ??= [
                'scope_id' => $scopeId,
                'subscription_period_id' => $periodId,
                'customer_id' => $event->customer_id,
                'subscription_id' => $event->subscription_id,
                'total_units' => 0,
                'event_count' => 0,
            ];

            $groups[$periodId]['total_units'] = $this->addUnits($groups[$periodId]['total_units'], $units);
            $groups[$periodId]['event_count']++;
        }

        $staged = DB::table('usage_aggregation_staging')->where('scope_id', $scopeId)
            ->whereIntegerInRaw('subscription_period_id', array_keys($groups))
            ->get(['subscription_period_id', 'total_units', 'event_count'])->keyBy('subscription_period_id');

        foreach ($staged as $periodId => $partial) {
            $groups[$periodId]['total_units'] = $this->addUnits($groups[$periodId]['total_units'], (int) $partial->total_units);
            $groups[$periodId]['event_count'] += (int) $partial->event_count;
        }

        $batchSize = DB::connection()->getDriverName() === 'sqlite' ? self::WRITE_BATCH_SIZE : 1000;
        foreach (array_chunk($groups, $batchSize) as $rows) {
            DB::table('usage_aggregation_staging')->upsert(
                $rows,
                ['scope_id', 'subscription_period_id'],
                ['total_units', 'event_count'],
            );
        }
    }

    /** @return array{int, int} */
    private function publish(int $scopeId, int $merchantId, string $usageDate): array
    {
        $written = 0;
        $finalized = 0;
        $dayStart = $usageDate.' 00:00:00.000000';
        $dayEnd = CarbonImmutable::parse($usageDate, 'UTC')->addDay()->format('Y-m-d H:i:s.u');
        $writtenAt = Date::now('UTC')->toDateTimeString();

        DB::table('usage_aggregation_staging')->where('scope_id', $scopeId)
            ->chunkById(self::WRITE_BATCH_SIZE, function (Collection $groups) use ($merchantId, $usageDate, $dayStart, $dayEnd, $writtenAt, &$written, &$finalized): void {
                // The finalizer takes the same customer lock exclusively before issuing an invoice.
                DB::table('customers')->where('merchant_id', $merchantId)
                    ->whereIntegerInRaw('id', $groups->pluck('customer_id')->unique()->all())
                    ->orderBy('id')->sharedLock()->get(['id']);

                $invoiced = DB::table('invoices')->where('merchant_id', $merchantId)
                    ->whereIntegerInRaw('subscription_id', $groups->pluck('subscription_id')->unique()->all())
                    ->where('cycle_start_at', '<', $dayEnd)->where('cycle_end_at', '>', $dayStart)
                    ->sharedLock()->pluck('subscription_id')->flip();

                $existing = DB::table('daily_usage_summaries')->where('merchant_id', $merchantId)
                    ->where('usage_date', $usageDate)
                    ->whereIntegerInRaw('subscription_period_id', $groups->pluck('subscription_period_id')->all())
                    ->get(['subscription_period_id', 'total_units', 'event_count'])->keyBy('subscription_period_id');

                $rows = [];
                foreach ($groups as $group) {
                    if ($invoiced->has($group->subscription_id)) {
                        $finalized++;

                        continue;
                    }

                    $previous = $existing->get($group->subscription_period_id);
                    if ($previous !== null && (string) $previous->total_units === (string) $group->total_units
                        && (string) $previous->event_count === (string) $group->event_count) {
                        continue;
                    }

                    $rows[] = [
                        'merchant_id' => $merchantId,
                        'customer_id' => $group->customer_id,
                        'subscription_id' => $group->subscription_id,
                        'subscription_period_id' => $group->subscription_period_id,
                        'usage_date' => $usageDate,
                        'total_units' => $group->total_units,
                        'event_count' => $group->event_count,
                        'created_at' => $writtenAt,
                        'updated_at' => $writtenAt,
                    ];
                }

                if ($rows !== []) {
                    DB::table('daily_usage_summaries')->upsert(
                        $rows,
                        ['subscription_period_id', 'usage_date'],
                        ['total_units', 'event_count', 'updated_at'],
                    );
                    $written += count($rows);
                }
            }, 'subscription_period_id');

        return [$written, $finalized];
    }

    private function addUnits(int $total, int $units): int
    {
        if ($total > PHP_INT_MAX - $units) {
            throw new OverflowException('A daily usage total exceeds the supported signed 64-bit range.');
        }

        return $total + $units;
    }
}
