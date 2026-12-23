<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The go-live and warm-up routes exist only with PRODUCT_MODE=full (apps/api/src/app.ts registers them only then).
 * In Mailbox mode they answer like any unknown route, before any sign-in check: 404 "Route not found".
 */
class InsightsFullMode
{
    public function handle(Request $request, Closure $next): Response
    {
        if (config('mailinfra.product_mode') !== 'full') {
            throw new NotFoundHttpException;
        }

        return $next($request);
    }
}
