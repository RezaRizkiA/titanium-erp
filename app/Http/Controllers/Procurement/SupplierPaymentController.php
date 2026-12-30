<?php

namespace App\Http\Controllers\Procurement;

use App\Enums\PaymentMethod;
use App\Enums\SupplierPaymentStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Procurement\StoreSupplierInvoicePaymentRequest;
use App\Http\Requests\Procurement\VoidSupplierInvoicePaymentRequest;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\SupplierInvoicePayment;
use App\Models\User;
use App\Services\Procurement\SupplierInvoiceService;
use App\Support\QueryFilter;
use DateTimeImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class SupplierPaymentController extends Controller
{
    public function __construct(
        private readonly SupplierInvoiceService $supplierInvoiceService,
    ) {}

    public function index(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();
        $search = QueryFilter::string($request, 'search');
        $rawMethod = QueryFilter::string($request, 'payment_method');
        $rawStatus = QueryFilter::string($request, 'status');
        $selectedSupplierId = QueryFilter::positiveBigint(QueryFilter::string($request, 'supplier_id'));

        $validMethods = array_column(PaymentMethod::cases(), 'value');
        $methodFilter = in_array($rawMethod, $validMethods, true) ? $rawMethod : '';

        $validStatuses = array_column(SupplierPaymentStatus::cases(), 'value');
        $statusFilter = in_array($rawStatus, $validStatuses, true) ? $rawStatus : '';

        [$dateFrom, $dateTo] = $this->validateDateRange($request);

        $query = SupplierInvoicePayment::query()
            ->visibleTo($user)
            ->with([
                'supplierInvoice:id,invoice_number,supplier_invoice_number,supplier_id,purchase_order_id',
                'supplierInvoice.supplier:id,code,name,is_active',
                'supplierInvoice.purchaseOrder:id,po_number,warehouse_id',
                'supplierInvoice.purchaseOrder.warehouse:id,code,name',
                'creator:id,name',
                'voider:id,name',
            ]);

        if ($search !== '') {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_strtolower($search));
            $needle = "%{$escaped}%";

            $query->where(function ($subQuery) use ($needle): void {
                $subQuery->whereRaw("LOWER(supplier_invoice_payments.payment_number) LIKE ? ESCAPE '\\'", [$needle])
                    ->orWhereRaw("LOWER(COALESCE(supplier_invoice_payments.reference_number, '')) LIKE ? ESCAPE '\\'", [$needle])
                    ->orWhereHas('supplierInvoice', function ($invoiceQuery) use ($needle): void {
                        $invoiceQuery->whereRaw("LOWER(supplier_invoices.invoice_number) LIKE ? ESCAPE '\\'", [$needle])
                            ->orWhereRaw("LOWER(supplier_invoices.supplier_invoice_number) LIKE ? ESCAPE '\\'", [$needle])
                            ->orWhereHas('supplier', function ($supplierQuery) use ($needle): void {
                                $supplierQuery->whereRaw("LOWER(suppliers.name) LIKE ? ESCAPE '\\'", [$needle]);
                            });
                    });
            });
        }

        if ($selectedSupplierId !== null) {
            $query->whereHas('supplierInvoice', function ($invoiceQuery) use ($selectedSupplierId): void {
                $invoiceQuery->where('supplier_id', $selectedSupplierId);
            });
        }

        if ($methodFilter !== '') {
            $query->where('supplier_invoice_payments.payment_method', $methodFilter);
        }

        if ($statusFilter !== '') {
            $query->where('supplier_invoice_payments.status', $statusFilter);
        }

        if ($dateFrom !== '') {
            $query->where('supplier_invoice_payments.payment_date', '>=', $dateFrom);
        }

        if ($dateTo !== '') {
            $query->where('supplier_invoice_payments.payment_date', '<=', $dateTo);
        }

        $payments = $query
            ->orderByDesc('supplier_invoice_payments.id')
            ->paginate(15)
            ->withQueryString()
            ->through(fn (SupplierInvoicePayment $payment): array => [
                'id' => $payment->id,
                'payment_number' => $payment->payment_number,
                'supplier_invoice_id' => $payment->supplier_invoice_id,
                'invoice_number' => $payment->supplierInvoice?->invoice_number ?? '',
                'supplier_invoice_number' => $payment->supplierInvoice?->supplier_invoice_number ?? '',
                'po_number' => $payment->supplierInvoice?->purchaseOrder?->po_number ?? '',
                'warehouse_code' => $payment->supplierInvoice?->purchaseOrder?->warehouse?->code ?? '',
                'supplier_id' => $payment->supplierInvoice?->supplier_id,
                'supplier_code' => $payment->supplierInvoice?->supplier?->code ?? '',
                'supplier_name' => $payment->supplierInvoice?->supplier?->name ?? '',
                'supplier_is_active' => (bool) ($payment->supplierInvoice?->supplier?->is_active ?? false),
                'payment_date' => $payment->payment_date?->toDateString(),
                'amount' => bcadd((string) $payment->amount, '0', 2),
                'payment_method' => $payment->payment_method->value,
                'payment_method_label' => $payment->payment_method->label(),
                'reference_number' => $payment->reference_number,
                'notes' => $payment->notes,
                'status' => $payment->status->value,
                'status_label' => $payment->status->label(),
                'created_by' => $payment->creator?->name ?? 'System',
                'created_at' => $payment->created_at?->toIso8601String(),
                'voided_by' => $payment->voider?->name,
                'voided_at' => $payment->voided_at?->toIso8601String(),
                'void_reason' => $payment->void_reason,
            ]);

        return Inertia::render('procurement/supplier-payments/Index', [
            'payments' => $payments,
            'suppliers' => Supplier::query()
                ->orderBy('name')
                ->get(['id', 'code', 'name', 'is_active']),
            'paymentMethods' => PaymentMethod::options(),
            'statuses' => [
                ['value' => SupplierPaymentStatus::Posted->value, 'label' => SupplierPaymentStatus::Posted->label()],
                ['value' => SupplierPaymentStatus::Void->value, 'label' => SupplierPaymentStatus::Void->label()],
            ],
            'filters' => [
                'search' => $search,
                'supplier_id' => $selectedSupplierId !== null ? (string) $selectedSupplierId : '',
                'payment_method' => $methodFilter,
                'status' => $statusFilter,
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
            ],
        ]);
    }

    public function store(StoreSupplierInvoicePaymentRequest $request, SupplierInvoice $supplierInvoice): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $payment = $this->supplierInvoiceService->recordPayment($user, $supplierInvoice, $request->validated());

        return redirect()
            ->route('procurement.supplier-invoices.show', $supplierInvoice)
            ->with('success', "Payment {$payment->payment_number} recorded.");
    }

    public function void(VoidSupplierInvoicePaymentRequest $request, SupplierInvoicePayment $supplierPayment): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $payment = $this->supplierInvoiceService->voidPayment($user, $supplierPayment, (string) $request->validated('void_reason'));

        return redirect()
            ->route('procurement.supplier-invoices.show', $payment->supplier_invoice_id)
            ->with('success', "Payment {$payment->payment_number} voided and invoice balance recalculated.");
    }

    /**
     * Validate optional YYYY-MM-DD date filters strictly to prevent PostgreSQL cast errors.
     *
     * @return array{0: string, 1: string}
     */
    private function validateDateRange(Request $request): array
    {
        $errors = [];

        [$dateFrom, $parsedFrom] = $this->parseDateQueryParam(
            $request->query('date_from'),
            'date_from',
            'The start date must be a valid date (YYYY-MM-DD).',
            $errors,
        );

        [$dateTo, $parsedTo] = $this->parseDateQueryParam(
            $request->query('date_to'),
            'date_to',
            'The end date must be a valid date (YYYY-MM-DD).',
            $errors,
        );

        if ($parsedFrom !== null && $parsedTo !== null && $parsedTo < $parsedFrom) {
            $errors['date_to'] = ['The end date must be on or after the start date.'];
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors)->redirectTo(route('procurement.supplier-payments.index'));
        }

        return [$dateFrom, $dateTo];
    }

    /**
     * @param  array<string, list<string>>  $errors
     * @return array{0: string, 1: ?DateTimeImmutable}
     */
    private function parseDateQueryParam(mixed $raw, string $field, string $invalidMessage, array &$errors): array
    {
        if ($raw === null) {
            return ['', null];
        }

        if (! is_string($raw)) {
            $errors[$field] = [$invalidMessage];

            return ['', null];
        }

        $trimmed = trim($raw);
        if ($trimmed === '') {
            return ['', null];
        }

        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $trimmed);
        $year = $parsed !== false ? (int) $parsed->format('Y') : 0;

        if ($parsed === false || $parsed->format('Y-m-d') !== $trimmed || $year < 1900 || $year > 9999) {
            $errors[$field] = [$invalidMessage];

            return ['', null];
        }

        return [$trimmed, $parsed];
    }
}
