@extends('layouts.admin')

@section('title', 'Change subscription plan')

@section('subtitle')
    {{ $subscription->customer->name }} · {{ $subscription->latestPeriod?->plan_name ?? $subscription->plan->name }}
@endsection

@section('content')
    <section class="admin-panel admin-form p-3 p-md-4">
        @if($plans->isEmpty())
            <p>No other active plans are available. <a href="{{ route('merchants.plans.index', $merchant) }}">View plans</a>.</p>
            <a class="btn btn-outline-secondary" href="{{ route('merchants.subscriptions.show', [$merchant, $subscription]) }}">Back to subscription</a>
        @else
            <form method="post" action="{{ route('merchants.subscriptions.plan.update', [$merchant, $subscription]) }}">
                @csrf
                @method('PATCH')
                <div class="mb-3"><x-management.plan-select :plans="$plans" /></div>
                <p class="text-body-secondary">A change within the current billing frequency takes effect immediately. A new billing frequency starts at the next cycle boundary. A new selection replaces any outstanding scheduled change.</p>
                <div class="form-check mb-4">
                    <input id="confirm-change" name="confirmed" class="form-check-input" type="checkbox" value="1" required>
                    <label for="confirm-change" class="form-check-label">I confirm this plan change.</label>
                </div>
                <button type="submit" class="btn btn-primary">Confirm plan change</button>
                <a class="btn btn-outline-secondary" href="{{ route('merchants.subscriptions.show', [$merchant, $subscription]) }}">Keep current selection</a>
            </form>
        @endif
    </section>
@endsection
