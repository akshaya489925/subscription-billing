<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $invoice->invoice_number }}</title>
    @include('layouts.partials.bootstrap')
    <style>
        @media print {
            .table-responsive { overflow: visible; }
            table { font-size: 9pt; }
            tr { break-inside: avoid; }
            thead { display: table-header-group; }
        }
    </style>
</head>
<body class="text-dark">
<main class="container py-4">
    <nav class="d-print-none d-flex gap-2 mb-3" aria-label="Invoice print controls">
        <a class="btn btn-outline-secondary" href="{{ route('merchants.invoices.show', [$merchant, $invoice]) }}">Back to invoice</a>
        <button class="btn btn-primary" type="button" onclick="window.print()">Print invoice</button>
    </nav>
    <h1 class="h3 mb-4">{{ $invoice->invoice_number }}</h1>
    @include('management.invoices.details')
</main>
</body>
</html>
