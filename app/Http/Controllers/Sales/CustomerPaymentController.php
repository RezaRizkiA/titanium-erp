<?php

namespace App\Http\Controllers\Sales;

use App\Enums\CustomerPaymentStatus;
use App\Enums\PaymentMethod;
use App\Http\Controllers\Controller;
use App\Http\Requests\Sales\StoreCustomerPaymentRequest;
use App\Http\Requests\Sales\VoidCustomerPaymentRequest;
use App\Models\Customer;
use App\Models\CustomerPayment;
use App\Models\SalesInvoice;
use App\Models\User;
use App\Services\Sales\SalesInvoiceService;
use App\Support\QueryFilter;
use DateTimeImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class CustomerPaymentController extends Controller
{
    public function __construct(
        private readonly SalesInvoiceService $salesInvoiceService,
    ) {}

    public function index(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();
        $search = QueryFilter::string($request, 'search');
        $rawMethod = QueryFilter::string($request, 'payment_method');
        $rawStatus = QueryFilter::string($request, 'status');
        $selectedCustomerId = QueryFilter::positiveBigint(QueryFilter::string($request, 'customer_id'));

        $validMethods = array_column(PaymentMethod::cases(), 'value');
        $methodFilter = in_array($rawMethod, $validMethods, true) ? $rawMethod : '';

        $validStatuses = array_column(CustomerPaymentStatus::cases(), 'value');
        $statusFilter = in_array($rawStatus, $validStatuses, true) ? $rawStatus : '';

        [$dateFrom, $dateTo] = $this->validateDateRange($request);

        $query = CustomerPayment::query()
            ->visibleTo($user)
            ->with([
                'salesInvoice:id,invoice_number,sales_order_id,customer_id',
                'salesInvoice.customer:id,code,name,is_active',
                'salesInvoice.salesOrder:id,so_number,customer_po_number,warehouse_id',
                'salesInvoice.salesOrder.warehouse:id,code,name',
                'creator:id,name',
                'voider:id,name',
            ]);

        if ($search !== '') {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_strtolower($search));
            $needle = "%{$escaped}%";

            $query->where(function ($subQuery) use ($needle): void {
                $subQuery->whereRaw("LOWER(customer_payments.payment_number) LIKE ? ESCAPE '\\'", [$needle])
                    ->orWhereRaw("LOWER(COALESCE(customer_payments.reference_number, '')) LIKE ? ESCAPE '\\'", [$needle])
                    ->orWhereHas('salesInvoice', function ($invoiceQuery) use ($needle): void {
                        $invoiceQuery->whereRaw("LOWER(sales_invoices.invoice_number) LIKE ? ESCAPE '\\'", [$needle])
                            ->orWhereHas('customer', function ($customerQuery) use ($needle): void {
                                $customerQuery->whereRaw("LOWER(customers.name) LIKE ? ESCAPE '\\'", [$needle]);
                            });
                    });
            });
        }

        if ($selectedCustomerId !== null) {
            $query->whereHas('salesInvoice', function ($invoiceQuery) use ($selectedCustomerId): void {
                $invoiceQuery->where('customer_id', $selectedCustomerId);
            });
        }

        if ($methodFilter !== '') {
            $query->where('customer_payments.payment_method', $methodFilter);
        }

        if ($statusFilter !== '') {
            $query->where('customer_payments.status', $statusFilter);
        }

        if ($dateFrom !== '') {
            $query->where('customer_payments.payment_date', '>=', $dateFrom);
        }

        if ($dateTo !== '') {
            $query->where('customer_payments.payment_date', '<=', $dateTo);
        }

        $payments = $query
            ->orderByDesc('customer_payments.id')
            ->paginate(15)
            ->withQueryString()
            ->through(fn (CustomerPayment $payment): array => [
                'id' => $payment->id,
                'payment_number' => $payment->payment_number,
                'sales_invoice_id' => $payment->sales_invoice_id,
                'invoice_number' => $payment->salesInvoice?->invoice_number ?? '',
                'so_number' => $payment->salesInvoice?->salesOrder?->so_number ?? '',
                'customer_po_number' => $payment->salesInvoice?->salesOrder?->customer_po_number,
                'warehouse_code' => $payment->salesInvoice?->salesOrder?->warehouse?->code ?? '',
                'customer_id' => $payment->salesInvoice?->customer_id,
                'customer_code' => $payment->salesInvoice?->customer?->code ?? '',
                'customer_name' => $payment->salesInvoice?->customer?->name ?? '',
                'customer_is_active' => (bool) ($payment->salesInvoice?->customer?->is_active ?? false),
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

        return Inertia::render('sales/customer-payments/Index', [
            'payments' => $payments,
            'customers' => Customer::query()
                ->orderBy('name')
                ->get(['id', 'code', 'name', 'is_active']),
            'paymentMethods' => PaymentMethod::options(),
            'statuses' => [
                ['value' => CustomerPaymentStatus::Posted->value, 'label' => CustomerPaymentStatus::Posted->label()],
                ['value' => CustomerPaymentStatus::Void->value, 'label' => CustomerPaymentStatus::Void->label()],
            ],
            'filters' => [
                'search' => $search,
                'customer_id' => $selectedCustomerId !== null ? (string) $selectedCustomerId : '',
                'payment_method' => $methodFilter,
                'status' => $statusFilter,
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
            ],
        ]);
    }

    public function store(StoreCustomerPaymentRequest $request, SalesInvoice $salesInvoice): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $payment = $this->salesInvoiceService->recordPayment($user, $salesInvoice, $request->validated());

        return redirect()
            ->route('sales.sales-invoices.show', $salesInvoice)
            ->with('success', "Payment {$payment->payment_number} recorded.");
    }

    public function void(VoidCustomerPaymentRequest $request, CustomerPayment $customerPayment): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $payment = $this->salesInvoiceService->voidPayment($user, $customerPayment, (string) $request->validated('void_reason'));

        return redirect()
            ->route('sales.sales-invoices.show', $payment->sales_invoice_id)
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
            throw ValidationException::withMessages($errors)->redirectTo(route('sales.customer-payments.index'));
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
