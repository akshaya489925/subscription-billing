@extends('layouts.auth')

@section('title', $title)

@section('content')
    <section class="card shadow-sm">
        <div class="card-body p-4">
            <h1 class="h3">{{ $title }}</h1>
            <p>Signed in as {{ auth()->user()->name }}.</p>
            <nav class="d-flex flex-wrap gap-3 mb-4" aria-label="Workspace">
                <a href="{{ route('dashboard') }}">Dashboard</a>
                @if(auth()->user()->role === \App\Enums\UserRole::MerchantAdmin && ! isset($tenant))
                    <a href="{{ route('merchants.workspace', auth()->user()->merchant_id) }}">Merchant workspace</a>
                @endif
                @if(auth()->user()->role === \App\Enums\UserRole::SuperAdmin)
                    <a href="{{ route('admin.home') }}">Super Admin</a>
                @endif
            </nav>
            <form method="post" action="{{ route('logout') }}">
                @csrf
                <button class="btn btn-outline-secondary" type="submit">Sign out</button>
            </form>
        </div>
    </section>
@endsection
