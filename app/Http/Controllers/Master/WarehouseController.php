<?php

namespace App\Http\Controllers\Master;

use App\Http\Controllers\Controller;
use App\Http\Requests\Master\StoreWarehouseRequest;
use App\Http\Requests\Master\UpdateWarehouseRequest;
use App\Models\Warehouse;
use App\Support\DemoMode;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class WarehouseController extends Controller
{
    public function index(Request $request): Response
    {
        $search = trim((string) $request->query('search', ''));
        $status = trim((string) $request->query('status', ''));

        $warehouses = Warehouse::query()
            ->accessibleBy($request->user())
            ->when($search !== '', function ($query) use ($search): void {
                $needle = '%'.mb_strtolower($search).'%';
                $query->where(function ($subQuery) use ($needle): void {
                    $subQuery->whereRaw('LOWER(code) LIKE ?', [$needle])
                        ->orWhereRaw('LOWER(name) LIKE ?', [$needle])
                        ->orWhereRaw("LOWER(COALESCE(pic_name, '')) LIKE ?", [$needle]);
                });
            })
            ->when($status === 'active', fn ($query) => $query->where('is_active', true))
            ->when($status === 'inactive', fn ($query) => $query->where('is_active', false))
            ->orderBy('code')
            ->paginate(15)
            ->withQueryString()
            ->through(fn (Warehouse $warehouse): array => [
                'id' => $warehouse->id,
                'code' => $warehouse->code,
                'name' => $warehouse->name,
                'address' => $warehouse->address,
                'phone' => $warehouse->phone,
                'pic_name' => $warehouse->pic_name,
                'is_active' => $warehouse->is_active,
            ]);

        return Inertia::render('master/warehouses/Index', [
            'warehouses' => $warehouses,
            'filters' => [
                'search' => $search,
                'status' => $status,
            ],
        ]);
    }

    public function store(StoreWarehouseRequest $request): RedirectResponse
    {
        abort_unless($request->user()?->hasAllWarehouseAccess(), 403, 'Only users with all-warehouse access can create warehouses.');

        $validated = $request->validated();
        $limit = DemoMode::quotaLimit('warehouses');

        if ($limit !== null) {
            DB::transaction(function () use ($validated, $limit): void {
                if (DB::getDriverName() === 'pgsql') {
                    DB::statement('SELECT pg_advisory_xact_lock(hashtext(?))', ['demo-quota:warehouses']);
                }

                if (Warehouse::query()->count() >= $limit) {
                    throw ValidationException::withMessages([
                        'code' => DemoMode::quotaExceededMessage('warehouses', $limit),
                    ]);
                }

                Warehouse::query()->create($validated);
            });
        } else {
            Warehouse::query()->create($validated);
        }

        return redirect()->route('master.warehouses.index')
            ->with('success', 'Warehouse created successfully.');
    }

    public function update(UpdateWarehouseRequest $request, Warehouse $warehouse): RedirectResponse
    {
        abort_unless($request->user()?->canAccessWarehouse($warehouse), 403, 'You do not have access to this warehouse.');

        $validated = $request->validated();

        DB::transaction(function () use ($warehouse, $validated): void {
            $lockedWarehouse = Warehouse::query()->whereKey($warehouse->id)->lockForUpdate()->firstOrFail();

            if (
                DemoMode::isProtectedMasterCode('warehouses', $lockedWarehouse->code)
                && mb_strtoupper(trim($lockedWarehouse->code)) !== mb_strtoupper(trim((string) $validated['code']))
            ) {
                throw ValidationException::withMessages([
                    'code' => DemoMode::PROTECTED_MASTER_CODE_MESSAGE,
                ]);
            }

            $lockedWarehouse->update($validated);
        });

        return redirect()->route('master.warehouses.index')
            ->with('success', 'Warehouse updated successfully.');
    }

    public function toggleStatus(Request $request, Warehouse $warehouse): RedirectResponse
    {
        abort_unless($request->user()?->canAccessWarehouse($warehouse), 403, 'You do not have access to this warehouse.');

        $nextState = DB::transaction(function () use ($warehouse): bool {
            if (DemoMode::isEnabled() && DB::getDriverName() === 'pgsql') {
                DB::statement('SELECT pg_advisory_xact_lock(hashtext(?))', ['demo-active:warehouses']);
            }

            $lockedWarehouse = Warehouse::query()->whereKey($warehouse->id)->lockForUpdate()->firstOrFail();

            if (DemoMode::isEnabled() && $lockedWarehouse->is_active) {
                if (DemoMode::isProtectedMasterCode('warehouses', $lockedWarehouse->code)) {
                    throw ValidationException::withMessages([
                        'status' => DemoMode::PROTECTED_MASTER_DEACTIVATE_MESSAGE,
                    ]);
                }

                if (Warehouse::query()->where('is_active', true)->orderBy('id')->limit(2)->lockForUpdate()->get(['id'])->count() <= 1) {
                    throw ValidationException::withMessages([
                        'status' => DemoMode::lastActiveMessage('warehouse'),
                    ]);
                }
            }

            $nextState = ! $lockedWarehouse->is_active;
            $lockedWarehouse->update(['is_active' => $nextState]);

            return $nextState;
        });

        return redirect()->route('master.warehouses.index')
            ->with('success', $nextState ? 'Warehouse activated.' : 'Warehouse deactivated.');
    }
}
