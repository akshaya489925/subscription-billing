@extends('layouts.admin')

@section('title')
    {{ $subscription->customer->name }}
@endsection

@section('subtitle')
    <a href="{{ route('merchants.subscriptions.index', $merchant) }}">Subscriptions</a>
@endsection

@section('actions')
    @can('generate', [\App\Models\Invoice::class, $merchant])
        @if($subscription->cycle_end_at->lte(now('UTC')) || $subscription->cancelled_at)
            <form method="post" action="{{ route('merchants.invoices.generate', [$merchant, $subscription]) }}">
                @csrf
                <button type="submit" class="btn btn-outline-primary">Generate completed invoices</button>
            </form>
        @endif
    @endcan
    @can('changePlan', [$subscription, $merchant])
        @if($subscription->status === \App\Enums\SubscriptionStatus::Active && $subscription->customer->status && $subscription->cycle_end_at->gt(now('UTC')))
            <a href="{{ route('merchants.subscriptions.plan.edit', [$merchant, $subscription]) }}" class="btn btn-primary">Change plan</a>
        @endif
    @endcan
@endsection

@section('content')
    <section class="admin-panel p-3 p-md-4 mb-4" aria-label="Subscription details">
        <dl class="row gy-3 mb-0">
            <div class="col-12 col-sm-6 col-lg-3">
                <dt class="text-body-secondary">Subscription plan</dt>
                <dd>{{ $subscription->latestPeriod?->plan_name ?? $subscription->plan->name }}</dd>
            </div>
            <div class="col-12 col-sm-6 col-lg-3">
                <dt class="text-body-secondary">Billing frequency</dt>
                <dd>{{ ucfirst(($subscription->latestPeriod?->billing_cycle ?? $subscription->plan->billing_cycle)->value) }}</dd>
            </div>
            <div class="col-12 col-sm-6 col-lg-3">
                <dt class="text-body-secondary">Status</dt>
                <dd><x-management.subscription-status :status="$subscription->status" /></dd>
            </div>
            <div class="col-12 col-sm-6 col-lg-3">
                <dt class="text-body-secondary">Started (UTC)</dt>
                <dd>{{ $subscription->started_at->format('M j, Y H:i:s') }}</dd>
            </div>
            <div class="col-12 col-sm-6 col-lg-3">
                <dt class="text-body-secondary">Cycle start (UTC)</dt>
                <dd>{{ $subscription->cycle_start_at->format('M j, Y H:i') }}</dd>
            </div>
            <div class="col-12 col-sm-6 col-lg-3">
                <dt class="text-body-secondary">Cycle end (UTC, exclusive)</dt>
                <dd>{{ $subscription->cycle_end_at->format('M j, Y H:i') }}</dd>
            </div>
            @if($subscription->cancelled_at)
                <div class="col-12 col-sm-6 col-lg-3">
                    <dt class="text-body-secondary">Cancelled (UTC)</dt>
                    <dd>{{ $subscription->cancelled_at->format('M j, Y H:i:s') }}</dd>
                </div>
            @endif
        </dl>
        @if($subscription->pendingPlanChange)
            <p class="mb-0 mt-3"><strong>Scheduled plan:</strong> {{ $subscription->pendingPlanChange->plan_name }}
                on {{ $subscription->pendingPlanChange->effective_at->format('M j, Y H:i') }} UTC.</p>
        @endif
        @if($subscription->status === \App\Enums\SubscriptionStatus::Active && auth()->user()->can('cancel', [$subscription, $merchant]))
            <details class="mt-4">
                <summary class="link-danger">Cancel subscription</summary>
                <form method="post" action="{{ route('merchants.subscriptions.cancel', [$merchant, $subscription]) }}" class="mt-3">
                    @csrf
                    @method('PATCH')
                    <p>Cancellation takes effect immediately and clears any scheduled plan change. Previous pricing and usage history is retained.</p>
                    <div class="form-check mb-3">
                        <input id="confirm-cancel" name="confirmed" class="form-check-input" type="checkbox" value="1" required>
                        <label for="confirm-cancel" class="form-check-label">I confirm this cancellation.</label>
                    </div>
                    <button class="btn btn-outline-danger" type="submit">Confirm cancellation</button>
                </form>
            </details>
        @endif
    </section>

    <section class="admin-panel mb-4" aria-labelledby="period-history">
        <h2 class="h5 p-3 mb-0" id="period-history">Pricing period history</h2>
        <div class="table-responsive">
            <table class="table align-middle mb-0">
                <thead><tr>
                    <th scope="col">Plan</th><th scope="col">Billing frequency</th><th scope="col">From (UTC)</th>
                    <th scope="col">Until (UTC, exclusive)</th><th scope="col">Base price</th>
                    <th scope="col">Included units</th><th scope="col">Overage per unit</th>
                </tr></thead>
                <tbody>
                @forelse($periods as $period)
                    <tr>
                        <th scope="row">{{ $period->plan_name }}</th>
                        <td>{{ ucfirst($period->billing_cycle->value) }}</td>
                        <td class="text-nowrap" title="{{ $period->effective_from->format('Y-m-d H:i:s.u') }}">{{ $period->effective_from->format('M j, Y H:i:s') }}</td>
                        <td class="text-nowrap" title="{{ $period->effective_to?->format('Y-m-d H:i:s.u') }}">{{ $period->effective_to?->format('M j, Y H:i:s') ?? 'Current' }}</td>
                        <td class="text-nowrap">INR {{ $period->base_price }}</td><td>{{ $period->included_units }}</td>
                        <td class="text-nowrap">INR {{ $period->overage_rate }}</td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="text-body-secondary">No pricing periods are recorded.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        <x-management.pagination :records="$periods" />
    </section>

    @if($scheduledChanges->total() > 0)
        <section class="admin-panel" aria-labelledby="scheduled-history">
            <h2 class="h5 p-3 mb-0" id="scheduled-history">Scheduled change history</h2>
            <div class="table-responsive">
                <table class="table align-middle mb-0">
                    <thead><tr>
                        <th scope="col">Requested plan</th><th scope="col">Frequency</th><th scope="col">Requested (UTC)</th>
                        <th scope="col">Target boundary (UTC)</th><th scope="col">Status</th>
                    </tr></thead>
                    <tbody>
                    @foreach($scheduledChanges as $change)
                        <tr>
                            <th scope="row">{{ $change->plan_name }}</th>
                            <td>{{ ucfirst($change->billing_cycle->value) }}</td>
                            <td class="text-nowrap">{{ $change->requested_at->format('M j, Y H:i:s') }}</td>
                            <td class="text-nowrap">{{ $change->effective_at->format('M j, Y H:i') }}</td>
                            <td>{{ ucfirst($change->status->value) }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
            <x-management.pagination :records="$scheduledChanges" />
        </section>
    @endif
@endsection
