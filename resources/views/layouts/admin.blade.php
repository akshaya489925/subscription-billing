@php
    $actor = auth()->user();
    $canManageMerchants = $actor->can('viewAny', \App\Models\Merchant::class);
    $tenant = request()->attributes->get(\App\Tenancy\TenantContext::class);
    $selectedMerchantId = $tenant?->merchantId ?? ($navigationMerchant->id ?? null);
    $selectedMerchantName = $tenant?->merchantName ?? ($navigationMerchant->name ?? null);
    $catalogMerchantId = $selectedMerchantId ?? $actor->merchant_id;
    $merchantActive = $canManageMerchants
        ? request()->routeIs('merchants.*')
        : request()->routeIs('merchants.show');
    $dashboardActive = request()->routeIs('dashboard', 'admin.home')
        || (! $canManageMerchants && request()->routeIs('merchants.workspace'));
    $dashboardUrl = $canManageMerchants || $catalogMerchantId === null
        ? route('dashboard')
        : route('merchants.workspace', $catalogMerchantId);
    $modules = ['plans' => 'Plans', 'customers' => 'Customers', 'subscriptions' => 'Subscriptions', 'usage-events' => 'Usage Events', 'invoices' => 'Invoices'];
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
            <a class="admin-link @if($dashboardActive) is-current @endif"
               href="{{ $dashboardUrl }}" @if($dashboardActive) aria-current="page" @endif>Dashboard</a>
            @if($canManageMerchants)
                <a class="admin-link @if($merchantActive) is-current @endif"
                   href="{{ route('merchants.index') }}"
                   @if($merchantActive) aria-current="page" @endif>Merchants</a>
            @endif
            @if(!$canManageMerchants && $catalogMerchantId !== null)
                @foreach($modules as $module => $label)
                    <a class="admin-link @if(request()->routeIs("merchants.$module.*")) is-current @endif"
                       href="{{ route("merchants.$module.index", $catalogMerchantId) }}"
                       @if(request()->routeIs("merchants.$module.*")) aria-current="page" @endif>{{ $label }}</a>
                @endforeach
            @endif
        </nav>
    </aside>
    <div class="admin-main">
        <header class="admin-header">
            <div class="admin-context text-break">{{ $selectedMerchantName ?? ($canManageMerchants ? 'Super Admin' : 'Merchant workspace') }}</div>
            <div class="d-flex flex-wrap align-items-center gap-3">
                <span class="small fw-semibold text-break">{{ $actor->name }}</span>
                @if(!$canManageMerchants && $actor->merchant_id !== null)
                    <a class="btn btn-sm btn-outline-secondary @if($merchantActive) active @endif"
                       href="{{ route('merchants.show', $actor->merchant_id) }}"
                       @if($merchantActive) aria-current="page" @endif>Profile</a>
                @endif
                <form method="post" action="{{ route('logout') }}" class="m-0">
                    @csrf
                    <button class="btn btn-sm btn-outline-secondary" type="submit">Sign out</button>
                </form>
            </div>
        </header>
        <main class="admin-content" id="main-content">
            @if($canManageMerchants && $selectedMerchantId !== null)
                @php
                    $merchantTabs = ['merchants.show' => ['Overview', ['merchants.show', 'merchants.edit']]];
                    if ($tenant || ($navigationMerchant->status ?? false)) {
                        $merchantTabs['merchants.workspace'] = ['Dashboard', ['merchants.workspace']];
                        foreach ($modules as $module => $label) {
                            $merchantTabs["merchants.$module.index"] = [$label, ["merchants.$module.*"]];
                        }
                    }
                @endphp
                <nav class="nav nav-tabs mb-4" aria-label="Merchant workspace">
                    @foreach($merchantTabs as $routeName => [$label, $activeRoutes])
                        @php($active = request()->routeIs(...$activeRoutes))
                        <a class="nav-link @if($active) active @endif"
                           href="{{ route($routeName, $selectedMerchantId) }}"
                           @if($active) aria-current="page" @endif>{{ $label }}</a>
                    @endforeach
                </nav>
            @endif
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
