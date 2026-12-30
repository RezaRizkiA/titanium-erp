<?php

namespace App\Http\Controllers\Master;

use App\Http\Controllers\Controller;
use App\Http\Requests\Master\StoreSupplierRequest;
use App\Http\Requests\Master\UpdateSupplierRequest;
use App\Models\Supplier;
use App\Support\DemoMode;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class SupplierController extends Controller
{
    public function index(Request $request): Response
    {
        $search = trim((string) $request->query('search', ''));
        $status = trim((string) $request->query('status', ''));

        $suppliers = Supplier::query()
            ->when($search !== '', function ($query) use ($search): void {
                $needle = '%'.mb_strtolower($search).'%';
                $query->where(function ($subQuery) use ($needle): void {
                    $subQuery->whereRaw('LOWER(code) LIKE ?', [$needle])
                        ->orWhereRaw('LOWER(name) LIKE ?', [$needle])
                        ->orWhereRaw("LOWER(COALESCE(contact_person, '')) LIKE ?", [$needle])
                        ->orWhereRaw("LOWER(COALESCE(email, '')) LIKE ?", [$needle]);
                });
            })
            ->when($status === 'active', fn ($query) => $query->where('is_active', true))
            ->when($status === 'inactive', fn ($query) => $query->where('is_active', false))
            ->orderBy('code')
            ->paginate(15)
            ->withQueryString()
            ->through(fn (Supplier $supplier): array => [
                'id' => $supplier->id,
                'code' => $supplier->code,
                'name' => $supplier->name,
                'contact_person' => $supplier->contact_person,
                'email' => $supplier->email,
                'phone' => $supplier->phone,
                'address' => $supplier->address,
                'tax_id' => $supplier->tax_id,
                'payment_terms_days' => $supplier->payment_terms_days,
                'notes' => $supplier->notes,
                'is_active' => $supplier->is_active,
            ]);

        return Inertia::render('master/suppliers/Index', [
            'suppliers' => $suppliers,
            'filters' => [
                'search' => $search,
                'status' => $status,
            ],
        ]);
    }

    public function store(StoreSupplierRequest $request): RedirectResponse
    {
        Supplier::query()->create($request->validated());

        return redirect()->route('master.suppliers.index')
            ->with('success', 'Supplier created successfully.');
    }

    public function update(UpdateSupplierRequest $request, Supplier $supplier): RedirectResponse
    {
        $validated = $request->validated();

        DB::transaction(function () use ($supplier, $validated): void {
            $lockedSupplier = Supplier::query()->whereKey($supplier->id)->lockForUpdate()->firstOrFail();

            if (
                DemoMode::isProtectedMasterCode('suppliers', $lockedSupplier->code)
                && mb_strtoupper(trim($lockedSupplier->code)) !== mb_strtoupper(trim((string) $validated['code']))
            ) {
                throw ValidationException::withMessages([
                    'code' => DemoMode::PROTECTED_MASTER_CODE_MESSAGE,
                ]);
            }

            $lockedSupplier->update($validated);
        });

        return redirect()->route('master.suppliers.index')
            ->with('success', 'Supplier updated successfully.');
    }

    public function toggleStatus(Supplier $supplier): RedirectResponse
    {
        $nextState = DB::transaction(function () use ($supplier): bool {
            if (DemoMode::isEnabled() && DB::getDriverName() === 'pgsql') {
                DB::statement('SELECT pg_advisory_xact_lock(hashtext(?))', ['demo-active:suppliers']);
            }

            $lockedSupplier = Supplier::query()->whereKey($supplier->id)->lockForUpdate()->firstOrFail();

            if (DemoMode::isEnabled() && $lockedSupplier->is_active) {
                if (DemoMode::isProtectedMasterCode('suppliers', $lockedSupplier->code)) {
                    throw ValidationException::withMessages([
                        'status' => DemoMode::PROTECTED_MASTER_DEACTIVATE_MESSAGE,
                    ]);
                }

                if (Supplier::query()->where('is_active', true)->orderBy('id')->limit(2)->lockForUpdate()->get(['id'])->count() <= 1) {
                    throw ValidationException::withMessages([
                        'status' => DemoMode::lastActiveMessage('supplier'),
                    ]);
                }
            }

            $nextState = ! $lockedSupplier->is_active;
            $lockedSupplier->update(['is_active' => $nextState]);

            return $nextState;
        });

        return redirect()->route('master.suppliers.index')
            ->with('success', $nextState ? 'Supplier activated.' : 'Supplier deactivated.');
    }
}
