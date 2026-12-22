@extends('layouts.admin')

@section('title')
    {{ $plan->name }}
@endsection
@section('subtitle')
    <a href="{{ route('merchants.show', $merchant) }}">{{ $merchant->name }}</a>
@endsection

@section('actions')
    <a href="{{ route('merchants.plans.index', $merchant) }}" class="btn btn-outline-secondary">Back to plans</a>
    @can('update', [$plan, $merchant])
        <a href="{{ route('merchants.plans.edit', [$merchant, $plan]) }}" class="btn btn-outline-primary">Edit plan</a>
        <x-management.status-action :action="route('merchants.plans.status', [$merchant, $plan])" :active="$plan->is_active" />
    @endcan
@endsection

@section('content')
    <section class="admin-panel admin-form p-3 p-md-4" aria-label="Plan details">
        <dl class="row gy-3 mb-0">
            <div class="col-12 col-sm-6">
                <dt class="text-body-secondary">Billing cycle</dt>
                <dd>{{ ucfirst($plan->billing_cycle->value) }}</dd>
            </div>
            <div class="col-12 col-sm-6">
                <dt class="text-body-secondary">Base price</dt>
                <dd>INR {{ $plan->base_price }}</dd>
            </div>
            <div class="col-12 col-sm-6">
                <dt class="text-body-secondary">Included usage units</dt>
                <dd>{{ $plan->included_units }}</dd>
            </div>
            <div class="col-12 col-sm-6">
                <dt class="text-body-secondary">Overage rate per unit</dt>
                <dd>INR {{ $plan->overage_rate }}</dd>
            </div>
            <div class="col-12 col-sm-6">
                <dt class="text-body-secondary">Status</dt>
                <dd><x-management.status :active="$plan->is_active" /></dd>
            </div>
        </dl>
    </section>
@endsection
