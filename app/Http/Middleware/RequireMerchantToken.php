<?php

namespace App\Http\Middleware;

use App\Enums\UserRole;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

final class RequireMerchantToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $token = $user instanceof User ? $user->currentAccessToken() : null;

        abort_unless($request->bearerToken() && $token instanceof PersonalAccessToken, 401);
        abort_unless(
            $user->is_active && $user->hasValidRoleAssignment() && $user->role === UserRole::MerchantAdmin
                && $token->merchant_id !== null && (int) $token->merchant_id === $user->merchant_id,
            403,
        );

        return $next($request);
    }
}
