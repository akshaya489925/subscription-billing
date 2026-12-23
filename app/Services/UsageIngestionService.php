<?php

namespace App\Services;

use App\Enums\SubscriptionStatus;
use App\Models\Customer;
use App\Models\UsageEvent;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use stdClass;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

final class UsageIngestionService
{
    /** @return array{event: UsageEvent, duplicate: bool} */
    public function ingest(int $merchantId, string $eventId, int $customerId, int $units, CarbonImmutable $occurredAt): array
    {
        $occurredAt = $occurredAt->utc();
        $timestamp = $occurredAt->format('Y-m-d H:i:s.u');
        $existing = $this->findEvent($merchantId, $eventId);

        if ($existing !== null) {
            return $this->replay($existing, $customerId, $units, $timestamp);
        }

        $this->requireEligibleTimestamp($occurredAt);

        try {
            $event = DB::transaction(function () use ($merchantId, $eventId, $customerId, $units, $occurredAt, $timestamp): UsageEvent {
                // Coordinate with subscription transitions and the future cycle finalizer.
                $customer = Customer::forMerchant($merchantId)->where('status', true)
                    ->sharedLock()->find($customerId, ['id']);
                abort_if($customer === null, 403, 'The customer is unavailable to this merchant.');
                // Time spent waiting for the customer lock cannot extend the acceptance window.
                $this->requireEligibleTimestamp($occurredAt);

                $period = $this->resolvePeriod($merchantId, $customerId, $timestamp);
                $finalized = DB::table('invoices')->where('subscription_id', $period->subscription_id)
                    ->where('cycle_start_at', '<=', $timestamp)->where('cycle_end_at', '>', $timestamp)->exists();

                if ($finalized) {
                    throw new ConflictHttpException('The billing cycle for this event is finalized.');
                }

                $event = new UsageEvent([
                    'event_id' => $eventId,
                    'units' => $units,
                    'occurred_at' => $occurredAt,
                    'usage_date' => $occurredAt->toDateString(),
                ]);
                $event->forceFill([
                    'merchant_id' => $merchantId,
                    'customer_id' => $customerId,
                    'subscription_id' => $period->subscription_id,
                    'subscription_period_id' => $period->id,
                ])->save();

                return $event;
            }, 3);
        } catch (UniqueConstraintViolationException $exception) {
            // A committed winner can be read on a fresh write-connection snapshot.
            $existing = $this->findEvent($merchantId, $eventId);

            if ($existing === null) {
                throw $exception;
            }

            return $this->replay($existing, $customerId, $units, $timestamp);
        }

        return ['event' => $event, 'duplicate' => false];
    }

    private function findEvent(int $merchantId, string $eventId): ?UsageEvent
    {
        return UsageEvent::forMerchant($merchantId)->useWritePdo()->where('event_id', $eventId)->first();
    }

    /** @return array{event: UsageEvent, duplicate: true} */
    private function replay(UsageEvent $event, int $customerId, int $units, string $timestamp): array
    {
        if ((int) $event->customer_id !== $customerId || $event->units !== $units
            || $event->occurred_at->format('Y-m-d H:i:s.u') !== $timestamp) {
            throw new ConflictHttpException('This event ID is already associated with different usage data.');
        }

        return ['event' => $event, 'duplicate' => true];
    }

    private function resolvePeriod(int $merchantId, int $customerId, string $timestamp): stdClass
    {
        $periods = DB::table('subscriptions as s')
            ->join('subscription_periods as p', 'p.subscription_id', '=', 's.id')
            ->where('s.merchant_id', $merchantId)
            ->where('s.customer_id', $customerId)
            ->where('s.started_at', '<=', $timestamp)
            ->where(fn ($query) => $query->whereNull('s.cancelled_at')->orWhere('s.cancelled_at', '>', $timestamp))
            ->where('p.effective_from', '<=', $timestamp)
            ->where(fn ($query) => $query->whereNull('p.cycle_start_at')->orWhere('p.cycle_start_at', '<=', $timestamp))
            ->where(fn ($query) => $query->whereNull('p.cycle_end_at')->orWhere('p.cycle_end_at', '>', $timestamp))
            ->where(fn ($query) => $query
                ->where('p.effective_to', '>', $timestamp)
                ->orWhere(fn ($open) => $open->whereNull('p.effective_to')
                    ->where('s.status', SubscriptionStatus::Active->value)
                    ->where('s.cycle_start_at', '<=', $timestamp)
                    ->where('s.cycle_end_at', '>', $timestamp)))
            ->limit(2)
            ->get(['p.id', 'p.subscription_id']);

        if ($periods->count() !== 1) {
            $this->rejectTimestamp('The occurrence timestamp does not match exactly one valid subscription period.');
        }

        return $periods->first();
    }

    private function rejectTimestamp(string $message): never
    {
        throw ValidationException::withMessages(['occurred_at' => $message]);
    }

    private function requireEligibleTimestamp(CarbonImmutable $occurredAt): void
    {
        $now = Date::now('UTC')->toImmutable();
        if ($occurredAt->gt($now)) {
            $this->rejectTimestamp('The occurrence timestamp cannot be in the future.');
        }

        if ($occurredAt->lt($now->subHours(config('usage.late_window_hours')))) {
            $this->rejectTimestamp('The occurrence timestamp is outside the accepted late-arrival window.');
        }
    }
}
