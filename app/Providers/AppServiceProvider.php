<?php

namespace App\Providers;

use App\Enums\SystemRole;
use App\Models\User;
use App\Support\AuditLogger;
use App\Support\DemoMode;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Events\DiagnosingHealth;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        AuditLogger::bootForensicTap();

        if (DemoMode::isEnabled()) {
            config(['mail.default' => 'log']);
        }

        Gate::before(function (User $user, string $ability): ?bool {
            return $user->hasRole(SystemRole::SuperAdmin->value) ? true : null;
        });

        if (str_starts_with((string) config('app.url'), 'https://')) {
            URL::forceScheme('https');
        }

        Event::listen(DiagnosingHealth::class, function (): void {
            if (DemoMode::isResetInProgress()) {
                throw new \RuntimeException('Demo reset is in progress.');
            }

            DB::select('SELECT 1');

            if (! Schema::hasTable('users') || ! Schema::hasTable('company_profiles')) {
                throw new \RuntimeException('Core database schema is not ready.');
            }
        });

        RateLimiter::for('auth-sensitive', function (Request $request): Limit {
            if ($request->user() !== null) {
                return Limit::perMinute(5)->by($request->ip().'|'.$request->user()->id);
            }

            $email = $request->input('email');
            $identifier = is_string($email) && trim($email) !== ''
                ? mb_strtolower(trim($email))
                : 'guest';

            return Limit::perMinute(5)->by($request->ip().'|'.$identifier);
        });

        RateLimiter::for('erp-writes', function (Request $request): Limit {
            $maxAttempts = DemoMode::isEnabled() ? 30 : 60;

            return Limit::perMinute($maxAttempts)->by(($request->user()?->id ?? 'guest').'|'.$request->ip());
        });
    }
}
