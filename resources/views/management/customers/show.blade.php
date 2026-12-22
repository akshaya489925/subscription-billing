@extends('layouts.admin')

@section('title')
    {{ $customer->name }}
@endsection
@section('subtitle')
    <a href="{{ route('merchants.show', $merchant) }}">{{ $merchant->name }}</a>
@endsection

@section('actions')
    <a href="{{ route('merchants.customers.index', $merchant) }}" class="btn btn-outline-secondary">Back to customers</a>
    @can('update', [$customer, $merchant])
        <a href="{{ route('merchants.customers.edit', [$merchant, $customer]) }}" class="btn btn-outline-primary">Edit customer</a>
        <x-management.status-action :action="route('merchants.customers.status', [$merchant, $customer])" :active="$customer->status" />
    @endcan
@endsection

@section('content')
    <section class="admin-panel admin-form p-3 p-md-4" aria-label="Customer details">
        <dl class="row gy-3 mb-0">
            <div class="col-12 col-sm-6">
                <dt class="text-body-secondary">Email address</dt>
                <dd class="text-break">{{ $customer->email }}</dd>
            </div>
            <div class="col-12 col-sm-6">
                <dt class="text-body-secondary">Status</dt>
                <dd><x-management.status :active="$customer->status" /></dd>
            </div>
        </dl>
    </section>
@endsection
