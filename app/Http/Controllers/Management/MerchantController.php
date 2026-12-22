<?php

namespace App\Http\Controllers\Management;

use App\Http\Requests\ChangeRecordStatusRequest;
use App\Http\Requests\ManagementIndexRequest;
use App\Http\Requests\SaveMerchantRequest;
use App\Models\Merchant;
use App\Support\ManagementList;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

final class MerchantController extends ManagementController
{
    private const EMAIL_TAKEN = 'A merchant already uses that email address.';

    public function index(ManagementIndexRequest $request): View
    {
        Gate::authorize('viewAny', Merchant::class);
        $filters = $request->validated();
        $merchants = ManagementList::paginate(Merchant::query(), $filters, ['name', 'email']);

        return view('management.merchants.index', compact('merchants', 'filters'));
    }

    public function create(): View
    {
        Gate::authorize('create', Merchant::class);

        return view('management.merchants.form', ['merchant' => new Merchant]);
    }

    public function store(SaveMerchantRequest $request): RedirectResponse
    {
        $merchant = $this->saveUnique(
            fn () => Merchant::create($request->validated()),
            'email',
            self::EMAIL_TAKEN,
        );

        return redirect()->route('merchants.show', $merchant)->with('success', 'Merchant created.');
    }

    public function show(Merchant $merchant): View
    {
        Gate::authorize('view', $merchant);

        return view('management.merchants.show', compact('merchant'));
    }

    public function edit(Merchant $merchant): View
    {
        Gate::authorize('update', $merchant);

        return view('management.merchants.form', compact('merchant'));
    }

    public function update(SaveMerchantRequest $request, Merchant $merchant): RedirectResponse
    {
        $this->saveUnique(fn () => $merchant->update($request->validated()), 'email', self::EMAIL_TAKEN);

        return redirect()->route('merchants.show', $merchant)->with('success', 'Merchant updated.');
    }

    public function changeStatus(ChangeRecordStatusRequest $request, Merchant $merchant): RedirectResponse
    {
        $active = $request->boolean('active');
        $merchant->update(['status' => $active]);

        return redirect()->route('merchants.show', $merchant)
            ->with('success', $active ? 'Merchant activated.' : 'Merchant deactivated.');
    }
}
