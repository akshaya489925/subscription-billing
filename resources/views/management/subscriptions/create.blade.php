@extends('layouts.admin')

@section('title', 'New subscription')

@section('subtitle')
    <a href="{{ route('merchants.show', $merchant) }}">{{ $merchant->name }}</a>
@endsection

@section('content')
    <section class="admin-panel admin-form p-3 p-md-4">
        @if($customers->isEmpty() || $plans->isEmpty())
            @if($customers->isEmpty())
                <p>No active customers without an active subscription are available. <a href="{{ route('merchants.customers.index', $merchant) }}">View customers</a>.</p>
            @endif
            @if($plans->isEmpty())
                <p>No active plans are available. <a href="{{ route('merchants.plans.index', $merchant) }}">View plans</a>.</p>
            @endif
            <a href="{{ route('merchants.subscriptions.index', $merchant) }}" class="btn btn-outline-secondary">Back to subscriptions</a>
        @else
            <form method="post" action="{{ route('merchants.subscriptions.store', $merchant) }}">
                @csrf
                <div class="mb-3">
                    <label for="customer_id" class="form-label">Customer</label>
                    <select id="customer_id" name="customer_id" class="form-select @error('customer_id') is-invalid @enderror"
                            @error('customer_id') aria-invalid="true" @enderror required>
                        <option value="">Select a customer</option>
                        @foreach($customers as $customer)
                            <option value="{{ $customer->id }}" @selected((string) $customer->id === old('customer_id') || $customer->id === old('customer_id'))>
                                {{ $customer->name }} ({{ $customer->email }})
                            </option>
                        @endforeach
                    </select>
                </div>
                <div class="mb-3"><x-management.plan-select :plans="$plans" /></div>
                <p class="text-body-secondary">The subscription starts now and uses the current UTC calendar month or year.</p>
                <button type="submit" class="btn btn-primary">Create subscription</button>
                <a href="{{ route('merchants.subscriptions.index', $merchant) }}" class="btn btn-outline-secondary">Cancel</a>
            </form>
        @endif
    </section>
@endsection
