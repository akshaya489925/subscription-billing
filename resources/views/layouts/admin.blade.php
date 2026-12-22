@php
    $actor = auth()->user();
    $canManageMerchants = $actor->can('viewAny', \App\Models\Merchant::class);
    $tenant = request()->attributes->get(\App\Tenancy\TenantContext::class);
    $catalogMerchantId = $tenant?->merchantId ?? $navigationMerchantId ?? $actor->merchant_id;
    $merchantActive = request()->routeIs('merchants.*') && ! request()->routeIs('merchants.plans.*', 'merchants.customers.*');
@endphp
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title') · Subscription Billing</title>
    @include('layouts.partials.bootstrap')
    <link href="{{ asset('css/admin.css') }}" rel="stylesheet">
</head>
<body class="admin-body">
<a class="visually-hidden-focusable admin-skip" href="#main-content">Skip to content</a>
<div class="admin-shell">
    <aside class="admin-sidebar">
        <a class="admin-brand" href="{{ route('dashboard') }}">Subscription Billing</a>
        <nav class="admin-nav" aria-label="Administration">
            <a class="admin-link @if(request()->routeIs('dashboard', 'admin.home')) is-current @endif"
               href="{{ route('dashboard') }}" @if(request()->routeIs('dashboard', 'admin.home')) aria-current="page" @endif>Dashboard</a>
            <a class="admin-link @if($merchantActive) is-current @endif"
               href="{{ $canManageMerchants ? route('merchants.index') : route('merchants.show', $actor->merchant_id) }}"
               @if($merchantActive) aria-current="page" @endif>Merchants</a>
            @foreach(['plans' => 'Plans', 'customers' => 'Customers'] as $module => $label)
                @if($catalogMerchantId !== null)
                    <a class="admin-link @if(request()->routeIs("merchants.$module.*")) is-current @endif"
                       href="{{ route("merchants.$module.index", $catalogMerchantId) }}"
                       @if(request()->routeIs("merchants.$module.*")) aria-current="page" @endif>{{ $label }}</a>
                @else
                    <span class="admin-link admin-link-disabled" aria-disabled="true">{{ $label }}</span>
                @endif
            @endforeach
            <span class="admin-link admin-link-disabled" aria-disabled="true">Subscriptions</span>
            <span class="admin-link admin-link-disabled" aria-disabled="true">Usage Events</span>
            <span class="admin-link admin-link-disabled" aria-disabled="true">Invoices</span>
        </nav>
    </aside>
    <div class="admin-main">
        <header class="admin-header">
            <div class="admin-context text-break">@if($tenant){{ $tenant->merchantName }}@elseif($canManageMerchants)Super Admin @else Merchant workspace @endif</div>
            <div class="d-flex flex-wrap align-items-center gap-3">
                <span class="small fw-semibold text-break">{{ $actor->name }}</span>
                <form method="post" action="{{ route('logout') }}" class="m-0">
                    @csrf
                    <button class="btn btn-sm btn-outline-secondary" type="submit">Sign out</button>
                </form>
            </div>
        </header>
        <main class="admin-content" id="main-content">
            <div class="admin-page-heading">
                <div>
                    <h1 class="h2 mb-0 text-break">@yield('title')</h1>
                    @hasSection('subtitle')
                        <p class="text-body-secondary mt-2 mb-0">@yield('subtitle')</p>
                    @endif
                </div>
                @hasSection('actions')
                    <div class="d-flex flex-wrap align-items-center gap-2">@yield('actions')</div>
                @endif
            </div>
            @if(session('success'))
                <div class="alert alert-success" role="status">{{ session('success') }}</div>
            @endif
            @if($errors->any())
                <div class="alert alert-danger" role="alert">
                    <ul class="mb-0">
                        @foreach($errors->all() as $error)
                            <li>{{ $error }}</li>
                        @endforeach
                    </ul>
                </div>
            @endif
            @yield('content')
        </main>
    </div>
</div>
</body>
</html>
