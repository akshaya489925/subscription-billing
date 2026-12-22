<?php

namespace App\Http\Controllers\Management;

use App\Enums\SubscriptionStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\CancelSubscriptionRequest;
use App\Http\Requests\ChangeSubscriptionPlanRequest;
use App\Http\Requests\StoreSubscriptionRequest;
use App\Http\Requests\SubscriptionIndexRequest;
use App\Models\Merchant;
use App\Models\Subscription;
use App\Services\SubscriptionService;
use App\Support\ManagementList;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;

final class SubscriptionController extends Controller
{
    public function __construct(private SubscriptionService $subscriptions) {}

    public function index(SubscriptionIndexRequest $request, Merchant $merchant): View
    {
        $filters = $request->validated();
        $query = $merchant->subscriptions()->with(['customer', 'plan', 'latestPeriod']);

        if (isset($filters['q'])) {
            $search = $filters['q'];
            $query->where(function (Builder $nested) use ($search): void {
                $nested
                    ->whereHas('customer', fn (Builder $customer) => ManagementList::search($customer, $search, ['name', 'email']))
                    ->orWhereHas('latestPeriod', fn (Builder $period) => ManagementList::search($period, $search, ['plan_name']))
                    ->orWhere(function (Builder $fallback) use ($search): void {
                        $fallback->whereDoesntHave('latestPeriod')
                            ->whereHas('plan', fn (Builder $plan) => ManagementList::search($plan, $search, ['name']));
                    });
            });
        }

        if (isset($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        $subscriptions = $query->orderByDesc('started_at')->orderByDesc('id')->paginate(15)
            ->appends($request->safe()->only(['q', 'status']));

        return view('management.subscriptions.index', compact('merchant', 'subscriptions', 'filters'));
    }

    public function create(Merchant $merchant): View
    {
        Gate::authorize('create', [Subscription::class, $merchant]);

        $customers = $merchant->customers()->where('status', true)
            ->whereDoesntHave('subscriptions', fn (Builder $query) => $query->where('status', SubscriptionStatus::Active->value))
            ->orderBy('name')->orderBy('id')->get(['id', 'name', 'email']);
        $plans = $merchant->plans()->where('is_active', true)->orderBy('name')->orderBy('id')->get();

        return view('management.subscriptions.create', compact('merchant', 'customers', 'plans'));
    }

    public function store(StoreSubscriptionRequest $request, Merchant $merchant): RedirectResponse
    {
        $subscription = $this->subscriptions->create($merchant->id, $request->integer('customer_id'), $request->integer('plan_id'));

        return redirect()->route('merchants.subscriptions.show', [$merchant, $subscription])
            ->with('success', 'Subscription created.');
    }

    public function show(Merchant $merchant, Subscription $subscription): View
    {
        Gate::authorize('view', [$subscription, $merchant]);

        $subscription->load(['customer', 'plan', 'latestPeriod', 'pendingPlanChange']);
        $periods = $subscription->periods()->orderByDesc('effective_from')->paginate(15, pageName: 'periods');
        $scheduledChanges = $subscription->scheduledPlanChanges()->orderByDesc('id')->paginate(10, pageName: 'changes');

        return view('management.subscriptions.show', compact('merchant', 'subscription', 'periods', 'scheduledChanges'));
    }

    public function editPlan(Merchant $merchant, Subscription $subscription): View
    {
        Gate::authorize('changePlan', [$subscription, $merchant]);
        abort_unless($subscription->status === SubscriptionStatus::Active, 409, 'Only active subscriptions can change plans.');

        $subscription->load(['customer', 'plan', 'latestPeriod']);
        $plans = $merchant->plans()->where('is_active', true)->whereKeyNot($subscription->plan_id)
            ->orderBy('name')->orderBy('id')->get();

        return view('management.subscriptions.change-plan', compact('merchant', 'subscription', 'plans'));
    }

    public function updatePlan(ChangeSubscriptionPlanRequest $request, Merchant $merchant, Subscription $subscription): RedirectResponse
    {
        $scheduled = $this->subscriptions->changePlan($merchant->id, $subscription, $request->integer('plan_id'));

        return redirect()->route('merchants.subscriptions.show', [$merchant, $subscription])
            ->with('success', $scheduled === null
                ? 'Plan changed immediately.'
                : 'Plan change scheduled for '.$scheduled->effective_at->format('M j, Y H:i').' UTC.');
    }

    public function cancel(CancelSubscriptionRequest $request, Merchant $merchant, Subscription $subscription): RedirectResponse
    {
        $result = $this->subscriptions->cancel($merchant->id, $subscription);

        return redirect()->route('merchants.subscriptions.show', [$merchant, $subscription])
            ->with('success', $result->status === SubscriptionStatus::Cancelled
                ? 'Subscription cancelled.'
                : 'Subscription expired at its last cycle boundary.');
    }
}
