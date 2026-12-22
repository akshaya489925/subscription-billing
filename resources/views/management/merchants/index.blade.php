@extends('layouts.admin')

@section('title', 'Merchants')

@section('actions')
    <a href="{{ route('merchants.create') }}" class="btn btn-primary">New merchant</a>
@endsection

@section('content')
    <section class="admin-panel">
        <x-management.filters :action="route('merchants.index')" :filters="$filters" placeholder="Search by name or email" />
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead><tr>
                    <th scope="col">Name</th>
                    <th scope="col">Email</th>
                    <th scope="col">Status</th>
                </tr></thead>
                <tbody>
                @forelse($merchants as $merchant)
                    <tr>
                        <th scope="row" class="text-break">
                            <a href="{{ route('merchants.show', $merchant) }}">{{ $merchant->name }}</a>
                        </th>
                        <td class="text-break">{{ $merchant->email }}</td>
                        <td><x-management.status :active="$merchant->status" /></td>
                    </tr>
                @empty
                    <tr><td colspan="3" class="text-body-secondary">No merchants match your search.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        <x-management.pagination :records="$merchants" />
    </section>
@endsection
