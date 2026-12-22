<?php

namespace App\Http\Controllers\Management;

use App\Http\Requests\ChangeRecordStatusRequest;
use App\Http\Requests\ManagementIndexRequest;
use App\Http\Requests\SavePlanRequest;
use App\Models\Merchant;
use App\Models\Plan;
use App\Support\ManagementList;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

final class PlanController extends ManagementController
{
    private const DUPLICATE = 'This merchant already has a plan with that name.';

    public function index(ManagementIndexRequest $request, Merchant $merchant): View
    {
        Gate::authorize('viewAny', [Plan::class, $merchant]);
        $filters = $request->validated();
        $plans = ManagementList::paginate(
            Plan::forMerchant($merchant->id),
            $filters,
            ['name'], 'is_active',
        );

        return view('management.plans.index', compact('merchant', 'plans', 'filters'));
    }

    public function create(Merchant $merchant): View
    {
        Gate::authorize('create', [Plan::class, $merchant]);

        return view('management.plans.form', ['merchant' => $merchant, 'plan' => new Plan]);
    }

    public function store(SavePlanRequest $request, Merchant $merchant): RedirectResponse
    {
        $plan = $this->saveUnique(
            fn () => $merchant->plans()->create($request->validated()),
            'name',
            self::DUPLICATE,
        );

        return redirect()->route('merchants.plans.show', [$merchant, $plan])->with('success', 'Plan created.');
    }

    public function show(Merchant $merchant, Plan $plan): View
    {
        Gate::authorize('view', [$plan, $merchant]);

        return view('management.plans.show', compact('merchant', 'plan'));
    }

    public function edit(Merchant $merchant, Plan $plan): View
    {
        Gate::authorize('update', [$plan, $merchant]);

        return view('management.plans.form', compact('merchant', 'plan'));
    }

    public function update(SavePlanRequest $request, Merchant $merchant, Plan $plan): RedirectResponse
    {
        $this->saveUnique(fn () => $plan->update($request->validated()), 'name', self::DUPLICATE);

        return redirect()->route('merchants.plans.show', [$merchant, $plan])->with('success', 'Plan updated.');
    }

    public function changeStatus(ChangeRecordStatusRequest $request, Merchant $merchant, Plan $plan): RedirectResponse
    {
        $active = $request->boolean('active');
        $plan->update(['is_active' => $active]);

        return redirect()->route('merchants.plans.show', [$merchant, $plan])
            ->with('success', $active ? 'Plan activated.' : 'Plan deactivated.');
    }
}
