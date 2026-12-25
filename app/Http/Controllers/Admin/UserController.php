<?php

namespace App\Http\Controllers\Admin;

use App\Enums\SystemRole;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ResetTemporaryPasswordRequest;
use App\Http\Requests\Admin\StoreUserRequest;
use App\Http\Requests\Admin\UpdateUserRequest;
use App\Models\Role;
use App\Models\User;
use App\Support\AuditLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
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

        $users = User::query()
            ->with('roles')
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
                'last_login_at' => $user->last_login_at?->toIso8601String(),
                'role' => $user->roles->first()?->name,
            ]);

        $roles = Role::query()
            ->orderByDesc('is_system')
            ->orderBy('name')
            ->pluck('name')
            ->values()
            ->all();

        return Inertia::render('admin/users/Index', [
            'users' => $users,
            'roles' => $roles,
            'filters' => [
                'search' => $search,
                'role' => $role,
                'status' => $status,
            ],
        ]);
    }

    public function store(StoreUserRequest $request): RedirectResponse
    {
        $validated = $request->validated();

        $this->abortUnlessCanTouchSuperAdmin($request->user(), nextRole: $validated['role']);

        DB::transaction(function () use ($validated): void {
            $user = new User([
                'name' => $validated['name'],
                'email' => $validated['email'],
                'phone' => $validated['phone'] ?? null,
                'position' => $validated['position'] ?? null,
                'password' => $validated['password'],
                'is_active' => true,
                'must_change_password' => true,
            ]);
            $user->email_verified_at = now();
            $user->save();

            $user->syncRoles([$validated['role']]);
        });

        return redirect()->route('admin.users.index')
            ->with('success', 'Staff member created successfully.');
    }

    public function update(UpdateUserRequest $request, User $user): RedirectResponse
    {
        $validated = $request->validated();

        $this->abortUnlessCanTouchSuperAdmin($request->user(), target: $user, nextRole: $validated['role']);

        $previousRole = $user->getRoleNames()->first();

        if (
            $user->is_active
            && $previousRole === SystemRole::SuperAdmin->value
            && $validated['role'] !== SystemRole::SuperAdmin->value
            && $this->activeSuperAdminCount() <= 1
        ) {
            throw ValidationException::withMessages([
                'role' => 'Cannot change role because at least one active Super Admin account must remain.',
            ]);
        }

        DB::transaction(function () use ($request, $user, $validated, $previousRole): void {
            $user->update([
                'name' => $validated['name'],
                'email' => $validated['email'],
                'phone' => $validated['phone'] ?? null,
                'position' => $validated['position'] ?? null,
            ]);

            $user->syncRoles([$validated['role']]);

            if ($previousRole !== $validated['role']) {
                AuditLogger::record(
                    logName: 'User',
                    event: 'role_changed',
                    description: "Changed role for {$user->name} from ".($previousRole ?? 'None')." to {$validated['role']}",
                    subject: $user,
                    causer: $request->user(),
                    attributeChanges: [
                        'old' => ['role' => $previousRole],
                        'attributes' => ['role' => $validated['role']],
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

        if ($user->is_active && $request->user()?->is($user)) {
            throw ValidationException::withMessages([
                'status' => 'You cannot deactivate your own account.',
            ]);
        }

        if (
            $user->is_active
            && $user->hasRole(SystemRole::SuperAdmin->value)
            && $this->activeSuperAdminCount() <= 1
        ) {
            throw ValidationException::withMessages([
                'status' => 'Cannot deactivate the last active Super Admin account.',
            ]);
        }

        $nextActiveState = ! $user->is_active;
        $user->update(['is_active' => $nextActiveState]);

        return redirect()->route('admin.users.index')
            ->with('success', $nextActiveState ? 'Staff account activated.' : 'Staff account deactivated.');
    }

    public function resetPassword(ResetTemporaryPasswordRequest $request, User $user): RedirectResponse
    {
        $this->abortUnlessCanTouchSuperAdmin($request->user(), target: $user);

        DB::transaction(function () use ($request, $user): void {
            $user->forceFill([
                'password' => $request->validated('password'),
                'must_change_password' => true,
            ])->save();

            AuditLogger::record(
                logName: 'User',
                event: 'temporary_password_reset',
                description: "Reset temporary password for {$user->name}",
                subject: $user,
                causer: $request->user(),
            );
        });

        return redirect()->route('admin.users.index')
            ->with('success', 'Temporary password has been reset.');
    }

    private function abortUnlessCanTouchSuperAdmin(?User $actor, ?User $target = null, ?string $nextRole = null): void
    {
        if ($actor?->hasRole(SystemRole::SuperAdmin->value)) {
            return;
        }

        $touchesSuperAdmin = $nextRole === SystemRole::SuperAdmin->value
            || ($target !== null && $target->hasRole(SystemRole::SuperAdmin->value));

        abort_if($touchesSuperAdmin, 403, 'Only Super Admin can manage Super Admin accounts.');
    }

    private function activeSuperAdminCount(): int
    {
        return User::query()
            ->where('is_active', true)
            ->role(SystemRole::SuperAdmin->value)
            ->count();
    }
}
