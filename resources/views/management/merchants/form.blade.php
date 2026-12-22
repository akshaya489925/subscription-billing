@extends('layouts.admin', ['navigationMerchantId' => $merchant->status ? $merchant->id : null])

@section('title', $merchant->exists ? 'Edit merchant' : 'New merchant')

@section('content')
    <section class="admin-panel admin-form p-3 p-md-4">
        <form method="post" action="{{ $merchant->exists ? route('merchants.update', $merchant) : route('merchants.store') }}">
            @csrf
            @if($merchant->exists)
                @method('PUT')
            @endif
            <div class="mb-3">
                <x-management.field name="name" label="Merchant name" maxlength="255" :value="$merchant->name" />
            </div>
            <div class="mb-4">
                <x-management.field name="email" label="Email address" type="email" maxlength="255" :value="$merchant->email" />
            </div>
            <div class="d-flex flex-wrap gap-2">
                <button type="submit" class="btn btn-primary">{{ $merchant->exists ? 'Save changes' : 'Create merchant' }}</button>
                <a class="btn btn-outline-secondary" href="{{ $merchant->exists ? route('merchants.show', $merchant) : route('merchants.index') }}">Cancel</a>
            </div>
        </form>
    </section>
@endsection
