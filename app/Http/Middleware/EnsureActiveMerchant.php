<?php

namespace App\Http\Middleware;

use App\Enums\UserRole;
use App\Models\User;
use App\Tenancy\TenantAccess;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class EnsureActiveMerchant
{
    public function __construct(private TenantAccess $tenants) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        abort_unless($user instanceof User && $user->is_active && $user->hasValidRoleAssignment(), 403);
        if ($user->role === UserRole::MerchantAdmin) {
            $merchant = $this->tenants->find($user);
            abort_if($merchant === null, 403);
            $request->attributes->set(TenantContext::class, new TenantContext($merchant->id, $merchant->name));
        }

        return $next($request);
    }
}
