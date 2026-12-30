<?php

namespace App\Http\Controllers\Admin;

use App\Enums\SystemPermission;
use App\Enums\SystemRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreRoleRequest;
use App\Http\Requests\Admin\UpdateRoleRequest;
use App\Models\Role;
use App\Models\User;
use App\Support\AuditLogger;
use App\Support\DemoMode;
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
                'is_system' => $role->is_system,
                'users_count' => (int) $role->users_count,
                'permissions' => $role->name === SystemRole::SuperAdmin->value
                    ? SystemPermission::values()
                    : $role->permissions->pluck('name')->sort()->values()->all(),
            ])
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

        $this->abortUnlessPermissionsWithinCeiling(
            $request->user(),
            $permissions,
            'You cannot assign permissions that exceed your own.',
        );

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
        $nextPermissions = collect($validated['permissions'])->sort()->values()->all();

        $this->abortUnlessCanManageRole($request->user(), $role);
        $this->abortUnlessPermissionsWithinCeiling(
            $request->user(),
            $nextPermissions,
            'You cannot assign permissions that exceed your own.',
        );

        DB::transaction(function () use ($request, $role, $validated, $nextPermissions): void {
            $lockedRole = Role::query()
                ->whereKey($role->id)
                ->lockForUpdate()
                ->firstOrFail();

            $this->abortUnlessCanManageRole($request->user(), $lockedRole);
            $this->abortUnlessPermissionsWithinCeiling(
                $request->user(),
                $nextPermissions,
                'You cannot assign permissions that exceed your own.',
            );

            if ($lockedRole->name === SystemRole::SuperAdmin->value) {
                throw ValidationException::withMessages([
                    'name' => 'The Super Admin role is immutable and cannot be modified.',
                ]);
            }

            if ($lockedRole->is_system && $validated['name'] !== $lockedRole->name) {
                throw ValidationException::withMessages([
                    'name' => 'System roles cannot be renamed.',
                ]);
            }

            if (DemoMode::isEnabled() && $lockedRole->is_system) {
                throw ValidationException::withMessages([
                    'permissions' => DemoMode::SYSTEM_ROLE_LOCKED_MESSAGE,
                ]);
            }

            $previousName = $lockedRole->name;
            $previousPermissions = $lockedRole->permissions()->pluck('name')->sort()->values()->all();

            if ($previousName !== $validated['name']) {
                $lockedRole->update(['name' => $validated['name']]);

                AuditLogger::record(
                    logName: 'Role',
                    event: 'updated',
                    description: "Renamed custom role from {$previousName} to {$lockedRole->name}",
                    subject: $lockedRole,
                    causer: $request->user(),
                    attributeChanges: [
                        'old' => ['name' => $previousName],
                        'attributes' => ['name' => $lockedRole->name],
                    ],
                );
            }

            $lockedRole->syncPermissions($nextPermissions);
            app(PermissionRegistrar::class)->forgetCachedPermissions();

            if ($previousPermissions !== $nextPermissions) {
                AuditLogger::record(
                    logName: 'Role',
                    event: 'permissions_synced',
                    description: "Synced permissions for role {$lockedRole->name}",
                    subject: $lockedRole,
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
        DB::transaction(function () use ($request, $role): void {
            $lockedRole = Role::query()
                ->whereKey($role->id)
                ->lockForUpdate()
                ->firstOrFail();

            $this->abortUnlessCanManageRole($request->user(), $lockedRole);

            if ($lockedRole->is_system) {
                throw ValidationException::withMessages([
                    'role' => 'System roles cannot be deleted.',
                ]);
            }

            if ($lockedRole->users()->exists()) {
                throw ValidationException::withMessages([
                    'role' => 'Cannot delete a custom role that is still assigned to staff accounts.',
                ]);
            }

            $deletedName = $lockedRole->name;
            $previousPermissions = $lockedRole->permissions()->pluck('name')->sort()->values()->all();

            $lockedRole->delete();
            app(PermissionRegistrar::class)->forgetCachedPermissions();

            AuditLogger::record(
                logName: 'Role',
                event: 'deleted',
                description: "Deleted custom role {$deletedName}",
                subject: $lockedRole,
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

    private function isSuperAdmin(?User $user): bool
    {
        return $user?->hasRole(SystemRole::SuperAdmin->value) ?? false;
    }

    /**
     * @param  list<string>  $permissions
     */
    private function abortUnlessPermissionsWithinCeiling(?User $actor, array $permissions, string $message): void
    {
        if ($this->isSuperAdmin($actor)) {
            return;
        }

        $actorPermissions = $actor?->getAllPermissions()->pluck('name')->all() ?? [];

        abort_if(
            array_diff($permissions, $actorPermissions) !== [],
            403,
            $message,
        );
    }

    private function abortUnlessCanManageRole(?User $actor, Role $role): void
    {
        if ($this->isSuperAdmin($actor)) {
            return;
        }

        abort_if(
            $role->name === SystemRole::SuperAdmin->value,
            403,
            'Only Super Admin can manage the Super Admin role.',
        );

        abort_if(
            $actor !== null && $actor->roles()->whereKey($role->id)->exists(),
            403,
            'You cannot modify or delete your own role.',
        );

        $currentPermissions = $role->permissions()
            ->pluck('name')
            ->map(fn (mixed $name): string => (string) $name)
            ->all();

        $this->abortUnlessPermissionsWithinCeiling(
            $actor,
            $currentPermissions,
            'You cannot manage a role with permissions that exceed your own.',
        );
    }
}
