<?php

namespace App\Http\Controllers\Master;

use App\Http\Controllers\Controller;
use App\Http\Requests\Master\StoreUomRequest;
use App\Http\Requests\Master\UpdateUomRequest;
use App\Models\Uom;
use App\Support\DemoMode;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class UomController extends Controller
{
    public function index(Request $request): Response
    {
        $search = trim((string) $request->query('search', ''));
        $status = trim((string) $request->query('status', ''));

        $uoms = Uom::query()
            ->withCount('products')
            ->when($search !== '', function ($query) use ($search): void {
                $needle = '%'.mb_strtolower($search).'%';
                $query->where(function ($subQuery) use ($needle): void {
                    $subQuery->whereRaw('LOWER(code) LIKE ?', [$needle])
                        ->orWhereRaw('LOWER(name) LIKE ?', [$needle]);
                });
            })
            ->when($status === 'active', fn ($query) => $query->where('is_active', true))
            ->when($status === 'inactive', fn ($query) => $query->where('is_active', false))
            ->orderBy('code')
            ->paginate(15)
            ->withQueryString()
            ->through(fn (Uom $uom): array => [
                'id' => $uom->id,
                'code' => $uom->code,
                'name' => $uom->name,
                'is_active' => $uom->is_active,
                'products_count' => (int) ($uom->products_count ?? 0),
            ]);

        return Inertia::render('master/uoms/Index', [
            'uoms' => $uoms,
            'filters' => [
                'search' => $search,
                'status' => $status,
            ],
        ]);
    }

    public function store(StoreUomRequest $request): RedirectResponse
    {
        Uom::query()->create($request->validated());

        return redirect()->route('master.uoms.index')
            ->with('success', 'Unit of measure created successfully.');
    }

    public function update(UpdateUomRequest $request, Uom $uom): RedirectResponse
    {
        $validated = $request->validated();

        DB::transaction(function () use ($uom, $validated): void {
            $lockedUom = Uom::query()->whereKey($uom->id)->lockForUpdate()->firstOrFail();

            if (
                DemoMode::isProtectedMasterCode('uoms', $lockedUom->code)
                && mb_strtoupper(trim($lockedUom->code)) !== mb_strtoupper(trim((string) $validated['code']))
            ) {
                throw ValidationException::withMessages([
                    'code' => DemoMode::PROTECTED_MASTER_CODE_MESSAGE,
                ]);
            }

            $lockedUom->update($validated);
        });

        return redirect()->route('master.uoms.index')
            ->with('success', 'Unit of measure updated successfully.');
    }

    public function toggleStatus(Uom $uom): RedirectResponse
    {
        $nextState = DB::transaction(function () use ($uom): bool {
            if (DemoMode::isEnabled() && DB::getDriverName() === 'pgsql') {
                DB::statement('SELECT pg_advisory_xact_lock(hashtext(?))', ['demo-active:uoms']);
            }

            $lockedUom = Uom::query()->whereKey($uom->id)->lockForUpdate()->firstOrFail();

            if (DemoMode::isEnabled() && $lockedUom->is_active) {
                if (DemoMode::isProtectedMasterCode('uoms', $lockedUom->code)) {
                    throw ValidationException::withMessages([
                        'status' => DemoMode::PROTECTED_MASTER_DEACTIVATE_MESSAGE,
                    ]);
                }

                if (Uom::query()->where('is_active', true)->orderBy('id')->limit(2)->lockForUpdate()->get(['id'])->count() <= 1) {
                    throw ValidationException::withMessages([
                        'status' => DemoMode::lastActiveMessage('unit of measure'),
                    ]);
                }
            }

            $nextState = ! $lockedUom->is_active;
            $lockedUom->update(['is_active' => $nextState]);

            return $nextState;
        });

        return redirect()->route('master.uoms.index')
            ->with('success', $nextState ? 'Unit of measure activated.' : 'Unit of measure deactivated.');
    }
}
