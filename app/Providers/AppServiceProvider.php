<?php

namespace App\Providers;

use App\Enums\SystemRole;
use App\Models\User;
use App\Support\AuditLogger;
use Illuminate\Foundation\Events\DiagnosingHealth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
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

        Gate::before(function (User $user, string $ability): ?bool {
            return $user->hasRole(SystemRole::SuperAdmin->value) ? true : null;
        });

        if (str_starts_with((string) config('app.url'), 'https://')) {
            URL::forceScheme('https');
        }

        Event::listen(DiagnosingHealth::class, fn () => DB::select('SELECT 1'));
    }
}
