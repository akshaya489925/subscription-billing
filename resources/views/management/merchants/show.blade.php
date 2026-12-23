@extends('layouts.admin', ['navigationMerchant' => $merchant])

@section('title')
    {{ $merchant->name }}
@endsection

@section('actions')
    @can('viewAny', \App\Models\Merchant::class)
        <a href="{{ route('merchants.index') }}" class="btn btn-outline-secondary">Back to merchants</a>
    @endcan
    @if($merchant->status && !auth()->user()->can('viewAny', \App\Models\Merchant::class))
        <a href="{{ route('merchants.workspace', $merchant) }}" class="btn btn-primary">View dashboard</a>
        <a href="{{ route('merchants.plans.index', $merchant) }}" class="btn btn-outline-secondary">View plans</a>
        <a href="{{ route('merchants.customers.index', $merchant) }}" class="btn btn-outline-secondary">View customers</a>
        <a href="{{ route('merchants.subscriptions.index', $merchant) }}" class="btn btn-outline-secondary">View subscriptions</a>
    @endif
    @can('update', $merchant)
        <a href="{{ route('merchants.edit', $merchant) }}" class="btn btn-outline-primary">Edit merchant</a>
        <x-management.status-action :action="route('merchants.status', $merchant)" :active="$merchant->status" />
    @endcan
@endsection

@section('content')
    <section class="admin-panel admin-form p-3 p-md-4" aria-label="Merchant details">
        <dl class="row gy-3 mb-0">
            <div class="col-12 col-sm-6">
                <dt class="text-body-secondary">Email address</dt>
                <dd class="text-break">{{ $merchant->email }}</dd>
            </div>
            <div class="col-12 col-sm-6">
                <dt class="text-body-secondary">Status</dt>
                <dd><x-management.status :active="$merchant->status" /></dd>
            </div>
        </dl>
        @unless($merchant->status)
            <p class="text-body-secondary mt-3 mb-0">Workspace access is suspended while this merchant is inactive.</p>
        @endunless
    </section>
@endsection
