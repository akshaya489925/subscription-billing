<?php

namespace App\Http\Controllers\Management;

use App\Services\MerchantDashboard;
use App\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;

final class DashboardController
{
    public function __invoke(Request $request, MerchantDashboard $dashboard): JsonResponse
    {
        $merchantId = TenantContext::fromRequest($request)->merchantId;

        return response()->json($dashboard->summarize($merchantId, Date::now('UTC')->toImmutable()));
    }
}
