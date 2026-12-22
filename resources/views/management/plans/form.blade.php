@extends('layouts.admin')

@section('title', $plan->exists ? 'Edit plan' : 'New plan')
@section('subtitle')
    <a href="{{ route('merchants.show', $merchant) }}">{{ $merchant->name }}</a>
@endsection

@section('content')
    <section class="admin-panel admin-form p-3 p-md-4">
        <form method="post" action="{{ $plan->exists ? route('merchants.plans.update', [$merchant, $plan]) : route('merchants.plans.store', $merchant) }}">
            @csrf
            @if($plan->exists)
                @method('PUT')
            @endif
            <div class="mb-3">
                <x-management.field name="name" label="Plan name" maxlength="255" :value="$plan->name" />
            </div>
            <div class="row g-3 mb-4">
                <div class="col-12 col-sm-6">
                    <label for="billing_cycle" class="form-label">Billing cycle</label>
                    <select id="billing_cycle" name="billing_cycle" class="form-select @error('billing_cycle') is-invalid @enderror"
                            @error('billing_cycle') aria-invalid="true" @enderror required>
                        <option value="">Select a billing cycle</option>
                        @foreach(\App\Enums\BillingCycle::cases() as $cycle)
                            <option value="{{ $cycle->value }}" @selected(old('billing_cycle', $plan->billing_cycle?->value) === $cycle->value)>
                                {{ ucfirst($cycle->value) }}
                            </option>
                        @endforeach
                    </select>
                </div>
                <div class="col-12 col-sm-6">
                    <x-management.field name="base_price" label="Base price (INR)" inputmode="decimal" maxlength="13" :value="$plan->base_price" />
                </div>
                <div class="col-12 col-sm-6">
                    <x-management.field name="included_units" label="Included usage units" inputmode="numeric" maxlength="19" :value="$plan->included_units" />
                </div>
                <div class="col-12 col-sm-6">
                    <x-management.field name="overage_rate" label="Overage rate per unit (INR)" inputmode="decimal" maxlength="13" :value="$plan->overage_rate" />
                </div>
            </div>
            @if($plan->exists)
                <p class="small text-body-secondary">Existing subscription periods keep their saved prices.</p>
            @endif
            <div class="d-flex flex-wrap gap-2">
                <button type="submit" class="btn btn-primary">{{ $plan->exists ? 'Save changes' : 'Create plan' }}</button>
                <a class="btn btn-outline-secondary" href="{{ $plan->exists ? route('merchants.plans.show', [$merchant, $plan]) : route('merchants.plans.index', $merchant) }}">Cancel</a>
            </div>
        </form>
    </section>
@endsection
