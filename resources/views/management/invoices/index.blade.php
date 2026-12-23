@extends('layouts.admin')

@section('title', 'Invoices')

@section('subtitle')
    <a href="{{ route('merchants.show', $merchant) }}">{{ $merchant->name }}</a>
@endsection

@section('content')
    <section class="admin-panel">
        <form method="get" action="{{ route('merchants.invoices.index', $merchant) }}" class="row g-3 align-items-end p-3 p-md-4">
            <div class="col-12 col-sm-6 col-xl">
                <label class="form-label" for="customer">Customer ID or email</label>
                <input class="form-control" type="search" maxlength="255" id="customer" name="customer" value="{{ $filters['customer'] ?? '' }}">
            </div>
            <div class="col-12 col-sm-6 col-xl">
                <label class="form-label" for="from">Generated from (UTC)</label>
                <input class="form-control" type="date" id="from" name="from" value="{{ $filters['from'] ?? '' }}">
            </div>
            <div class="col-12 col-sm-6 col-xl">
                <label class="form-label" for="to">Generated through (UTC)</label>
                <input class="form-control" type="date" id="to" name="to" value="{{ $filters['to'] ?? '' }}">
            </div>
            <div class="col-12 col-sm-6 col-xl">
                <label class="form-label" for="status">Status</label>
                <select class="form-select" name="status" id="status">
                    <option value="">All statuses</option>
                    @foreach(\App\Enums\InvoiceStatus::cases() as $status)
                        <option value="{{ $status->value }}" @selected(($filters['status'] ?? null) === $status->value)>{{ ucfirst($status->value) }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-auto d-flex gap-2">
                <button type="submit" class="btn btn-primary">Apply filters</button>
                <a href="{{ route('merchants.invoices.index', $merchant) }}" class="btn btn-outline-secondary">Clear</a>
            </div>
        </form>
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead><tr>
                    <th scope="col">Invoice number</th><th scope="col">Customer</th><th scope="col">Billing period (UTC)</th>
                    <th scope="col">Base</th><th scope="col">Overage</th><th scope="col">Total</th>
                    <th scope="col">Status</th><th scope="col">Generated (UTC)</th>
                </tr></thead>
                <tbody>
                @forelse($invoices as $invoice)
                    <tr>
                        <th scope="row"><a href="{{ route('merchants.invoices.show', [$merchant, $invoice]) }}">{{ $invoice->invoice_number }}</a></th>
                        <td>{{ data_get($invoice->billing_parties, 'customer.name') ?? $invoice->customer->name }}</td>
                        <td class="text-nowrap">{{ $invoice->cycle_start_at->toDateString() }} to {{ $invoice->cycle_end_at->toDateString() }} (exclusive)</td>
                        <td class="text-nowrap">{{ $invoice->currency }} {{ $invoice->base_amount }}</td>
                        <td class="text-nowrap">{{ $invoice->currency }} {{ $invoice->overage_amount }}</td>
                        <td class="text-nowrap">{{ $invoice->currency }} {{ $invoice->total_amount }}</td>
                        <td>{{ ucfirst($invoice->status->value) }}</td>
                        <td class="text-nowrap">{{ $invoice->generated_at->format('Y-m-d H:i') }}</td>
                    </tr>
                @empty
                    <tr><td colspan="8" class="text-body-secondary">No invoices match these filters.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
        <x-management.pagination :records="$invoices" />
    </section>
@endsection
