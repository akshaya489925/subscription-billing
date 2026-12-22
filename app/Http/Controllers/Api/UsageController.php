<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreUsageRequest;
use App\Services\UsageIngestionService;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;

final class UsageController extends Controller
{
    public function store(StoreUsageRequest $request, UsageIngestionService $usage): JsonResponse
    {
        $input = $request->validated();
        $tenant = TenantContext::fromRequest($request);
        $result = $usage->ingest(
            $tenant->merchantId,
            $input['event_id'],
            (int) $input['customer_id'],
            (int) $input['units'],
            $request->occurredAt(),
        );
        $event = $result['event'];

        return response()->json([
            'data' => [
                'id' => $event->id,
                'event_id' => $event->event_id,
                'customer_id' => (int) $event->customer_id,
                'subscription_id' => (int) $event->subscription_id,
                'subscription_period_id' => (int) $event->subscription_period_id,
                'units' => (string) $event->units,
                'occurred_at' => $event->occurred_at->format('Y-m-d\TH:i:s.u\Z'),
                'usage_date' => $event->usage_date->toDateString(),
            ],
            'duplicate' => $result['duplicate'],
        ], $result['duplicate'] ? 200 : 201);
    }
}
