@extends('layouts.admin')

@section('title', $customer->exists ? 'Edit customer' : 'New customer')
@section('subtitle')
    <a href="{{ route('merchants.show', $merchant) }}">{{ $merchant->name }}</a>
@endsection

@section('content')
    <section class="admin-panel admin-form p-3 p-md-4">
        <form method="post" action="{{ $customer->exists ? route('merchants.customers.update', [$merchant, $customer]) : route('merchants.customers.store', $merchant) }}">
            @csrf
            @if($customer->exists)
                @method('PUT')
            @endif
            <div class="mb-3">
                <x-management.field name="name" label="Customer name" maxlength="255" :value="$customer->name" />
            </div>
            <div class="mb-4">
                <x-management.field name="email" label="Email address" type="email" maxlength="255" :value="$customer->email" />
            </div>
            <div class="d-flex flex-wrap gap-2">
                <button type="submit" class="btn btn-primary">{{ $customer->exists ? 'Save changes' : 'Create customer' }}</button>
                <a class="btn btn-outline-secondary" href="{{ $customer->exists ? route('merchants.customers.show', [$merchant, $customer]) : route('merchants.customers.index', $merchant) }}">Cancel</a>
            </div>
        </form>
    </section>
@endsection
