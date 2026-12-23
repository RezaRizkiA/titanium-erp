<?php

namespace App\Http\Controllers\Admin;

use App\Enums\SystemPermission;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\UpdateCompanyProfileRequest;
use App\Models\CompanyProfile;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;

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
        $validated = $request->validated();
        $profile = CompanyProfile::current();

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
            $previousLogoPath = $profile->logo_path;
            $newLogoPath = $request->file('logo')->store('company-logos', 'public');
            $data['logo_path'] = $newLogoPath;

            $profile->update($data);

            if ($previousLogoPath !== null && $previousLogoPath !== $newLogoPath) {
                Storage::disk('public')->delete($previousLogoPath);
            }
        } else {
            $profile->update($data);
        }

        return redirect()->route('admin.company-profile.edit')
            ->with('success', 'Company profile updated successfully.');
    }

    public function destroyLogo(): RedirectResponse
    {
        $profile = CompanyProfile::current();
        $previousLogoPath = $profile->logo_path;

        if ($previousLogoPath !== null) {
            $profile->update(['logo_path' => null]);
            Storage::disk('public')->delete($previousLogoPath);
        }

        return redirect()->route('admin.company-profile.edit')
            ->with('success', 'Company logo removed successfully.');
    }
}
