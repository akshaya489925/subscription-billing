@extends('layouts.admin')

@section('title')
    {{ $title }}
@endsection

@section('content')
    <section class="admin-panel p-4">
        @if(isset($tenant))
            <p class="mb-3">Manage the catalog and customers for this merchant.</p>
            <a class="btn btn-primary" href="{{ route('merchants.plans.index', $tenant->merchantId) }}">View plans</a>
            <a class="btn btn-outline-secondary" href="{{ route('merchants.customers.index', $tenant->merchantId) }}">View customers</a>
        @elseif(auth()->user()->role === \App\Enums\UserRole::MerchantAdmin)
            <p class="mb-3">Open your merchant workspace to manage plans and customers.</p>
            <a class="btn btn-primary" href="{{ route('merchants.workspace', auth()->user()->merchant_id) }}">Merchant workspace</a>
        @else
            <p class="mb-3">Choose a merchant to manage its workspace, plans, and customers.</p>
            <a class="btn btn-primary" href="{{ route('merchants.index') }}">View merchants</a>
        @endif
    </section>
@endsection
