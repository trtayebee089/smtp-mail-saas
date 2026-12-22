<?php

use App\Http\Middleware\RequireRole;
use App\Http\Middleware\SecurityHeaders;
use App\Providers\Mail\ProviderError;
use App\Support\ApiError;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull;
use Illuminate\Foundation\Http\Middleware\TrimStrings;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/*
 * The API keeps the Fastify contract exactly (docs/MIGRATION_PLAN_LARAVEL_NUXT_MYSQL.md, section 6.3):
 * same paths, same JSON, same error body { error, message, details? }. So:
 *  - routes are registered without a prefix (they spell out /api/... and /health/...),
 *  - Laravel's web stack (encrypted cookies, its own session and CSRF) is not used: the API has its own
 *    session table, the mi_session cookie and the X-CSRF-Token check (App\Http\Middleware\RequireRole),
 *  - request strings are passed through untouched (no trimming, "" stays ""), as Fastify did.
 */
return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        api: __DIR__.'/../routes/api.php',
        apiPrefix: '',
        commands: __DIR__.'/../routes/console.php',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trustProxies(at: '*');
        $middleware->remove([TrimStrings::class, ConvertEmptyStringsToNull::class]);
        $middleware->append(SecurityHeaders::class);
        $middleware->api(prepend: ['throttle:global']);
        $middleware->alias(['role' => RequireRole::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(fn () => true);
        $exceptions->dontReport([ApiError::class, ProviderError::class]);

        $exceptions->render(function (ApiError $e) {
            return response()->json(array_filter(
                ['error' => $e->errorCode, 'message' => $e->getMessage(), 'details' => $e->details],
                fn ($v) => $v !== null,
            ), $e->status);
        });
        // A provider refused or could not be reached: 422 when retrying cannot help, 502 when it can.
        $exceptions->render(function (ProviderError $e) {
            return response()->json(['error' => 'provider_error', 'message' => $e->getMessage()], $e->permanent ? 422 : 502);
        });
        $exceptions->render(function (ValidationException $e) {
            $parts = [];
            foreach ($e->errors() as $field => $messages) {
                $parts[] = $field.': '.implode(' ', $messages);
            }

            return response()->json([
                'error' => 'validation_error',
                'message' => implode('; ', $parts),
                'details' => $e->errors(),
            ], 400);
        });
        $exceptions->render(function (NotFoundHttpException $e, Request $request) {
            $isModel = $e->getPrevious() instanceof ModelNotFoundException;

            return response()->json(['error' => 'not_found', 'message' => $isModel ? 'Resource not found' : 'Route not found'], 404);
        });
        $exceptions->render(function (ThrottleRequestsException $e) {
            return response()->json(['error' => 'request_error', 'message' => 'Rate limit exceeded, retry in 1 minute'], 429, $e->getHeaders());
        });
        $exceptions->render(function (HttpExceptionInterface $e) {
            if ($e->getStatusCode() >= 500) {
                return null;
            }

            return response()->json(['error' => 'request_error', 'message' => $e->getMessage() ?: 'Request error'], $e->getStatusCode(), $e->getHeaders());
        });
        $exceptions->render(function (Throwable $e) {
            if (config('app.debug')) {
                return null;                                       // Laravel's detailed JSON while developing
            }

            return response()->json(['error' => 'internal_error', 'message' => 'Internal server error'], 500);
        });
    })->create();
