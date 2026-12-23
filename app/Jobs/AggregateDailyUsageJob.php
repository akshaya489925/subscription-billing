<?php

namespace App\Jobs;

use App\Services\UsageAggregationService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

final class AggregateDailyUsageJob implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 4;

    public int $timeout = 300;

    public int $uniqueFor = 3600;

    public function __construct(public readonly int $merchantId, public readonly string $usageDate) {}

    public function uniqueId(): string
    {
        return "{$this->merchantId}:{$this->usageDate}";
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [30, 120, 300];
    }

    public function handle(UsageAggregationService $aggregation): void
    {
        $aggregation->aggregate($this->merchantId, $this->usageDate);
    }

    public function failed(?Throwable $exception): void
    {
        Log::error('Daily usage aggregation failed.', [
            'merchant_id' => $this->merchantId,
            'usage_date' => $this->usageDate,
            'exception_type' => $exception === null ? null : $exception::class,
        ]);
    }
}
