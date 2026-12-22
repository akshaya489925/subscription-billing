<?php

namespace App\Http\Controllers\Management;

use App\Http\Requests\ChangeRecordStatusRequest;
use App\Http\Requests\ManagementIndexRequest;
use App\Http\Requests\SaveCustomerRequest;
use App\Models\Customer;
use App\Models\Merchant;
use App\Support\ManagementList;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

final class CustomerController extends ManagementController
{
    private const DUPLICATE = 'This merchant already has a customer with that email address.';

    public function index(ManagementIndexRequest $request, Merchant $merchant): View
    {
        Gate::authorize('viewAny', [Customer::class, $merchant]);
        $filters = $request->validated();
        $customers = ManagementList::paginate(
            Customer::forMerchant($merchant->id),
            $filters,
            ['name', 'email'],
        );

        return view('management.customers.index', compact('merchant', 'customers', 'filters'));
    }

    public function create(Merchant $merchant): View
    {
        Gate::authorize('create', [Customer::class, $merchant]);

        return view('management.customers.form', ['merchant' => $merchant, 'customer' => new Customer]);
    }

    public function store(SaveCustomerRequest $request, Merchant $merchant): RedirectResponse
    {
        $customer = $this->saveUnique(
            fn () => $merchant->customers()->create($request->validated()),
            'email',
            self::DUPLICATE,
        );

        return redirect()->route('merchants.customers.show', [$merchant, $customer])->with('success', 'Customer created.');
    }

    public function show(Merchant $merchant, Customer $customer): View
    {
        Gate::authorize('view', [$customer, $merchant]);

        return view('management.customers.show', compact('merchant', 'customer'));
    }

    public function edit(Merchant $merchant, Customer $customer): View
    {
        Gate::authorize('update', [$customer, $merchant]);

        return view('management.customers.form', compact('merchant', 'customer'));
    }

    public function update(SaveCustomerRequest $request, Merchant $merchant, Customer $customer): RedirectResponse
    {
        $this->saveUnique(fn () => $customer->update($request->validated()), 'email', self::DUPLICATE);

        return redirect()->route('merchants.customers.show', [$merchant, $customer])->with('success', 'Customer updated.');
    }

    public function changeStatus(ChangeRecordStatusRequest $request, Merchant $merchant, Customer $customer): RedirectResponse
    {
        $active = $request->boolean('active');
        $customer->update(['status' => $active]);

        return redirect()->route('merchants.customers.show', [$merchant, $customer])
            ->with('success', $active ? 'Customer activated.' : 'Customer deactivated.');
    }
}
