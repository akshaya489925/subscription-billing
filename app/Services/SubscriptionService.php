<?php

namespace App\Services;

use App\Enums\PlanChangeStatus;
use App\Enums\SubscriptionStatus;
use App\Models\Customer;
use App\Models\Merchant;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\SubscriptionPeriod;
use App\Models\SubscriptionPlanChange;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class SubscriptionService
{
    public function create(int $merchantId, int $customerId, int $planId): Subscription
    {
        return DB::transaction(function () use ($merchantId, $customerId, $planId): Subscription {
            $merchant = Merchant::query()->sharedLock()->findOrFail($merchantId);
            $this->requireActiveMerchant($merchant);

            $customer = Customer::forMerchant($merchantId)->lockForUpdate()->find($customerId);
            if (! $customer?->status) {
                $this->reject('customer_id', 'Choose an active customer from this merchant.');
            }

            $existing = Subscription::forMerchant($merchantId)->where('customer_id', $customerId)
                ->where('status', SubscriptionStatus::Active->value)->lockForUpdate()->first(['id']);
            if ($existing !== null) {
                $this->reject('customer_id', 'This customer already has an active subscription.');
            }

            $plan = $this->activePlan($merchantId, $planId);
            if ($plan === null) {
                $this->reject('plan_id', 'Choose an active plan from this merchant.');
            }

            $now = $this->now();
            $subscription = new Subscription([
                'started_at' => $now,
                'cycle_start_at' => $plan->billing_cycle->calendarStart($now),
                'cycle_end_at' => $plan->billing_cycle->calendarEnd($now),
                'status' => SubscriptionStatus::Active,
            ]);
            $subscription->merchant()->associate($merchant);
            $subscription->customer()->associate($customer);
            $subscription->plan()->associate($plan);

            try {
                $subscription->save();
            } catch (UniqueConstraintViolationException) {
                $this->reject('customer_id', 'This customer already has an active subscription.');
            }

            $this->openPeriod($subscription, $plan, $now);

            return $subscription;
        }, 3);
    }

    public function changePlan(int $merchantId, Subscription $selected, int $planId): ?SubscriptionPlanChange
    {
        return DB::transaction(function () use ($merchantId, $selected, $planId): ?SubscriptionPlanChange {
            [$merchant, $customer, $subscription] = $this->lockSubscription($merchantId, $selected);
            $this->requireActiveMerchant($merchant);

            if (! $customer->status) {
                $this->reject('plan_id', 'This customer is inactive.');
            }

            $now = $this->now();
            $this->advanceCycles($merchant, $customer, $subscription, $now);
            $this->requireActiveSubscription($subscription);
            $plan = $this->activePlan($merchantId, $planId);

            if ($plan === null) {
                $this->reject('plan_id', 'Choose an active plan from this merchant.');
            }

            if ($plan->id === (int) $subscription->plan_id) {
                $this->reject('plan_id', 'Choose a plan different from the current plan.');
            }

            $period = $this->currentPeriod($subscription);
            $pending = $this->pendingChange($subscription);

            if ($plan->billing_cycle !== $period->billing_cycle) {
                if ($pending !== null && (int) $pending->plan_id === $plan->id && $pending->billing_cycle === $plan->billing_cycle) {
                    return $pending;
                }

                $this->resolveChange($pending, PlanChangeStatus::Superseded, $now);
                $change = $subscription->scheduledPlanChanges()->make([
                    'plan_name' => $plan->name,
                    'billing_cycle' => $plan->billing_cycle,
                    'status' => PlanChangeStatus::Scheduled,
                    'requested_at' => $now,
                    'effective_at' => $subscription->cycle_end_at,
                ]);
                $change->forceFill(['merchant_id' => $merchantId]);
                $change->plan()->associate($plan);
                $change->save();

                return $change;
            }

            $this->closePeriod($subscription, $period, $now);
            $this->resolveChange($pending, PlanChangeStatus::Superseded, $now);
            $subscription->plan()->associate($plan);
            $subscription->save();
            $this->openPeriod($subscription, $plan, $now);

            return null;
        }, 3);
    }

    public function cancel(int $merchantId, Subscription $selected): Subscription
    {
        return DB::transaction(function () use ($merchantId, $selected): Subscription {
            [$merchant, $customer, $subscription] = $this->lockSubscription($merchantId, $selected);
            $this->requireActiveMerchant($merchant);

            if ($subscription->status !== SubscriptionStatus::Active) {
                return $subscription;
            }

            $now = $this->now();
            $this->advanceCycles($merchant, $customer, $subscription, $now, includeBoundary: false);
            if ($subscription->status === SubscriptionStatus::Expired) {
                return $subscription;
            }

            $this->closePeriod($subscription, $this->currentPeriod($subscription), $now);
            $this->resolveChange($this->pendingChange($subscription), PlanChangeStatus::Cancelled, $now);
            $subscription->update(['status' => SubscriptionStatus::Cancelled, 'cancelled_at' => $now]);

            return $subscription;
        }, 3);
    }

    public function rollOver(int $merchantId, Subscription $selected, CarbonImmutable $cutoff): bool
    {
        return DB::transaction(function () use ($merchantId, $selected, $cutoff): bool {
            [$merchant, $customer, $subscription] = $this->lockSubscription($merchantId, $selected);

            return $this->advanceCycles($merchant, $customer, $subscription, $cutoff->utc());
        }, 3);
    }

    private function advanceCycles(
        Merchant $merchant,
        Customer $customer,
        Subscription $subscription,
        CarbonImmutable $through,
        bool $includeBoundary = true,
    ): bool {
        $advanced = false;

        while ($subscription->status === SubscriptionStatus::Active
            && ($includeBoundary ? $subscription->cycle_end_at->lte($through) : $subscription->cycle_end_at->lt($through))) {
            $boundary = $subscription->cycle_end_at;
            $period = $this->currentPeriod($subscription);
            $pending = $this->pendingChange($subscription);
            $this->closePeriod($subscription, $period, $boundary);

            $plan = null;
            $appliesPending = false;

            if ($merchant->status && $customer->status) {
                if ($pending !== null && $pending->effective_at->lte($boundary)) {
                    $target = $this->activePlan($merchant->id, (int) $pending->plan_id);
                    if ($target !== null && $target->billing_cycle === $pending->billing_cycle) {
                        $plan = $target;
                        $appliesPending = true;
                    }
                }

                $plan ??= $this->activePlan($merchant->id, (int) $subscription->plan_id);
            }

            $this->resolveChange($pending, $appliesPending ? PlanChangeStatus::Applied : PlanChangeStatus::Skipped, $boundary);
            $advanced = true;

            if ($plan === null) {
                $subscription->update(['status' => SubscriptionStatus::Expired]);
                break;
            }

            $subscription->plan()->associate($plan);
            $subscription->fill([
                'cycle_start_at' => $boundary,
                'cycle_end_at' => $plan->billing_cycle->calendarEnd($boundary),
            ])->save();

            $this->openPeriod($subscription, $plan, $boundary);
        }

        return $advanced;
    }

    /** @return array{Merchant, Customer, Subscription} */
    private function lockSubscription(int $merchantId, Subscription $selected): array
    {
        $merchant = Merchant::query()->sharedLock()->findOrFail($merchantId);
        $customer = Customer::forMerchant($merchantId)->lockForUpdate()->findOrFail($selected->customer_id);
        $subscription = Subscription::forMerchant($merchantId)
            ->where('customer_id', $customer->id)->lockForUpdate()->findOrFail($selected->id);

        return [$merchant, $customer, $subscription];
    }

    private function activePlan(int $merchantId, int $planId): ?Plan
    {
        return Plan::forMerchant($merchantId)->where('is_active', true)->sharedLock()->find($planId);
    }

    private function currentPeriod(Subscription $subscription): SubscriptionPeriod
    {
        $period = $subscription->periods()->whereNull('effective_to')->lockForUpdate()->first();

        if ($period === null) {
            $this->reject('subscription', 'The active subscription has no open pricing period.');
        }

        return $period;
    }

    private function closePeriod(Subscription $subscription, SubscriptionPeriod $period, CarbonImmutable $at): void
    {
        if ($period->effective_from->gte($at)) {
            $this->reject('subscription', 'The closing time must be after the current period start. Refresh and try again.');
        }

        $overlap = $subscription->periods()->whereKeyNot($period->id)
            ->where('effective_from', '<', $this->timestamp($at))
            ->where(fn (Builder $query) => $query->whereNull('effective_to')
                ->orWhere('effective_to', '>', $this->timestamp($period->effective_from)))
            ->lockForUpdate()->first(['id']);

        if ($overlap !== null) {
            $this->reject('subscription', 'Existing pricing periods overlap and must be reviewed before making changes.');
        }

        $period->update(['effective_to' => $at]);
    }

    private function openPeriod(Subscription $subscription, Plan $plan, CarbonImmutable $at): void
    {
        $overlap = $subscription->periods()
            ->where(fn (Builder $query) => $query->whereNull('effective_to')
                ->orWhere('effective_to', '>', $this->timestamp($at)))
            ->lockForUpdate()->first(['id']);

        if ($overlap !== null) {
            $this->reject('subscription', 'The requested change overlaps an existing pricing period.');
        }

        $period = $subscription->periods()->make([
            'plan_name' => $plan->name,
            'base_price' => $plan->base_price,
            'included_units' => $plan->included_units,
            'overage_rate' => $plan->overage_rate,
            'billing_cycle' => $plan->billing_cycle,
            'cycle_start_at' => $subscription->cycle_start_at,
            'cycle_end_at' => $subscription->cycle_end_at,
            'effective_from' => $at,
        ]);
        $period->forceFill(['merchant_id' => $subscription->merchant_id]);
        $period->plan()->associate($plan);
        $period->save();
    }

    private function pendingChange(Subscription $subscription): ?SubscriptionPlanChange
    {
        return $subscription->pendingPlanChange()->lockForUpdate()->first();
    }

    private function resolveChange(?SubscriptionPlanChange $change, PlanChangeStatus $status, CarbonImmutable $at): void
    {
        $change?->update(['status' => $status, 'resolved_at' => $at]);
    }

    private function requireActiveMerchant(Merchant $merchant): void
    {
        abort_unless($merchant->status, 403);
    }

    private function requireActiveSubscription(Subscription $subscription): void
    {
        if ($subscription->status !== SubscriptionStatus::Active) {
            $this->reject('subscription', 'Only active subscriptions can be changed.');
        }
    }

    private function now(): CarbonImmutable
    {
        return Date::now('UTC')->toImmutable();
    }

    private function timestamp(CarbonImmutable $date): string
    {
        return $date->format('Y-m-d H:i:s.u');
    }

    private function reject(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
