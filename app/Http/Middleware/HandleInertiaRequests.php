<?php

namespace App\Http\Middleware;

use App\Enums\SystemRole;
use App\Models\CompanyProfile;
use App\Support\DemoMode;
use Illuminate\Foundation\Inspiring;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Inertia\Middleware;
use Throwable;

class HandleInertiaRequests extends Middleware
{
    public const COMPANY_PROFILE_CACHE_KEY = 'company_profile:shared';

    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        [$message, $author] = str(Inspiring::quotes()->random())->explode('-');

        $user = $request->user();

        return [
            ...parent::share($request),
            'name' => config('app.name'),
            'quote' => ['message' => trim($message), 'author' => trim($author)],
            'company' => $this->sharedCompanyProfile(),
            'auth' => [
                'user' => $user ? [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'phone' => $user->phone,
                    'position' => $user->position,
                    'is_active' => $user->is_active,
                    'must_change_password' => $user->must_change_password,
                    'has_all_warehouse_access' => $user->hasAllWarehouseAccess(),
                    'last_login_at' => $user->last_login_at?->toISOString(),
                    'email_verified_at' => $user->email_verified_at?->toISOString(),
                    'created_at' => $user->created_at?->toISOString(),
                    'updated_at' => $user->updated_at?->toISOString(),
                ] : null,
                'roles' => $user ? $user->getRoleNames()->values()->all() : [],
                'permissions' => $user ? $user->getAllPermissions()->pluck('name')->values()->all() : [],
                'is_super_admin' => $user ? $user->hasRole(SystemRole::SuperAdmin->value) : false,
                'warehouse_scope' => $user ? [
                    'has_all_access' => $user->hasAllWarehouseAccess(),
                    'warehouse_ids' => $user->hasAllWarehouseAccess() ? [] : ($user->accessibleWarehouseIds() ?? []),
                ] : [
                    'has_all_access' => false,
                    'warehouse_ids' => [],
                ],
            ],
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
            ],
            'demo' => DemoMode::isEnabled()
                ? [
                    'enabled' => true,
                    'reset_time' => (string) config('demo.reset_time', '03:00'),
                    'reset_timezone' => (string) config('demo.reset_timezone', 'Asia/Jakarta'),
                ]
                : [
                    'enabled' => false,
                ],
        ];
    }

    /**
     * @return array{name: string, logo_url: string|null, currency_code: string}
     */
    protected function sharedCompanyProfile(): array
    {
        try {
            /** @var array{name: string, logo_url: string|null, currency_code: string} */
            return Cache::remember(self::COMPANY_PROFILE_CACHE_KEY, 300, static function (): array {
                $company = CompanyProfile::query()->find(1);

                return [
                    'name' => $company?->name ?? 'PT Titanium Jaya Distribusi',
                    'logo_url' => $company?->logoUrl(),
                    'currency_code' => $company?->currency_code ?? 'IDR',
                ];
            });
        } catch (Throwable) {
            try {
                $company = CompanyProfile::query()->find(1);

                return [
                    'name' => $company?->name ?? 'PT Titanium Jaya Distribusi',
                    'logo_url' => $company?->logoUrl(),
                    'currency_code' => $company?->currency_code ?? 'IDR',
                ];
            } catch (Throwable) {
                return [
                    'name' => 'PT Titanium Jaya Distribusi',
                    'logo_url' => null,
                    'currency_code' => 'IDR',
                ];
            }
        }
    }
}
