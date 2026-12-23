<?php

namespace App\Http\Controllers\Management;

use App\Services\MerchantDashboard;
use App\Tenancy\TenantContext;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

final class DashboardController
{
    public function __invoke(Request $request, MerchantDashboard $dashboard): JsonResponse
    {
        $merchantId = TenantContext::fromRequest($request)->merchantId;

        return response()->json($dashboard->summarize($merchantId, Date::now('UTC')->toImmutable()));
    }

    public function show(Request $request, MerchantDashboard $dashboard): View|Response
    {
        $tenant = $request->attributes->get(TenantContext::class);
        if ($tenant === null) {
            return view('workspace', ['title' => 'Dashboard']);
        }

        try {
            $analytics = $dashboard->summarize($tenant->merchantId, Date::now('UTC')->toImmutable());
        } catch (QueryException|DomainException $exception) {
            report($exception);

            return response()->view('management.dashboard', ['analytics' => null], 503);
        }

        $trend = array_column($analytics['daily_usage_trend'], 'total_units');

        return view('management.dashboard', ['analytics' => $analytics, 'trendPeak' => max($trend)]);
    }
}
