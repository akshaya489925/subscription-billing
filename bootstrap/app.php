<?php

use App\Http\Middleware\EnsureActiveMerchant;
use App\Http\Middleware\EnsureActiveUser;
use App\Http\Middleware\EnsureUserRole;
use App\Http\Middleware\RequireMerchantToken;
use App\Http\Middleware\ResolveMerchantContext;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->redirectGuestsTo(fn (Request $request) => $request->is('api', 'api/*') ? null : route('login'));
        $middleware->redirectUsersTo(fn () => route('dashboard'));
        $middleware->alias([
            'user.active' => EnsureActiveUser::class,
            'merchant.active' => EnsureActiveMerchant::class,
            'role' => EnsureUserRole::class,
            'tenant' => ResolveMerchantContext::class,
            'token.merchant' => RequireMerchantToken::class,
            'abilities' => CheckAbilities::class,
        ]);
        $middleware->group('merchant-api', ['auth:sanctum', 'user.active', 'token.merchant', 'tenant']);

        // Authorize the merchant before binding any of its child records.
        foreach ([EnsureActiveUser::class, EnsureUserRole::class, RequireMerchantToken::class, ResolveMerchantContext::class] as $check) {
            $middleware->prependToPriorityList(SubstituteBindings::class, $check);
        }
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request): bool => $request->is('api', 'api/*') || $request->expectsJson(),
        );
    })->create();
