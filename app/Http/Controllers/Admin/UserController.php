<?php

namespace App\Http\Controllers\Admin;

use App\Enums\SystemPermission;
use App\Enums\SystemRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ResetTemporaryPasswordRequest;
use App\Http\Requests\Admin\StoreUserRequest;
use App\Http\Requests\Admin\UpdateUserRequest;
use App\Models\Role;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\AuditLogger;
use App\Support\DemoMode;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class UserController extends Controller
{
    public function index(Request $request): Response
    {
        $search = trim((string) $request->query('search', ''));
        $role = trim((string) $request->query('role', ''));
        $status = trim((string) $request->query('status', ''));
        $warehouse = trim((string) $request->query('warehouse', ''));

        $actor = $request->user();
        $actorWarehouseIds = $actor->accessibleWarehouseIds();

        $users = User::query()
            ->with([
                'roles',
                'warehouses' => fn ($query) => $query
                    ->select('warehouses.id', 'warehouses.code', 'warehouses.name', 'warehouses.is_active')
                    ->orderBy('warehouses.code'),
            ])
            ->when($actorWarehouseIds !== null, function ($query) use ($actor, $actorWarehouseIds): void {
                $query->where(function ($visibleQuery) use ($actor, $actorWarehouseIds): void {
                    $visibleQuery->whereKey($actor->id);

                    if ($actorWarehouseIds !== []) {
                        $visibleQuery->orWhere(function ($subQuery) use ($actorWarehouseIds): void {
                            $subQuery->where('has_all_warehouse_access', false)
                                ->whereDoesntHave('roles', fn ($roleQuery) => $roleQuery->where('name', SystemRole::SuperAdmin->value))
                                ->whereDoesntHave('warehouses', fn ($warehouseQuery) => $warehouseQuery->whereNotIn('warehouses.id', $actorWarehouseIds));
                        });
                    }
                });
            })
            ->when($search !== '', function ($query) use ($search): void {
                $needle = '%'.mb_strtolower($search).'%';
                $query->where(function ($subQuery) use ($needle): void {
                    $subQuery->whereRaw('LOWER(name) LIKE ?', [$needle])
                        ->orWhereRaw('LOWER(email) LIKE ?', [$needle]);
                });
            })
            ->when($role !== '', function ($query) use ($role): void {
                $query->whereHas('roles', fn ($roleQuery) => $roleQuery->where('name', $role));
            })
            ->when($status === 'active', fn ($query) => $query->where('is_active', true))
            ->when($status === 'inactive', fn ($query) => $query->where('is_active', false))
            ->when($warehouse === 'all', function ($query): void {
                $query->where(function ($subQuery): void {
                    $subQuery->where('has_all_warehouse_access', true)
                        ->orWhereHas('roles', fn ($roleQuery) => $roleQuery->where('name', SystemRole::SuperAdmin->value));
                });
            })
            ->when($warehouse !== '' && ctype_digit($warehouse), function ($query) use ($warehouse): void {
                $query->whereHas('warehouses', fn ($warehouseQuery) => $warehouseQuery->whereKey((int) $warehouse));
            })
            ->orderBy('name')
            ->paginate(15)
            ->withQueryString()
            ->through(fn (User $user): array => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'phone' => $user->phone,
                'position' => $user->position,
                'is_active' => $user->is_active,
                'must_change_password' => $user->must_change_password,
                'has_all_warehouse_access' => $user->hasAllWarehouseAccess(),
                'warehouses' => $user->hasAllWarehouseAccess()
                    ? []
                    : $user->warehouses
                        ->map(fn (Warehouse $assignedWarehouse): array => [
                            'id' => $assignedWarehouse->id,
                            'code' => $assignedWarehouse->code,
                            'name' => $assignedWarehouse->name,
                            'is_active' => $assignedWarehouse->is_active,
                        ])
                        ->values()
                        ->all(),
                'last_login_at' => $user->last_login_at?->toIso8601String(),
                'role' => $user->roles->first()?->name,
            ]);

        $rolesQuery = Role::query()
            ->orderByDesc('is_system')
            ->orderBy('name');

        if ($this->isSuperAdmin($actor)) {
            $roles = $rolesQuery->pluck('name')->values()->all();
        } else {
            $actorPermissions = $actor->getAllPermissions()->pluck('name')->all();
            $roles = $rolesQuery
                ->with('permissions:id,name')
                ->where('name', '!=', SystemRole::SuperAdmin->value)
                ->get()
                ->filter(fn (Role $candidate): bool => array_diff($candidate->permissions->pluck('name')->all(), $actorPermissions) === [])
                ->pluck('name')
                ->values()
                ->all();
        }

        $warehouses = Warehouse::query()
            ->accessibleBy($request->user())
            ->orderBy('code')
            ->get(['id', 'code', 'name', 'is_active'])
            ->map(fn (Warehouse $item): array => [
                'id' => $item->id,
                'code' => $item->code,
                'name' => $item->name,
                'is_active' => $item->is_active,
            ])
            ->values()
            ->all();

        return Inertia::render('admin/users/Index', [
            'users' => $users,
            'roles' => $roles,
            'warehouses' => $warehouses,
            'filters' => [
                'search' => $search,
                'role' => $role,
                'status' => $status,
                'warehouse' => $warehouse,
            ],
        ]);
    }

    public function store(StoreUserRequest $request): RedirectResponse
    {
        $validated = $request->validated();

        $this->abortUnlessCanTouchSuperAdmin($request->user(), nextRole: $validated['role']);

        $preTargetRole = Role::query()
            ->where('name', $validated['role'])
            ->where('guard_name', 'web')
            ->first();

        if ($preTargetRole !== null) {
            $this->abortUnlessCanAssignRole($request->user(), $preTargetRole);
        }

        $isSuperAdminRole = $validated['role'] === SystemRole::SuperAdmin->value;
        $nextAllAccess = $isSuperAdminRole ? true : (bool) ($validated['has_all_warehouse_access'] ?? true);
        $nextWarehouseIds = $nextAllAccess ? [] : $this->normalizeWarehouseIds($validated['warehouse_ids'] ?? []);

        $this->abortUnlessCanManageWarehouseScope($request->user(), $nextAllAccess, $nextWarehouseIds);

        DB::transaction(function () use ($request, $validated, $nextAllAccess, $nextWarehouseIds): void {
            $targetRole = Role::query()
                ->where('name', $validated['role'])
                ->where('guard_name', 'web')
                ->lockForUpdate()
                ->first();

            if ($targetRole === null) {
                throw ValidationException::withMessages([
                    'role' => 'The selected role is no longer available.',
                ]);
            }

            $this->abortUnlessCanAssignRole($request->user(), $targetRole);

            $user = new User([
                'name' => $validated['name'],
                'email' => $validated['email'],
                'phone' => $validated['phone'] ?? null,
                'position' => $validated['position'] ?? null,
                'password' => $validated['password'],
                'is_active' => true,
                'must_change_password' => true,
                'has_all_warehouse_access' => $nextAllAccess,
            ]);
            $user->email_verified_at = now();
            $user->save();

            $user->syncRoles([$targetRole]);
            $user->warehouses()->sync($nextWarehouseIds);

            AuditLogger::record(
                logName: 'User',
                event: 'role_assigned',
                description: "Assigned initial role {$targetRole->name} to {$user->name}",
                subject: $user,
                causer: $request->user(),
                attributeChanges: [
                    'old' => [],
                    'attributes' => ['role' => $targetRole->name],
                ],
            );

            $nextScopeSnapshot = [
                'scope' => $nextAllAccess ? 'all' : 'specific',
                'warehouses' => $nextAllAccess ? [] : $this->warehouseCodesForIds($nextWarehouseIds),
            ];

            AuditLogger::record(
                logName: 'User',
                event: 'warehouse_access_assigned',
                description: "Assigned warehouse access ({$nextScopeSnapshot['scope']}) to {$user->name}",
                subject: $user,
                causer: $request->user(),
                attributeChanges: [
                    'old' => [],
                    'attributes' => $nextScopeSnapshot,
                ],
            );
        });

        return redirect()->route('admin.users.index')
            ->with('success', 'Staff member created successfully.');
    }

    public function update(UpdateUserRequest $request, User $user): RedirectResponse
    {
        $validated = $request->validated();

        $this->abortUnlessCanTouchSuperAdmin($request->user(), target: $user, nextRole: $validated['role']);
        $this->abortUnlessCanManageTargetPermissions($request->user(), $user);

        $preTargetRole = Role::query()
            ->where('name', $validated['role'])
            ->where('guard_name', 'web')
            ->first();

        if ($preTargetRole !== null) {
            $this->abortUnlessCanAssignRole($request->user(), $preTargetRole);
        }

        $preOldAllAccess = $user->hasAllWarehouseAccess();
        $preOldWarehouseIds = $preOldAllAccess
            ? []
            : $user->warehouses()
                ->pluck('warehouses.id')
                ->map(fn (mixed $id): int => (int) $id)
                ->values()
                ->all();
        [$preNextAllAccess, $preNextWarehouseIds] = $this->resolveUpdatedWarehouseScope($validated, $preOldAllAccess, $preOldWarehouseIds);

        $this->abortUnlessCanManageWarehouseScope(
            $request->user(),
            $preNextAllAccess,
            $preNextWarehouseIds,
            target: $user,
            currentTargetAllAccess: $preOldAllAccess,
            currentTargetWarehouseIds: $preOldWarehouseIds,
        );

        $previousRoleHint = $user->getRoleNames()->first();

        DB::transaction(function () use ($request, $user, $validated, $previousRoleHint): void {
            $roleNamesToLock = array_values(array_unique(array_filter([
                $previousRoleHint,
                $validated['role'],
                SystemRole::SuperAdmin->value,
            ])));

            $lockedRoles = Role::query()
                ->where('guard_name', 'web')
                ->whereIn('name', $roleNamesToLock)
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('name');

            $targetRole = $lockedRoles->get($validated['role']);

            if ($targetRole === null) {
                throw ValidationException::withMessages([
                    'role' => 'The selected role is no longer available.',
                ]);
            }

            $lockedUser = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

            $this->abortUnlessCanTouchSuperAdmin($request->user(), target: $lockedUser, nextRole: $validated['role']);
            $this->abortUnlessCanManageTargetPermissions($request->user(), $lockedUser);
            $this->abortUnlessCanAssignRole($request->user(), $targetRole);

            $currentRole = $lockedUser->getRoleNames()->first();

            if ($request->user()?->is($lockedUser) && $currentRole !== $validated['role']) {
                throw ValidationException::withMessages([
                    'role' => 'You cannot change your own role.',
                ]);
            }
            $oldWarehouses = $lockedUser->warehouses()
                ->orderBy('warehouses.code')
                ->get(['warehouses.id', 'warehouses.code']);
            $oldAllAccess = $currentRole === SystemRole::SuperAdmin->value || (bool) $lockedUser->has_all_warehouse_access;
            $oldWarehouseIds = $oldAllAccess
                ? []
                : $oldWarehouses
                    ->pluck('id')
                    ->map(fn (mixed $id): int => (int) $id)
                    ->values()
                    ->all();
            $oldWarehouseCodes = $oldAllAccess
                ? []
                : $oldWarehouses->pluck('code')->values()->all();

            [$nextAllAccess, $nextWarehouseIds] = $this->resolveUpdatedWarehouseScope($validated, $oldAllAccess, $oldWarehouseIds);

            $this->abortUnlessCanManageWarehouseScope(
                $request->user(),
                $nextAllAccess,
                $nextWarehouseIds,
                target: $lockedUser,
                currentTargetAllAccess: $oldAllAccess,
                currentTargetWarehouseIds: $oldWarehouseIds,
            );

            if (DemoMode::isProtectedUser($lockedUser)) {
                $errors = [];

                if (trim((string) $lockedUser->name) !== trim((string) $validated['name'])) {
                    $errors['name'] = DemoMode::guardMessage();
                }

                if (trim((string) ($lockedUser->phone ?? '')) !== trim((string) ($validated['phone'] ?? ''))) {
                    $errors['phone'] = DemoMode::guardMessage();
                }

                if (trim((string) ($lockedUser->position ?? '')) !== trim((string) ($validated['position'] ?? ''))) {
                    $errors['position'] = DemoMode::guardMessage();
                }

                if (mb_strtolower(trim($lockedUser->email)) !== mb_strtolower(trim($validated['email']))) {
                    $errors['email'] = DemoMode::guardMessage();
                }

                if ($currentRole !== $validated['role']) {
                    $errors['role'] = DemoMode::guardMessage();
                }

                if ($oldAllAccess !== $nextAllAccess || $this->sortedIds($oldWarehouseIds) !== $this->sortedIds($nextWarehouseIds)) {
                    $errors['warehouse_ids'] = DemoMode::guardMessage();
                }

                if ($errors !== []) {
                    throw ValidationException::withMessages($errors);
                }
            }

            if (
                $lockedUser->is_active
                && $currentRole === SystemRole::SuperAdmin->value
                && $validated['role'] !== SystemRole::SuperAdmin->value
                && $this->activeSuperAdminCount() <= 1
            ) {
                throw ValidationException::withMessages([
                    'role' => 'Cannot change role because at least one active Super Admin account must remain.',
                ]);
            }

            $lockedUser->update([
                'name' => $validated['name'],
                'email' => $validated['email'],
                'phone' => $validated['phone'] ?? null,
                'position' => $validated['position'] ?? null,
                'has_all_warehouse_access' => $nextAllAccess,
            ]);

            $lockedUser->syncRoles([$targetRole]);
            $lockedUser->warehouses()->sync($nextWarehouseIds);

            if ($currentRole !== $validated['role']) {
                AuditLogger::record(
                    logName: 'User',
                    event: 'role_changed',
                    description: "Changed role for {$lockedUser->name} from ".($currentRole ?? 'None')." to {$validated['role']}",
                    subject: $lockedUser,
                    causer: $request->user(),
                    attributeChanges: [
                        'old' => ['role' => $currentRole],
                        'attributes' => ['role' => $validated['role']],
                    ],
                );
            }

            $oldScopeSnapshot = [
                'scope' => $oldAllAccess ? 'all' : 'specific',
                'warehouses' => $oldWarehouseCodes,
            ];
            $nextScopeSnapshot = [
                'scope' => $nextAllAccess ? 'all' : 'specific',
                'warehouses' => $nextAllAccess ? [] : $this->warehouseCodesForIds($nextWarehouseIds),
            ];

            if ($oldScopeSnapshot !== $nextScopeSnapshot) {
                AuditLogger::record(
                    logName: 'User',
                    event: 'warehouse_access_updated',
                    description: "Updated warehouse access for {$lockedUser->name}",
                    subject: $lockedUser,
                    causer: $request->user(),
                    attributeChanges: [
                        'old' => $oldScopeSnapshot,
                        'attributes' => $nextScopeSnapshot,
                    ],
                );
            }
        });

        return redirect()->route('admin.users.index')
            ->with('success', 'Staff member updated successfully.');
    }

    public function toggleStatus(Request $request, User $user): RedirectResponse
    {
        $this->abortUnlessCanTouchSuperAdmin($request->user(), target: $user);
        $this->abortUnlessCanManageTargetPermissions($request->user(), $user);
        $this->abortUnlessCanManageWarehouseScope($request->user(), false, [], target: $user, validateNextScope: false);

        $nextActiveState = DB::transaction(function () use ($request, $user): bool {
            Role::query()
                ->where('name', SystemRole::SuperAdmin->value)
                ->where('guard_name', 'web')
                ->lockForUpdate()
                ->first();

            $lockedUser = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

            $this->abortUnlessCanTouchSuperAdmin($request->user(), target: $lockedUser);
            $this->abortUnlessCanManageTargetPermissions($request->user(), $lockedUser);
            $this->abortUnlessCanManageWarehouseScope($request->user(), false, [], target: $lockedUser, validateNextScope: false);

            if (DemoMode::isProtectedUser($lockedUser)) {
                throw ValidationException::withMessages([
                    'status' => DemoMode::guardMessage(),
                ]);
            }

            if ($lockedUser->is_active && $request->user()?->is($lockedUser)) {
                throw ValidationException::withMessages([
                    'status' => 'You cannot deactivate your own account.',
                ]);
            }

            if (
                $lockedUser->is_active
                && $lockedUser->hasRole(SystemRole::SuperAdmin->value)
                && $this->activeSuperAdminCount() <= 1
            ) {
                throw ValidationException::withMessages([
                    'status' => 'Cannot deactivate the last active Super Admin account.',
                ]);
            }

            $nextState = ! $lockedUser->is_active;
            $lockedUser->update(['is_active' => $nextState]);

            return $nextState;
        });

        return redirect()->route('admin.users.index')
            ->with('success', $nextActiveState ? 'Staff account activated.' : 'Staff account deactivated.');
    }

    public function resetPassword(ResetTemporaryPasswordRequest $request, User $user): RedirectResponse
    {
        $this->abortUnlessCanTouchSuperAdmin($request->user(), target: $user);
        $this->abortUnlessCanManageTargetPermissions($request->user(), $user);
        $this->abortUnlessCanManageWarehouseScope($request->user(), false, [], target: $user, validateNextScope: false);

        DB::transaction(function () use ($request, $user): void {
            Role::query()
                ->where('name', SystemRole::SuperAdmin->value)
                ->where('guard_name', 'web')
                ->lockForUpdate()
                ->first();

            $lockedUser = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();

            $this->abortUnlessCanTouchSuperAdmin($request->user(), target: $lockedUser);
            $this->abortUnlessCanManageTargetPermissions($request->user(), $lockedUser);
            $this->abortUnlessCanManageWarehouseScope($request->user(), false, [], target: $lockedUser, validateNextScope: false);

            if (DemoMode::isProtectedUser($lockedUser)) {
                throw ValidationException::withMessages([
                    'password' => DemoMode::guardMessage(),
                ]);
            }

            $lockedUser->forceFill([
                'password' => $request->validated('password'),
                'must_change_password' => true,
                'remember_token' => Str::random(60),
            ])->save();

            if (config('session.driver') === 'database') {
                DB::table(config('session.table', 'sessions'))
                    ->where('user_id', $lockedUser->id)
                    ->delete();
            }

            AuditLogger::record(
                logName: 'User',
                event: 'temporary_password_reset',
                description: "Reset temporary password for {$lockedUser->name}",
                subject: $lockedUser,
                causer: $request->user(),
            );
        });

        return redirect()->route('admin.users.index')
            ->with('success', 'Temporary password has been reset.');
    }

    private function isSuperAdmin(?User $user): bool
    {
        return $user?->hasRole(SystemRole::SuperAdmin->value) ?? false;
    }

    /**
     * @return list<string>
     */
    private function permissionNamesForRole(Role $role): array
    {
        if ($role->name === SystemRole::SuperAdmin->value) {
            return SystemPermission::values();
        }

        return $role->permissions()
            ->pluck('name')
            ->map(fn (mixed $name): string => (string) $name)
            ->values()
            ->all();
    }

    private function abortUnlessCanAssignRole(?User $actor, Role $targetRole): void
    {
        if ($this->isSuperAdmin($actor)) {
            return;
        }

        abort_if($targetRole->name === SystemRole::SuperAdmin->value, 403, 'Only Super Admin can assign the Super Admin role.');

        $actorPermissions = $actor?->getAllPermissions()->pluck('name')->all() ?? [];
        $targetPermissions = $this->permissionNamesForRole($targetRole);

        abort_if(
            array_diff($targetPermissions, $actorPermissions) !== [],
            403,
            'You cannot assign a role with permissions that exceed your own.',
        );
    }

    private function abortUnlessCanManageTargetPermissions(?User $actor, User $target): void
    {
        if ($this->isSuperAdmin($actor)) {
            return;
        }

        abort_if($target->hasRole(SystemRole::SuperAdmin->value), 403, 'Only Super Admin can manage Super Admin accounts.');

        $actorPermissions = $actor?->getAllPermissions()->pluck('name')->all() ?? [];
        $targetPermissions = $target->getAllPermissions()->pluck('name')->all();

        abort_if(
            array_diff($targetPermissions, $actorPermissions) !== [],
            403,
            'You cannot modify a user whose permissions exceed your own.',
        );
    }

    private function abortUnlessCanTouchSuperAdmin(?User $actor, ?User $target = null, ?string $nextRole = null): void
    {
        if ($this->isSuperAdmin($actor)) {
            return;
        }

        $touchesSuperAdmin = $nextRole === SystemRole::SuperAdmin->value
            || ($target !== null && $target->hasRole(SystemRole::SuperAdmin->value));

        abort_if($touchesSuperAdmin, 403, 'Only Super Admin can manage Super Admin accounts.');
    }

    /**
     * @param  list<int>  $nextWarehouseIds
     * @param  list<int>|null  $currentTargetWarehouseIds
     */
    private function abortUnlessCanManageWarehouseScope(
        ?User $actor,
        bool $nextAllAccess,
        array $nextWarehouseIds,
        ?User $target = null,
        ?bool $currentTargetAllAccess = null,
        ?array $currentTargetWarehouseIds = null,
        bool $validateNextScope = true,
    ): void {
        if ($actor === null || $actor->hasAllWarehouseAccess()) {
            return;
        }

        $allowedIds = $actor->accessibleWarehouseIds() ?? [];

        if ($target !== null) {
            $targetAllAccess = $currentTargetAllAccess ?? $target->hasAllWarehouseAccess();
            abort_if($targetAllAccess, 403, 'Scoped administrators cannot modify staff with all-warehouses access.');

            $targetIds = $currentTargetWarehouseIds
                ?? $target->warehouses()
                    ->pluck('warehouses.id')
                    ->map(fn (mixed $id): int => (int) $id)
                    ->all();

            abort_if(
                array_diff($targetIds, $allowedIds) !== [],
                403,
                'Scoped administrators cannot modify staff assigned outside their warehouse scope.',
            );
        }

        if (! $validateNextScope) {
            return;
        }

        abort_if($nextAllAccess, 403, 'Scoped administrators cannot grant all-warehouses access.');
        abort_if(
            array_diff($nextWarehouseIds, $allowedIds) !== [],
            403,
            'Scoped administrators cannot assign warehouses outside their own scope.',
        );
    }

    /**
     * @param  array<string, mixed>  $validated
     * @param  list<int>  $oldWarehouseIds
     * @return array{0: bool, 1: list<int>}
     */
    private function resolveUpdatedWarehouseScope(array $validated, bool $oldAllAccess, array $oldWarehouseIds): array
    {
        if ($validated['role'] === SystemRole::SuperAdmin->value) {
            return [true, []];
        }

        if (array_key_exists('has_all_warehouse_access', $validated)) {
            $nextAllAccess = (bool) $validated['has_all_warehouse_access'];

            return [$nextAllAccess, $nextAllAccess ? [] : $this->normalizeWarehouseIds($validated['warehouse_ids'] ?? [])];
        }

        if (array_key_exists('warehouse_ids', $validated)) {
            return [$oldAllAccess, $oldAllAccess ? [] : $this->normalizeWarehouseIds($validated['warehouse_ids'] ?? [])];
        }

        return [$oldAllAccess, $oldAllAccess ? [] : $oldWarehouseIds];
    }

    /**
     * @param  array<int, mixed>  $ids
     * @return list<int>
     */
    private function normalizeWarehouseIds(array $ids): array
    {
        return array_values(array_unique(array_map(
            'intval',
            array_filter($ids, static fn (mixed $id): bool => is_numeric($id)),
        )));
    }

    /**
     * @param  list<int>  $ids
     * @return list<string>
     */
    private function warehouseCodesForIds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return Warehouse::query()
            ->whereIn('id', $ids)
            ->orderBy('code')
            ->pluck('code')
            ->values()
            ->all();
    }

    /**
     * @param  list<int>  $ids
     * @return list<int>
     */
    private function sortedIds(array $ids): array
    {
        $sorted = array_values(array_unique(array_map('intval', $ids)));
        sort($sorted);

        return $sorted;
    }

    private function activeSuperAdminCount(): int
    {
        return User::query()
            ->where('is_active', true)
            ->role(SystemRole::SuperAdmin->value)
            ->count();
    }
}
