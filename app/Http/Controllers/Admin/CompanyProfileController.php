<?php

namespace App\Http\Controllers\Admin;

use App\Enums\SystemPermission;
use App\Http\Controllers\Controller;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Requests\Admin\UpdateCompanyProfileRequest;
use App\Models\CompanyProfile;
use App\Support\DemoMode;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class CompanyProfileController extends Controller
{
    public function edit(Request $request): Response
    {
        $profile = CompanyProfile::current();

        return Inertia::render('admin/company-profile/Edit', [
            'profile' => [
                'id' => $profile->id,
                'name' => $profile->name,
                'tax_id' => $profile->tax_id,
                'email' => $profile->email,
                'phone' => $profile->phone,
                'address' => $profile->address,
                'currency_code' => $profile->currency_code,
                'logo_url' => $profile->logoUrl(),
            ],
            'canUpdate' => $request->user()?->can(SystemPermission::CompanyProfileUpdate->value) ?? false,
        ]);
    }

    public function update(UpdateCompanyProfileRequest $request): RedirectResponse
    {
        if (DemoMode::isEnabled()) {
            throw ValidationException::withMessages([
                'name' => DemoMode::COMPANY_PROFILE_LOCKED_MESSAGE,
            ]);
        }

        $validated = $request->validated();
        CompanyProfile::current();

        $data = [
            'name' => $validated['name'],
            'currency_code' => 'IDR',
        ];

        foreach (['tax_id', 'email', 'phone', 'address'] as $field) {
            if (array_key_exists($field, $validated)) {
                $data[$field] = $validated[$field];
            }
        }

        if ($request->hasFile('logo')) {
            $newLogoPath = $request->file('logo')->store('company-logos', 'public');

            if ($newLogoPath === false) {
                throw ValidationException::withMessages([
                    'logo' => 'Failed to upload company logo. Please try again.',
                ]);
            }

            $data['logo_path'] = $newLogoPath;
            $previousLogoPath = null;

            try {
                DB::transaction(function () use ($data, &$previousLogoPath): void {
                    $profile = CompanyProfile::query()->whereKey(1)->lockForUpdate()->firstOrFail();
                    $previousLogoPath = $profile->logo_path;
                    $profile->update($data);
                });
            } catch (Throwable $exception) {
                rescue(fn () => Storage::disk('public')->delete($newLogoPath), report: false);

                throw $exception;
            }

            if ($previousLogoPath !== null && $previousLogoPath !== $newLogoPath) {
                Storage::disk('public')->delete($previousLogoPath);
            }
        } else {
            DB::transaction(function () use ($data): void {
                $profile = CompanyProfile::query()->whereKey(1)->lockForUpdate()->firstOrFail();
                $profile->update($data);
            });
        }

        Cache::forget(HandleInertiaRequests::COMPANY_PROFILE_CACHE_KEY);

        return redirect()->route('admin.company-profile.edit')
            ->with('success', 'Company profile updated successfully.');
    }

    public function destroyLogo(): RedirectResponse
    {
        if (DemoMode::isEnabled()) {
            throw ValidationException::withMessages([
                'logo' => DemoMode::COMPANY_PROFILE_LOCKED_MESSAGE,
            ]);
        }

        CompanyProfile::current();
        $previousLogoPath = null;

        DB::transaction(function () use (&$previousLogoPath): void {
            $profile = CompanyProfile::query()->whereKey(1)->lockForUpdate()->firstOrFail();
            $previousLogoPath = $profile->logo_path;

            if ($previousLogoPath !== null) {
                $profile->update(['logo_path' => null]);
            }
        });

        if ($previousLogoPath !== null) {
            Storage::disk('public')->delete($previousLogoPath);
        }

        Cache::forget(HandleInertiaRequests::COMPANY_PROFILE_CACHE_KEY);

        return redirect()->route('admin.company-profile.edit')
            ->with('success', 'Company logo removed successfully.');
    }
}
