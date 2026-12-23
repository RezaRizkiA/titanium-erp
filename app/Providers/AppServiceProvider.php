<?php

namespace App\Providers;

use App\Enums\SystemRole;
use App\Models\User;
use App\Support\AuditLogger;
use Illuminate\Support\Facades\Gate;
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
    }
}
