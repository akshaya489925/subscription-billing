<?php

namespace App\Http\Controllers\Management;

use App\Http\Controllers\Controller;
use App\Http\Requests\UsageEventIndexRequest;
use App\Models\Merchant;
use App\Models\UsageEvent;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use Illuminate\View\View;

final class UsageEventController extends Controller
{
    public function index(UsageEventIndexRequest $request, Merchant $merchant): View
    {
        $filters = $request->safe()->only(['from', 'to', 'customer', 'event_id']);
        $filters['to'] ??= Date::now('UTC')->toDateString();
        $filters['from'] ??= CarbonImmutable::parse($filters['to'], 'UTC')->subDays(6)->toDateString();

        $query = UsageEvent::forMerchant($merchant->id)->toBase()
            ->whereBetween('usage_date', [$filters['from'], $filters['to']]);

        if (isset($filters['event_id'])) {
            $query->where('event_id', $filters['event_id']);
        }

        if (isset($filters['customer'])) {
            $input = $filters['customer'];
            $customerId = ctype_digit($input)
                ? $merchant->customers()->whereKey($input)->value('id')
                : $merchant->customers()->where('email', Str::lower($input))->value('id');

            $query->where('customer_id', $customerId ?? 0);
        }

        // The InnoDB tenant/date/customer index is ordered by the PK after customer_id.
        $events = $query->orderByDesc('usage_date')->orderByDesc('customer_id')->orderByDesc('id')
            ->cursorPaginate(25, ['id', 'event_id', 'customer_id', 'subscription_id', 'units', 'occurred_at', 'usage_date'])
            ->appends($filters);
        $customers = $merchant->customers()->whereIn('id', $events->getCollection()->pluck('customer_id')->unique())
            ->pluck('name', 'id');

        return view('management.usage-events.index', compact('merchant', 'events', 'filters', 'customers'));
    }
}
