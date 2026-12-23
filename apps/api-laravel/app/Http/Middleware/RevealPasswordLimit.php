<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * 60 password reveals per hour per address (the route's own limit in apps/api/src/routes/index.ts), answered
 * with the body the Fastify API sent. Counts every request, signed in or not, as before.
 */
class RevealPasswordLimit
{
    private const MAX = 60;

    private const WINDOW_SECONDS = 3600;

    public function handle(Request $request, Closure $next): Response
    {
        $key = 'reveal-password:'.$request->ip();
        if (RateLimiter::tooManyAttempts($key, self::MAX)) {
            $retry = RateLimiter::availableIn($key);

            return response()->json(['error' => 'request_error', 'message' => 'Rate limit exceeded, retry in 1 hour'], 429, [
                'Retry-After' => $retry, 'X-RateLimit-Limit' => self::MAX, 'X-RateLimit-Remaining' => 0, 'X-RateLimit-Reset' => $retry,
            ]);
        }
        RateLimiter::hit($key, self::WINDOW_SECONDS);

        return $next($request);
    }
}
