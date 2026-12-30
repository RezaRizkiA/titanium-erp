<?php

namespace App\Http\Controllers\Master;

use App\Enums\SystemPermission;
use App\Http\Controllers\Controller;
use App\Http\Requests\Master\StoreCustomerRequest;
use App\Http\Requests\Master\UpdateCustomerCreditTermsRequest;
use App\Http\Requests\Master\UpdateCustomerRequest;
use App\Models\Customer;
use App\Support\AuditLogger;
use App\Support\DemoMode;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class CustomerController extends Controller
{
    /**
     * @var list<string>
     */
    private const BASIC_PROFILE_FIELDS = [
        'code',
        'name',
        'contact_person',
        'email',
        'phone',
        'address',
        'tax_id',
        'notes',
    ];

    public function index(Request $request): Response
    {
        $search = trim((string) $request->query('search', ''));
        $status = trim((string) $request->query('status', ''));

        $customers = Customer::query()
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
            ->through(fn (Customer $customer): array => [
                'id' => $customer->id,
                'code' => $customer->code,
                'name' => $customer->name,
                'contact_person' => $customer->contact_person,
                'email' => $customer->email,
                'phone' => $customer->phone,
                'address' => $customer->address,
                'tax_id' => $customer->tax_id,
                'payment_terms_days' => $customer->payment_terms_days,
                'credit_limit' => $customer->credit_limit,
                'notes' => $customer->notes,
                'is_active' => $customer->is_active,
            ]);

        return Inertia::render('master/customers/Index', [
            'customers' => $customers,
            'filters' => [
                'search' => $search,
                'status' => $status,
            ],
        ]);
    }

    public function store(StoreCustomerRequest $request): RedirectResponse
    {
        $validated = $request->validated();
        $payload = Arr::only($validated, self::BASIC_PROFILE_FIELDS);

        if ($request->user()?->can(SystemPermission::CustomersManageCredit->value)) {
            $payload['payment_terms_days'] = (int) ($validated['payment_terms_days'] ?? 0);
            $payload['credit_limit'] = $validated['credit_limit'] ?? 0;
        } else {
            $payload['payment_terms_days'] = 0;
            $payload['credit_limit'] = 0;
        }

        Customer::query()->create($payload);

        return redirect()->route('master.customers.index')
            ->with('success', 'Customer created successfully.');
    }

    public function update(UpdateCustomerRequest $request, Customer $customer): RedirectResponse
    {
        $payload = Arr::only($request->validated(), self::BASIC_PROFILE_FIELDS);

        DB::transaction(function () use ($customer, $payload): void {
            $lockedCustomer = Customer::query()->whereKey($customer->id)->lockForUpdate()->firstOrFail();

            if (
                DemoMode::isProtectedMasterCode('customers', $lockedCustomer->code)
                && mb_strtoupper(trim($lockedCustomer->code)) !== mb_strtoupper(trim((string) $payload['code']))
            ) {
                throw ValidationException::withMessages([
                    'code' => DemoMode::PROTECTED_MASTER_CODE_MESSAGE,
                ]);
            }

            $lockedCustomer->update($payload);
        });

        return redirect()->route('master.customers.index')
            ->with('success', 'Customer updated successfully.');
    }

    public function toggleStatus(Customer $customer): RedirectResponse
    {
        $nextState = DB::transaction(function () use ($customer): bool {
            if (DemoMode::isEnabled() && DB::getDriverName() === 'pgsql') {
                DB::statement('SELECT pg_advisory_xact_lock(hashtext(?))', ['demo-active:customers']);
            }

            $lockedCustomer = Customer::query()->whereKey($customer->id)->lockForUpdate()->firstOrFail();

            if (DemoMode::isEnabled() && $lockedCustomer->is_active) {
                if (DemoMode::isProtectedMasterCode('customers', $lockedCustomer->code)) {
                    throw ValidationException::withMessages([
                        'status' => DemoMode::PROTECTED_MASTER_DEACTIVATE_MESSAGE,
                    ]);
                }

                if (Customer::query()->where('is_active', true)->orderBy('id')->limit(2)->lockForUpdate()->get(['id'])->count() <= 1) {
                    throw ValidationException::withMessages([
                        'status' => DemoMode::lastActiveMessage('customer'),
                    ]);
                }
            }

            $nextState = ! $lockedCustomer->is_active;
            $lockedCustomer->update(['is_active' => $nextState]);

            return $nextState;
        });

        return redirect()->route('master.customers.index')
            ->with('success', $nextState ? 'Customer activated.' : 'Customer deactivated.');
    }

    public function updateCreditTerms(UpdateCustomerCreditTermsRequest $request, Customer $customer): RedirectResponse
    {
        $validated = $request->validated();

        DB::transaction(function () use ($request, $customer, $validated): void {
            $lockedCustomer = Customer::query()->whereKey($customer->id)->lockForUpdate()->firstOrFail();

            $oldTerms = [
                'credit_limit' => $lockedCustomer->credit_limit,
                'payment_terms_days' => $lockedCustomer->payment_terms_days,
            ];

            $lockedCustomer->disableLogging();
            try {
                $lockedCustomer->update([
                    'credit_limit' => $validated['credit_limit'],
                    'payment_terms_days' => (int) $validated['payment_terms_days'],
                ]);
            } finally {
                $lockedCustomer->enableLogging();
            }

            $lockedCustomer->refresh();

            $newTerms = [
                'credit_limit' => $lockedCustomer->credit_limit,
                'payment_terms_days' => $lockedCustomer->payment_terms_days,
            ];

            if ($oldTerms !== $newTerms) {
                AuditLogger::record(
                    logName: 'Customer',
                    event: 'credit_terms_updated',
                    description: "Updated credit terms for {$lockedCustomer->name}",
                    subject: $lockedCustomer,
                    causer: $request->user(),
                    attributeChanges: [
                        'old' => $oldTerms,
                        'attributes' => $newTerms,
                    ],
                );
            }
        });

        return redirect()->route('master.customers.index')
            ->with('success', 'Customer credit terms updated successfully.');
    }
}
