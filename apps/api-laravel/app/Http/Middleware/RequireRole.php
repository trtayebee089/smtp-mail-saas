<?php

namespace App\Http\Middleware;

use App\Services\Auth;
use App\Support\ApiError;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Port of requireRole() in apps/api/src/auth/auth.ts. Usage: ->middleware('role:operator').
 * Authenticates, enforces the X-CSRF-Token header for cookie sessions on unsafe methods, and the minimum role.
 */
class RequireRole
{
    public function handle(Request $request, Closure $next, string $min = 'viewer'): Response
    {
        $actor = Auth::resolveActor($request);
        if ($actor->via === 'session' && ! in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true)) {
            $header = $request->header('X-CSRF-Token');
            if (! is_string($header) || ! $actor->csrfToken || ! hash_equals($actor->csrfToken, $header)) {
                throw ApiError::forbidden('Missing or invalid CSRF token');
            }
        }
        if (! $actor->atLeast($min)) {
            throw ApiError::forbidden("Requires $min role");
        }

        return $next($request);
    }
}
