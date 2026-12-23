<section aria-label="Invoice details">
    <dl class="row gy-3">
        <div class="col-sm-6 col-lg-3">
            <dt>Merchant</dt>
            <dd>{{ data_get($invoice->billing_parties, 'merchant.name') ?? $invoice->merchant->name }}<br>
                {{ data_get($invoice->billing_parties, 'merchant.email') ?? $invoice->merchant->email }}</dd>
        </div>
        <div class="col-sm-6 col-lg-3">
            <dt>Bill to</dt>
            <dd>{{ data_get($invoice->billing_parties, 'customer.name') ?? $invoice->customer->name }}<br>
                {{ data_get($invoice->billing_parties, 'customer.email') ?? $invoice->customer->email }}</dd>
        </div>
        <div class="col-sm-6 col-lg-3">
            <dt>Billing period (UTC)</dt>
            <dd>{{ $invoice->cycle_start_at->toDateString() }} to {{ $invoice->cycle_end_at->toDateString() }} (exclusive)</dd>
        </div>
        <div class="col-sm-6 col-lg-3">
            <dt>Status</dt>
            <dd>{{ ucfirst($invoice->status->value) }} · {{ $invoice->generated_at->format('Y-m-d H:i') }} UTC</dd>
        </div>
    </dl>

    <h2 class="h5 mt-4">Plan period breakdown</h2>
    <div class="table-responsive">
        <table class="table table-sm align-middle">
            <thead><tr>
                <th scope="col">Plan and period (UTC)</th><th scope="col">Base charge</th>
                <th scope="col">Included</th><th scope="col">Used</th><th scope="col">Overage units</th>
                <th scope="col">Overage rate</th><th scope="col">Overage charge</th><th scope="col">Line total</th>
            </tr></thead>
            <tbody>
            @forelse($invoice->items as $item)
                <tr>
                    <th scope="row">{{ $item->description }}
                        <div class="small fw-normal">{{ $item->period_start_at->format('Y-m-d H:i:s.u') }}<br>
                            to {{ $item->period_end_at->format('Y-m-d H:i:s.u') }} (exclusive)</div>
                        @if($item->original_base_price !== null)
                            <div class="small fw-normal">Plan price {{ $invoice->currency }} {{ $item->original_base_price }},
                                {{ $item->original_included_units }} units before proration</div>
                        @endif
                    </th>
                    <td>{{ $invoice->currency }} {{ $item->base_amount }}</td>
                    <td>{{ $item->included_units }}</td><td>{{ $item->used_units }}</td><td>{{ $item->overage_units }}</td>
                    <td>{{ $invoice->currency }} {{ $item->overage_rate }}</td>
                    <td>{{ $invoice->currency }} {{ $item->overage_amount }}</td>
                    <td>{{ $invoice->currency }} {{ $item->total_amount }}</td>
                </tr>
            @empty
                <tr><td colspan="8">No line items are available for this historical invoice.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    <dl class="row mb-0">
        <dt class="col-7">Total usage units</dt><dd class="col-5 text-end">{{ $invoice->total_units }}</dd>
        <dt class="col-7">Base charges</dt><dd class="col-5 text-end">{{ $invoice->currency }} {{ $invoice->base_amount }}</dd>
        <dt class="col-7">Overage charges</dt><dd class="col-5 text-end">{{ $invoice->currency }} {{ $invoice->overage_amount }}</dd>
        <dt class="col-7">Total</dt><dd class="col-5 text-end fw-bold">{{ $invoice->currency }} {{ $invoice->total_amount }}</dd>
    </dl>
</section>
