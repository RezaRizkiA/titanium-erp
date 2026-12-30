<?php

namespace App\Http\Middleware;

use App\Support\DemoMode;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureDemoNotResetting
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (DemoMode::isResetInProgress()) {
            $headers = [
                'Retry-After' => '15',
                'Cache-Control' => 'no-store, no-cache, must-revalidate',
            ];

            if ($request->expectsJson() && ! $request->header('X-Inertia')) {
                return response()->json([
                    'message' => 'Daily demo reset is in progress. Please retry shortly.',
                ], 503, $headers);
            }

            return response()->view('errors.demo-resetting', [], 503, $headers);
        }

        return $next($request);
    }
}
