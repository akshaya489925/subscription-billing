<?php

use App\Http\Middleware\EnsureActiveMerchant;
use App\Http\Middleware\EnsureActiveUser;
use App\Http\Middleware\EnsureUserRole;
use App\Http\Middleware\RequireMerchantToken;
use App\Http\Middleware\ResolveMerchantContext;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Middleware\ThrottleRequestsWithRedis;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function (): void {
            Route::middleware('api')->group(__DIR__.'/../routes/usage.php');
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->redirectGuestsTo(fn (Request $request) => $request->is('api', 'api/*', 'usage') ? null : route('login'));
        $middleware->redirectUsersTo(fn () => route('dashboard'));
        $middleware->trimStrings(except: [fn (Request $request): bool => $request->is('api/usage', 'usage')]);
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
        foreach ([EnsureActiveUser::class, EnsureUserRole::class, RequireMerchantToken::class, ResolveMerchantContext::class, CheckAbilities::class] as $check) {
            $middleware->prependToPriorityList(
                [ThrottleRequests::class, ThrottleRequestsWithRedis::class, SubstituteBindings::class],
                $check,
            );
        }
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request): bool => $request->is('api', 'api/*', 'usage') || $request->expectsJson(),
        );

        $exceptions->render(function (HttpExceptionInterface $exception, Request $request): ?JsonResponse {
            $status = $exception->getStatusCode();
            if (! $request->routeIs('usage.store', 'api.usage.store') || $status < 400 || $status >= 500) {
                return null;
            }

            return response()->json([
                'message' => $exception->getMessage() ?: Response::$statusTexts[$status],
            ], $status, $exception->getHeaders());
        });
    })->create();
