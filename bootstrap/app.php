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
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Support\Facades\Route;
use Spatie\Permission\Middleware\PermissionMiddleware;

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
        //
    })->create();
