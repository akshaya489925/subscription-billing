<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

final class ThrottleUsageToken
{
    public function __construct(private RateLimiter $limiter) {}

    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->user()?->currentAccessToken();
        abort_unless($token instanceof PersonalAccessToken, 401);

        $key = 'usage-token:'.$token->getKey();
        $limit = max(1, config('usage.requests_per_minute'));
        // Compare the incremented count so shared cache backends can arbitrate concurrent requests.
        $attempts = $this->limiter->hit($key, 60);
        $headers = [
            'X-RateLimit-Limit' => $limit,
            'X-RateLimit-Remaining' => max(0, $limit - $attempts),
        ];

        if ($attempts > $limit) {
            $retryAfter = max(1, $this->limiter->availableIn($key));

            return response()->json(['message' => 'Usage request limit exceeded.'], 429, $headers + [
                'Retry-After' => $retryAfter,
                'X-RateLimit-Reset' => Date::now()->timestamp + $retryAfter,
            ]);
        }

        $response = $next($request);
        $response->headers->add($headers);

        return $response;
    }
}
