<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The sending routes (/api/v1/*, /api/suppressions*, /u/:token) exist only with PRODUCT_MODE=full
 * (apps/api/src/app.ts and routes/index.ts register them only then). In Mailbox mode they answer like any
 * unknown route, before any sign-in check: 404 "Route not found".
 */
class SendingFullMode
{
    public function handle(Request $request, Closure $next): Response
    {
        if (config('mailinfra.product_mode') !== 'full') {
            throw new NotFoundHttpException;
        }

        return $next($request);
    }
}
