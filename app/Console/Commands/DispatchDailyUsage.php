<?php

namespace App\Console\Commands;

use App\Jobs\AggregateDailyUsageJob;
use App\Models\Merchant;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

final class DispatchDailyUsage extends Command
{
    protected $signature = 'usage:aggregate
        {--merchant= : Limit dispatch to a merchant ID}
        {--date= : Aggregate a UTC date in YYYY-MM-DD format}
        {--reconcile : Dispatch closed dates whose raw event count changed}';

    protected $description = 'Queue daily usage aggregation for a UTC date or reconcile recent closed dates';

    public function handle(): int
    {
        $today = Date::now('UTC')->toImmutable()->startOfDay();
        $yesterday = $today->subDay();
        $date = $this->option('date');
        $merchantOption = $this->option('merchant');
        $reconcile = $this->option('reconcile');
        $validated = Validator::make(['date' => $date, 'merchant' => $merchantOption], [
            'date' => ['nullable', 'date_format:Y-m-d'],
            'merchant' => ['nullable', 'integer', 'min:1'],
        ]);

        if ($validated->fails()) {
            $this->error($validated->errors()->first());

            return self::INVALID;
        }

        $merchantId = $merchantOption === null ? null : (int) $merchantOption;
        if ($merchantId !== null && ! Merchant::query()->useWritePdo()->whereKey($merchantId)->exists()) {
            $this->error('The specified merchant does not exist.');

            return self::INVALID;
        }

        $requested = 0;

        if ($date !== null || ! $reconcile) {
            $requested = $this->requestDate($date ?? $yesterday->toDateString(), $merchantId, $reconcile);
        } else {
            // Keep an extra closed day for arrivals just before a grace window expired.
            $firstDay = $today->subHours(config('usage.late_window_hours'))->startOfDay()->subDay();

            for ($day = $firstDay; $day->lte($yesterday); $day = $day->addDay()) {
                $requested += $this->requestDate($day->toDateString(), $merchantId, true);
            }
        }

        $this->info("Requested daily usage aggregation for {$requested} merchant/date scopes.");

        return self::SUCCESS;
    }

    private function requestDate(string $date, ?int $merchantId, bool $reconcile): int
    {
        if ($merchantId !== null && ! $reconcile) {
            AggregateDailyUsageJob::dispatch($merchantId, $date);

            return 1;
        }

        $requested = 0;
        $events = DB::table('usage_events')->useWritePdo()->where('usage_date', $date)
            ->select('merchant_id')->groupBy('merchant_id');
        if ($merchantId !== null) {
            $events->where('merchant_id', $merchantId);
        }
        if ($reconcile) {
            $events->selectRaw('COUNT(*) AS event_count');
        }

        $events->chunkById(100, function (Collection $scopes) use ($date, $reconcile, &$requested): void {
            $publishedCounts = $reconcile
                ? DB::table('usage_aggregation_scopes')->useWritePdo()->where('usage_date', $date)
                    ->whereIntegerInRaw('merchant_id', $scopes->pluck('merchant_id')->all())
                    ->pluck('source_event_count', 'merchant_id')
                : collect();

            foreach ($scopes as $scope) {
                $published = $publishedCounts->get($scope->merchant_id);
                if ($reconcile && $published !== null && (int) $published === (int) $scope->event_count) {
                    continue;
                }

                AggregateDailyUsageJob::dispatch((int) $scope->merchant_id, $date);
                $requested++;
            }
        }, 'merchant_id');

        return $requested;
    }
}
