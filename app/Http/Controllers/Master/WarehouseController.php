<?php

namespace App\Http\Controllers\Master;

use App\Http\Controllers\Controller;
use App\Http\Requests\Master\StoreWarehouseRequest;
use App\Http\Requests\Master\UpdateWarehouseRequest;
use App\Models\Warehouse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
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

        Warehouse::query()->create($request->validated());

        return redirect()->route('master.warehouses.index')
            ->with('success', 'Warehouse created successfully.');
    }

    public function update(UpdateWarehouseRequest $request, Warehouse $warehouse): RedirectResponse
    {
        abort_unless($request->user()?->canAccessWarehouse($warehouse), 403, 'You do not have access to this warehouse.');

        $warehouse->update($request->validated());

        return redirect()->route('master.warehouses.index')
            ->with('success', 'Warehouse updated successfully.');
    }

    public function toggleStatus(Request $request, Warehouse $warehouse): RedirectResponse
    {
        abort_unless($request->user()?->canAccessWarehouse($warehouse), 403, 'You do not have access to this warehouse.');

        $nextState = DB::transaction(function () use ($warehouse): bool {
            $lockedWarehouse = Warehouse::query()->whereKey($warehouse->id)->lockForUpdate()->firstOrFail();
            $nextState = ! $lockedWarehouse->is_active;
            $lockedWarehouse->update(['is_active' => $nextState]);

            return $nextState;
        });

        return redirect()->route('master.warehouses.index')
            ->with('success', $nextState ? 'Warehouse activated.' : 'Warehouse deactivated.');
    }
}
