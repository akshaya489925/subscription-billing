@extends('layouts.admin')

@section('title')
    {{ $invoice->invoice_number }}
@endsection

@section('actions')
    <a href="{{ route('merchants.invoices.index', $merchant) }}" class="btn btn-outline-secondary">Back to invoices</a>
    <a href="{{ route('merchants.invoices.print', [$merchant, $invoice]) }}" class="btn btn-primary">Printable view</a>
@endsection

@section('content')
    <div class="admin-panel p-3 p-md-4">@include('management.invoices.details')</div>
@endsection
