<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Routes the Fastify app registers only when PRODUCT_MODE=full. In Mailbox mode they answer exactly like a route
 * that does not exist (404 "Route not found"), before any sign-in check, as before.
 */
class FullModeOnly
{
    public function handle(Request $request, Closure $next): Response
    {
        if (config('mailinfra.product_mode') !== 'full') {
            throw new NotFoundHttpException;
        }

        return $next($request);
    }
}
