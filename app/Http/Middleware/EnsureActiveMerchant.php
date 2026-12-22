<?php

namespace App\Http\Middleware;

use App\Enums\UserRole;
use App\Models\User;
use App\Tenancy\TenantAccess;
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
        abort_if($user->role === UserRole::MerchantAdmin && $this->tenants->find($user) === null, 403);

        return $next($request);
    }
}
