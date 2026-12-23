<?php

namespace App\Http\Controllers\Admin;

use App\Enums\SystemPermission;
use App\Enums\SystemRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreRoleRequest;
use App\Http\Requests\Admin\UpdateRoleRequest;
use App\Models\Role;
use App\Support\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Spatie\Permission\PermissionRegistrar;

class RoleController extends Controller
{
    public function index(): Response
    {
        $roles = Role::query()
            ->with('permissions:id,name')
            ->withCount('users')
            ->orderByDesc('is_system')
            ->orderByRaw('CASE WHEN name = ? THEN 0 ELSE 1 END', [SystemRole::SuperAdmin->value])
            ->orderBy('name')
            ->get()
            ->map(fn (Role $role): array => [
                'id' => $role->id,
                'name' => $role->name,
                'is_system' => (bool) $role->is_system,
                'users_count' => (int) $role->users_count,
                'permissions' => $role->name === SystemRole::SuperAdmin->value
                    ? SystemPermission::values()
                    : $role->permissions->pluck('name')->sort()->values()->all(),
            ])
            ->values()
            ->all();

        return Inertia::render('admin/roles/Index', [
            'roles' => $roles,
            'permissionGroups' => SystemPermission::grouped(),
        ]);
    }

    public function store(StoreRoleRequest $request): RedirectResponse
    {
        $validated = $request->validated();
        $permissions = collect($validated['permissions'])->sort()->values()->all();

        DB::transaction(function () use ($request, $validated, $permissions): void {
            $role = Role::create([
                'name' => $validated['name'],
                'guard_name' => 'web',
                'is_system' => false,
            ]);

            $role->syncPermissions($permissions);
            app(PermissionRegistrar::class)->forgetCachedPermissions();

            AuditLogger::record(
                logName: 'Role',
                event: 'created',
                description: "Created custom role {$role->name}",
                subject: $role,
                causer: $request->user(),
                attributeChanges: [
                    'old' => [],
                    'attributes' => [
                        'name' => $role->name,
                        'is_system' => false,
                        'permissions' => $permissions,
                    ],
                ],
            );
        });

        return redirect()->route('admin.roles.index')
            ->with('success', 'Custom role created successfully.');
    }

    public function update(UpdateRoleRequest $request, Role $role): RedirectResponse
    {
        $validated = $request->validated();

        if ($role->name === SystemRole::SuperAdmin->value) {
            throw ValidationException::withMessages([
                'name' => 'The Super Admin role is immutable and cannot be modified.',
            ]);
        }

        if ($role->is_system && $validated['name'] !== $role->name) {
            throw ValidationException::withMessages([
                'name' => 'System roles cannot be renamed.',
            ]);
        }

        $previousName = $role->name;
        $previousPermissions = $role->permissions()->pluck('name')->sort()->values()->all();
        $nextPermissions = collect($validated['permissions'])->sort()->values()->all();

        DB::transaction(function () use ($request, $role, $validated, $previousName, $previousPermissions, $nextPermissions): void {
            if (! $role->is_system && $previousName !== $validated['name']) {
                $role->update(['name' => $validated['name']]);

                AuditLogger::record(
                    logName: 'Role',
                    event: 'updated',
                    description: "Renamed custom role from {$previousName} to {$role->name}",
                    subject: $role,
                    causer: $request->user(),
                    attributeChanges: [
                        'old' => ['name' => $previousName],
                        'attributes' => ['name' => $role->name],
                    ],
                );
            }

            $role->syncPermissions($nextPermissions);
            app(PermissionRegistrar::class)->forgetCachedPermissions();

            if ($previousPermissions !== $nextPermissions) {
                AuditLogger::record(
                    logName: 'Role',
                    event: 'permissions_synced',
                    description: "Synced permissions for role {$role->name}",
                    subject: $role,
                    causer: $request->user(),
                    attributeChanges: [
                        'old' => ['permissions' => $previousPermissions],
                        'attributes' => ['permissions' => $nextPermissions],
                    ],
                );
            }
        });

        return redirect()->route('admin.roles.index')
            ->with('success', 'Role permissions updated successfully.');
    }

    public function destroy(Request $request, Role $role): RedirectResponse
    {
        if ($role->is_system || $role->name === SystemRole::SuperAdmin->value) {
            throw ValidationException::withMessages([
                'role' => 'System roles cannot be deleted.',
            ]);
        }

        if ($role->users()->count() > 0) {
            throw ValidationException::withMessages([
                'role' => 'Cannot delete a custom role that is still assigned to staff accounts.',
            ]);
        }

        $deletedName = $role->name;
        $previousPermissions = $role->permissions()->pluck('name')->sort()->values()->all();

        DB::transaction(function () use ($request, $role, $deletedName, $previousPermissions): void {
            $role->delete();
            app(PermissionRegistrar::class)->forgetCachedPermissions();

            AuditLogger::record(
                logName: 'Role',
                event: 'deleted',
                description: "Deleted custom role {$deletedName}",
                subject: $role,
                causer: $request->user(),
                attributeChanges: [
                    'old' => [
                        'name' => $deletedName,
                        'is_system' => false,
                        'permissions' => $previousPermissions,
                    ],
                    'attributes' => [],
                ],
            );
        });

        return redirect()->route('admin.roles.index')
            ->with('success', 'Custom role deleted successfully.');
    }
}
