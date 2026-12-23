@extends('layouts.admin')

@section('title', 'Subscriptions')

@section('subtitle')
    <a href="{{ route('merchants.show', $merchant) }}">{{ $merchant->name }}</a>
@endsection

@section('actions')
    @can('create', [\App\Models\Subscription::class, $merchant])
        <a href="{{ route('merchants.subscriptions.create', $merchant) }}" class="btn btn-primary">New subscription</a>
    @endcan
@endsection

@section('content')
    <section class="admin-panel">
        <x-management.filters :action="route('merchants.subscriptions.index', $merchant)" :filters="$filters"
                              :statuses="['active' => 'Active', 'cancelled' => 'Cancelled', 'expired' => 'Expired']"
                              placeholder="Search by customer, email or plan" />
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead><tr>
                    <th scope="col">Customer</th>
                    <th scope="col">Subscription plan</th>
                    <th scope="col">Cycle start (UTC)</th>
                    <th scope="col">Cycle end (UTC)</th>
                    <th scope="col">Status</th>
                </tr></thead>
                <tbody>
                @forelse($subscriptions as $subscription)
                    <tr>
                        <th scope="row" class="text-break">
                            <a href="{{ route('merchants.subscriptions.show', [$merchant, $subscription]) }}">{{ $subscription->customer->name }}</a>
                        </th>
                        <td>{{ $subscription->latestPeriod?->plan_name ?? $subscription->plan->name }}</td>
                        <td class="text-nowrap">{{ $subscription->cycle_start_at->format('M j, Y H:i') }}</td>
                        <td class="text-nowrap">{{ $subscription->cycle_end_at->format('M j, Y H:i') }}</td>
                        <td><x-management.subscription-status :status="$subscription->status" /></td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="text-body-secondary">No subscriptions match your search.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        <x-management.pagination :records="$subscriptions" />
    </section>
@endsection
