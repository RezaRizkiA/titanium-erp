<?php

use App\Http\Middleware\EnsureDemoNotResetting;
use App\Http\Middleware\EnsureIdempotentRequest;
use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Spatie\Permission\Middleware\PermissionMiddleware;
use Symfony\Component\HttpFoundation\Response;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function (): void {
            Route::middleware(['web', 'auth'])
                ->prefix('admin')
                ->name('admin.')
                ->group(base_path('routes/admin.php'));

            Route::middleware(['web', 'auth'])
                ->prefix('master')
                ->name('master.')
                ->group(base_path('routes/master.php'));

            Route::middleware(['web', 'auth'])
                ->prefix('inventory')
                ->name('inventory.')
                ->group(base_path('routes/inventory.php'));

            Route::middleware(['web', 'auth'])
                ->prefix('procurement')
                ->name('procurement.')
                ->group(base_path('routes/procurement.php'));

            Route::middleware(['web', 'auth'])
                ->prefix('sales')
                ->name('sales.')
                ->group(base_path('routes/sales.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->web(prepend: [
            EnsureDemoNotResetting::class,
        ]);

        $middleware->web(append: [
            SecurityHeaders::class,
            AuthenticateSession::class,
            EnsureUserIsActive::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);

        $middleware->alias([
            'permission' => PermissionMiddleware::class,
            'idempotent' => EnsureIdempotentRequest::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->respond(function (Response $response, Throwable $exception, Request $request) {
            if ($request->is('up') || ($request->expectsJson() && ! $request->header('X-Inertia'))) {
                return $response;
            }

            $status = $response->getStatusCode();

            if ($status === 419) {
                $redirectStatus = $request->header('X-Inertia') && in_array($request->method(), ['PUT', 'PATCH', 'DELETE'], true)
                    ? 303
                    : 302;

                return redirect()->back($redirectStatus)->with('error', 'The page expired, please try again.');
            }

            $shouldRenderErrorPage = in_array($status, [403, 404, 429, 503], true)
                || ($status === 500 && ! app()->hasDebugModeEnabled());

            if (! $shouldRenderErrorPage) {
                return $response;
            }

            $preservedHeaders = [];
            foreach ($response->headers->all() as $headerName => $values) {
                $lowerName = strtolower($headerName);
                if ($lowerName === 'retry-after' || str_starts_with($lowerName, 'x-ratelimit-')) {
                    $preservedHeaders[$headerName] = $values;
                }
            }

            try {
                $errorResponse = Inertia::render('Error', [
                    'status' => $status,
                ])->toResponse($request)->setStatusCode($status);
            } catch (Throwable) {
                $errorResponse = response()->view('errors.503', [
                    'status' => $status,
                ], $status);
            }

            foreach ($preservedHeaders as $headerName => $values) {
                $errorResponse->headers->set($headerName, $values);
            }

            return $errorResponse;
        });
    })->create();
