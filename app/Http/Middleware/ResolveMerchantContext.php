<?php

namespace App\Http\Middleware;

use App\Models\Merchant;
use App\Models\User;
use App\Tenancy\TenantAccess;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class ResolveMerchantContext
{
    public function __construct(private TenantAccess $tenants) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        $selection = $request->route('merchant');
        $merchantId = $selection instanceof Merchant ? $selection->getKey() : $selection;

        if ($merchantId !== null) {
            $merchantId = filter_var($merchantId, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            abort_if($merchantId === false, 404);
        }

        $merchant = $this->tenants->find($user, $merchantId);
        abort_if($merchant === null, 403);

        $request->attributes->set(TenantContext::class, new TenantContext($merchant->id, $merchant->name));

        return $next($request);
    }
}
