<?php

namespace App\Console\Commands;

use App\Enums\SubscriptionStatus;
use App\Models\Subscription;
use App\Services\SubscriptionService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Date;
use Illuminate\Validation\ValidationException;
use Throwable;

final class RollOverSubscriptions extends Command
{
    protected $signature = 'subscriptions:rollover';

    protected $description = 'Advance due subscriptions and apply scheduled plan changes';

    public function handle(SubscriptionService $service): int
    {
        $cutoff = Date::now('UTC')->toImmutable();
        $processed = 0;
        $failed = 0;

        Subscription::query()
            ->where('status', SubscriptionStatus::Active->value)
            ->where('cycle_end_at', '<=', $cutoff->format('Y-m-d H:i:s.u'))
            ->select(['id', 'merchant_id', 'customer_id'])
            ->chunkById(100, function ($subscriptions) use ($service, $cutoff, &$processed, &$failed): void {
                foreach ($subscriptions as $subscription) {
                    try {
                        $processed += (int) $service->rollOver((int) $subscription->merchant_id, $subscription, $cutoff);
                    } catch (ValidationException $exception) {
                        $failed++;
                        $this->error("Subscription {$subscription->id}: ".$exception->getMessage());
                    } catch (Throwable $exception) {
                        $failed++;
                        report($exception);
                        $this->error("Subscription {$subscription->id} could not be advanced.");
                    }
                }
            });

        $this->info("Subscriptions advanced or expired: {$processed}. Failed: {$failed}.");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
