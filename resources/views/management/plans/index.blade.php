@extends('layouts.admin')

@section('title', 'Plans')
@section('subtitle')
    <a href="{{ route('merchants.show', $merchant) }}">{{ $merchant->name }}</a>
@endsection

@section('actions')
    @can('create', [\App\Models\Plan::class, $merchant])
        <a href="{{ route('merchants.plans.create', $merchant) }}" class="btn btn-primary">New plan</a>
    @endcan
@endsection

@section('content')
    <section class="admin-panel">
        <x-management.filters :action="route('merchants.plans.index', $merchant)" :filters="$filters" />
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead><tr>
                    <th scope="col">Name</th>
                    <th scope="col">Billing cycle</th>
                    <th scope="col">Base price</th>
                    <th scope="col">Included units</th>
                    <th scope="col">Overage per unit</th>
                    <th scope="col">Status</th>
                </tr></thead>
                <tbody>
                @forelse($plans as $plan)
                    <tr>
                        <th scope="row" class="text-break">
                            <a href="{{ route('merchants.plans.show', [$merchant, $plan]) }}">{{ $plan->name }}</a>
                        </th>
                        <td>{{ ucfirst($plan->billing_cycle->value) }}</td>
                        <td class="text-nowrap">INR {{ $plan->base_price }}</td>
                        <td>{{ $plan->included_units }}</td>
                        <td class="text-nowrap">INR {{ $plan->overage_rate }}</td>
                        <td><x-management.status :active="$plan->is_active" /></td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="text-body-secondary">No plans match your search.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        <x-management.pagination :records="$plans" />
    </section>
@endsection
