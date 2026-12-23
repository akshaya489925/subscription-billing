<?php

namespace App\Http\Controllers\Management;

use App\Http\Controllers\Controller;
use App\Http\Requests\InvoiceIndexRequest;
use App\Jobs\GenerateInvoiceJob;
use App\Models\Invoice;
use App\Models\Merchant;
use App\Models\Subscription;
use App\Services\InvoiceService;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\View\View;

final class InvoiceController extends Controller
{
    public function index(InvoiceIndexRequest $request, Merchant $merchant): View
    {
        $filters = $request->safe()->only(['customer', 'from', 'to', 'status']);
        $query = Invoice::forMerchant($merchant->id)->whereNotNull('finalized_at')->with('customer:id,name');

        if (isset($filters['customer'])) {
            $input = $filters['customer'];
            $customer = ctype_digit($input)
                ? $merchant->customers()->whereKey($input)->value('id')
                : $merchant->customers()->where('email', Str::lower($input))->value('id');
            $query->where('customer_id', $customer ?? 0);
        }

        if (isset($filters['from'])) {
            $query->where('generated_at', '>=', $filters['from'].' 00:00:00.000000');
        }

        if (isset($filters['to'])) {
            $next = CarbonImmutable::parse($filters['to'], 'UTC')->addDay()->format('Y-m-d H:i:s.u');
            $query->where('generated_at', '<', $next);
        }

        if (isset($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        $invoices = $query->orderByDesc('generated_at')->orderByDesc('id')->paginate(20)->appends($filters);

        return view('management.invoices.index', compact('merchant', 'invoices', 'filters'));
    }

    public function show(Merchant $merchant, Invoice $invoice): View
    {
        $this->authorizeRead($merchant, $invoice);

        return view('management.invoices.show', compact('merchant', 'invoice'));
    }

    public function printable(Merchant $merchant, Invoice $invoice): View
    {
        $this->authorizeRead($merchant, $invoice);

        return view('management.invoices.print', compact('merchant', 'invoice'));
    }

    public function generate(Merchant $merchant, Subscription $subscription, InvoiceService $invoices): RedirectResponse
    {
        Gate::authorize('generate', [Invoice::class, $merchant]);
        Gate::authorize('view', [$subscription, $merchant]);

        if (! $invoices->dueSubscriptions()->forMerchant($merchant->id)->whereKey($subscription->id)->exists()) {
            return back()->withErrors(['invoice' => 'No cycle is ready. Its late-arrival window must be closed.']);
        }

        GenerateInvoiceJob::dispatch($merchant->id, $subscription->id);

        return redirect()->route('merchants.invoices.index', $merchant)->with('success', 'Requested invoice generation for completed cycles.');
    }

    private function authorizeRead(Merchant $merchant, Invoice $invoice): void
    {
        Gate::authorize('view', [$invoice, $merchant]);
        abort_if($invoice->finalized_at === null, 404);
        $invoice->load(['merchant', 'customer', 'items' => fn ($query) => $query->orderBy('period_start_at')]);
    }
}
