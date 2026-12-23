<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * The file with passwords may be asked for 10 times per hour per IP address, like the Fastify route
 * (rateLimit: { max: 10, timeWindow: '1 hour' }). Every request counts, also a refused one, because the limit
 * is checked before the sign-in and role checks, as it was.
 */
class PasswordExportLimit
{
    public const MAX = 10;

    public function handle(Request $request, Closure $next): Response
    {
        $key = 'password-export:'.$request->ip();
        if (RateLimiter::tooManyAttempts($key, self::MAX)) {
            return response()->json(['error' => 'request_error', 'message' => 'Rate limit exceeded, retry in 1 hour'], 429, ['Retry-After' => RateLimiter::availableIn($key)]);
        }
        RateLimiter::hit($key, 3600);

        return $next($request);
    }
}
