@extends('layouts.admin')

@section('title', 'Customers')
@section('subtitle')
    <a href="{{ route('merchants.show', $merchant) }}">{{ $merchant->name }}</a>
@endsection

@section('actions')
    @can('create', [\App\Models\Customer::class, $merchant])
        <a href="{{ route('merchants.customers.create', $merchant) }}" class="btn btn-primary">New customer</a>
    @endcan
@endsection

@section('content')
    <section class="admin-panel">
        <x-management.filters :action="route('merchants.customers.index', $merchant)" :filters="$filters" placeholder="Search by name or email" />
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead><tr>
                    <th scope="col">Name</th>
                    <th scope="col">Email</th>
                    <th scope="col">Status</th>
                </tr></thead>
                <tbody>
                @forelse($customers as $customer)
                    <tr>
                        <th scope="row" class="text-break">
                            <a href="{{ route('merchants.customers.show', [$merchant, $customer]) }}">{{ $customer->name }}</a>
                        </th>
                        <td class="text-break">{{ $customer->email }}</td>
                        <td><x-management.status :active="$customer->status" /></td>
                    </tr>
                @empty
                    <tr><td colspan="3" class="text-body-secondary">No customers match your search.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        <x-management.pagination :records="$customers" />
    </section>
@endsection
