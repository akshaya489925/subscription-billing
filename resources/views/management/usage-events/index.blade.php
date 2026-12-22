@extends('layouts.admin')

@section('title', 'Usage Events')

@section('subtitle')
    <a href="{{ route('merchants.show', $merchant) }}">{{ $merchant->name }}</a>
@endsection

@section('content')
    <section class="admin-panel">
        <form method="get" action="{{ route('merchants.usage-events.index', $merchant) }}" class="row g-3 align-items-end p-3 p-md-4">
            <div class="col-12 col-sm-6 col-xl">
                <label class="form-label" for="from">From (UTC)</label>
                <input class="form-control" type="date" id="from" name="from" value="{{ $filters['from'] }}">
            </div>
            <div class="col-12 col-sm-6 col-xl">
                <label class="form-label" for="to">Through (UTC)</label>
                <input class="form-control" type="date" id="to" name="to" value="{{ $filters['to'] }}">
            </div>
            <div class="col-12 col-sm-6 col-xl">
                <label class="form-label" for="customer">Customer ID or email</label>
                <input class="form-control" type="search" maxlength="255" id="customer" name="customer"
                       value="{{ $filters['customer'] ?? '' }}">
            </div>
            <div class="col-12 col-sm-6 col-xl">
                <label class="form-label" for="event_id">Event ID</label>
                <input class="form-control" type="search" maxlength="100" id="event_id" name="event_id"
                       value="{{ $filters['event_id'] ?? '' }}" placeholder="Exact match">
            </div>
            <div class="col-auto d-flex gap-2">
                <button type="submit" class="btn btn-primary">Apply filters</button>
                <a href="{{ route('merchants.usage-events.index', $merchant) }}" class="btn btn-outline-secondary">Clear</a>
            </div>
        </form>
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead>
                    <tr>
                        <th scope="col">Customer</th>
                        <th scope="col">Subscription</th>
                        <th scope="col">Event ID</th>
                        <th scope="col" class="text-end">Units</th>
                        <th scope="col">Occurred at (UTC)</th>
                    </tr>
                </thead>
                <tbody>
                @forelse($events as $event)
                    <tr>
                        <td class="text-break">
                            <a href="{{ route('merchants.customers.show', [$merchant, $event->customer_id]) }}">
                                {{ $customers->get($event->customer_id, '#'.$event->customer_id) }}
                            </a>
                            <div class="small text-body-secondary">#{{ $event->customer_id }}</div>
                        </td>
                        <td class="text-nowrap">
                            <a href="{{ route('merchants.subscriptions.show', [$merchant, $event->subscription_id]) }}">#{{ $event->subscription_id }}</a>
                        </td>
                        <th scope="row" class="text-break"><code>{{ $event->event_id }}</code></th>
                        <td class="text-end">{{ $event->units }}</td>
                        <td class="text-nowrap">{{ $event->occurred_at }}</td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="text-body-secondary">No usage events match these filters.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        @if($events->hasPages())
            <div class="border-top px-3 pt-3">{{ $events->links('pagination::simple-bootstrap-5') }}</div>
        @endif
    </section>
@endsection
