<?php

namespace App\Http\Controllers\Sales;

use App\Enums\DeliveryOrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\SalesInvoiceStatus;
use App\Enums\SalesOrderStatus;
use App\Enums\SystemPermission;
use App\Http\Controllers\Controller;
use App\Http\Requests\Sales\StoreSalesInvoiceRequest;
use App\Http\Requests\Sales\UpdateSalesInvoiceRequest;
use App\Http\Requests\Sales\VoidSalesInvoiceRequest;
use App\Models\Customer;
use App\Models\CustomerPayment;
use App\Models\DeliveryOrder;
use App\Models\SalesInvoice;
use App\Models\SalesInvoiceItem;
use App\Models\SalesOrder;
use App\Models\User;
use App\Services\Sales\SalesInvoiceService;
use App\Support\QueryFilter;
use DateTimeImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class SalesInvoiceController extends Controller
{
    public function __construct(
        private readonly SalesInvoiceService $salesInvoiceService,
    ) {}

    public function index(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();
        $search = QueryFilter::string($request, 'search');
        $rawStatus = QueryFilter::string($request, 'status');
        $selectedCustomerId = QueryFilter::positiveBigint(QueryFilter::string($request, 'customer_id'));
        $today = now()->toDateString();

        $validStatuses = [
            ...array_column(SalesInvoiceStatus::cases(), 'value'),
            'overdue',
        ];
        $statusFilter = in_array($rawStatus, $validStatuses, true) ? $rawStatus : '';

        [$dateFrom, $dateTo] = $this->validateDateRange($request);

        $kpiQuery = SalesInvoice::query()
            ->visibleTo($user)
            ->whereIn('status', [
                SalesInvoiceStatus::Unpaid->value,
                SalesInvoiceStatus::PartiallyPaid->value,
            ]);

        if ($selectedCustomerId !== null) {
            $kpiQuery->where('customer_id', $selectedCustomerId);
        }

        $kpisRow = $kpiQuery
            ->selectRaw('COALESCE(SUM(grand_total - paid_amount), 0) AS outstanding_ar')
            ->selectRaw('COALESCE(SUM(CASE WHEN due_date < ? THEN grand_total - paid_amount ELSE 0 END), 0) AS overdue_ar', [$today])
            ->selectRaw('COALESCE(SUM(CASE WHEN due_date < ? THEN 1 ELSE 0 END), 0) AS overdue_count', [$today])
            ->first();

        $kpis = [
            'outstanding_ar' => bcadd((string) ($kpisRow->outstanding_ar ?? '0'), '0', 2),
            'overdue_ar' => bcadd((string) ($kpisRow->overdue_ar ?? '0'), '0', 2),
            'overdue_count' => (int) ($kpisRow->overdue_count ?? 0),
        ];

        $query = SalesInvoice::query()
            ->visibleTo($user)
            ->with([
                'salesOrder:id,so_number,customer_po_number,warehouse_id',
                'salesOrder.warehouse:id,code,name',
                'customer:id,code,name,is_active',
                'creator:id,name',
            ])
            ->withCount('deliveryOrders as linked_do_count');

        if ($search !== '') {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_strtolower($search));
            $needle = "%{$escaped}%";

            $query->where(function ($subQuery) use ($needle): void {
                $subQuery->whereRaw("LOWER(sales_invoices.invoice_number) LIKE ? ESCAPE '\\'", [$needle])
                    ->orWhereHas('salesOrder', function ($soQuery) use ($needle): void {
                        $soQuery->whereRaw("LOWER(sales_orders.so_number) LIKE ? ESCAPE '\\'", [$needle])
                            ->orWhereRaw("LOWER(COALESCE(sales_orders.customer_po_number, '')) LIKE ? ESCAPE '\\'", [$needle]);
                    })
                    ->orWhereHas('customer', function ($customerQuery) use ($needle): void {
                        $customerQuery->whereRaw("LOWER(customers.name) LIKE ? ESCAPE '\\'", [$needle]);
                    });
            });
        }

        if ($selectedCustomerId !== null) {
            $query->where('sales_invoices.customer_id', $selectedCustomerId);
        }

        if ($statusFilter === 'overdue') {
            $query->whereIn('sales_invoices.status', [
                SalesInvoiceStatus::Unpaid->value,
                SalesInvoiceStatus::PartiallyPaid->value,
            ])->where('sales_invoices.due_date', '<', $today);
        } elseif ($statusFilter !== '') {
            $query->where('sales_invoices.status', $statusFilter);
        }

        if ($dateFrom !== '') {
            $query->where('sales_invoices.invoice_date', '>=', $dateFrom);
        }

        if ($dateTo !== '') {
            $query->where('sales_invoices.invoice_date', '<=', $dateTo);
        }

        $invoices = $query
            ->orderByDesc('sales_invoices.id')
            ->paginate(15)
            ->withQueryString()
            ->through(fn (SalesInvoice $invoice): array => [
                'id' => $invoice->id,
                'invoice_number' => $invoice->invoice_number,
                'sales_order_id' => $invoice->sales_order_id,
                'so_number' => $invoice->salesOrder?->so_number ?? '',
                'customer_po_number' => $invoice->salesOrder?->customer_po_number,
                'warehouse_code' => $invoice->salesOrder?->warehouse?->code ?? '',
                'customer_id' => $invoice->customer_id,
                'customer_code' => $invoice->customer?->code ?? '',
                'customer_name' => $invoice->customer?->name ?? '',
                'customer_is_active' => (bool) ($invoice->customer?->is_active ?? false),
                'invoice_date' => $invoice->invoice_date?->toDateString(),
                'due_date' => $invoice->due_date?->toDateString(),
                'grand_total' => bcadd((string) $invoice->grand_total, '0', 2),
                'paid_amount' => bcadd((string) $invoice->paid_amount, '0', 2),
                'balance_due' => $invoice->balance_due,
                'status' => $invoice->status->value,
                'status_label' => $invoice->status->label(),
                'is_overdue' => $invoice->is_overdue,
                'linked_do_count' => (int) $invoice->linked_do_count,
                'creator_name' => $invoice->creator?->name ?? 'System',
                'created_at' => $invoice->created_at?->toIso8601String(),
            ]);

        return Inertia::render('sales/sales-invoices/Index', [
            'invoices' => $invoices,
            'kpis' => $kpis,
            'customers' => Customer::query()
                ->orderBy('name')
                ->get(['id', 'code', 'name', 'is_active']),
            'statuses' => $this->statusOptions(),
            'filters' => [
                'search' => $search,
                'customer_id' => $selectedCustomerId !== null ? (string) $selectedCustomerId : '',
                'status' => $statusFilter,
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
            ],
        ]);
    }

    public function create(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();
        $canViewMargin = $user->can(SystemPermission::SalesInvoicesViewMargin->value);
        $requestedSoId = QueryFilter::positiveBigint(QueryFilter::string($request, 'sales_order_id'));

        if ($requestedSoId !== null) {
            $requestedSo = SalesOrder::query()->select(['id', 'warehouse_id'])->find($requestedSoId);

            if ($requestedSo !== null && ! $user->canAccessWarehouse((int) $requestedSo->warehouse_id)) {
                abort(403, 'You do not have access to this sales order.');
            }
        }

        $billableOrders = SalesOrder::query()
            ->visibleTo($user)
            ->whereIn('status', [
                SalesOrderStatus::PartiallyDelivered->value,
                SalesOrderStatus::Delivered->value,
                SalesOrderStatus::Closed->value,
            ])
            ->whereHas('deliveryOrders', static function ($query) use ($user): void {
                $query->visibleTo($user)
                    ->where('status', DeliveryOrderStatus::Posted->value)
                    ->whereDoesntHave('salesInvoices', static fn ($q) => $q->where('sales_invoice_delivery_orders.is_active_claim', true));
            })
            ->with([
                'customer:id,code,name,is_active',
                'warehouse:id,code,name,is_active',
                'items.product:id,sku,name,uom_id,is_active',
                'items.product.uom:id,code',
                'deliveryOrders' => static fn ($query) => $query
                    ->visibleTo($user)
                    ->where('status', DeliveryOrderStatus::Posted->value)
                    ->whereDoesntHave('salesInvoices', static fn ($q) => $q->where('sales_invoice_delivery_orders.is_active_claim', true))
                    ->with('items:id,delivery_order_id,sales_order_item_id,quantity,unit_cost')
                    ->orderBy('id'),
            ])
            ->orderByDesc('id')
            ->get()
            ->map(fn (SalesOrder $so): array => $this->mapSalesOrderForInvoicing($so, $canViewMargin))
            ->filter(static fn (array $so): bool => $so['delivery_orders'] !== [])
            ->values();

        $selectedSoId = $requestedSoId !== null && $billableOrders->contains('id', $requestedSoId)
            ? $requestedSoId
            : null;

        return Inertia::render('sales/sales-invoices/Create', [
            'canViewMargin' => $canViewMargin,
            'salesOrders' => $billableOrders->all(),
            'selectedSalesOrderId' => $selectedSoId,
            'defaultInvoiceDate' => now()->toDateString(),
        ]);
    }

    public function store(StoreSalesInvoiceRequest $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $invoice = $this->salesInvoiceService->createDraft($user, $request->validated());

        return redirect()
            ->route('sales.sales-invoices.show', $invoice)
            ->with('success', "Sales invoice draft {$invoice->invoice_number} created.");
    }

    public function show(Request $request, SalesInvoice $salesInvoice): Response
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($salesInvoice->isVisibleTo($user), 403, 'You do not have access to this sales invoice.');

        $canViewMargin = $user->can(SystemPermission::SalesInvoicesViewMargin->value);

        $salesInvoice->load([
            'salesOrder:id,so_number,customer_po_number,warehouse_id,status,payment_terms_days,tax_rate',
            'salesOrder.warehouse:id,code,name,is_active',
            'customer:id,code,name,is_active',
            'items.product:id,sku,name,uom_id,is_active',
            'items.product.uom:id,code',
            'items.salesOrderItem:id,ordered_qty,delivered_qty,unit_price',
            'deliveryOrders' => static fn ($query) => $query
                ->with(['warehouse:id,code,name', 'poster:id,name', 'items:id,delivery_order_id,sales_order_item_id,quantity,unit_cost'])
                ->withCount('items')
                ->withSum('items as total_quantity', 'quantity')
                ->orderBy('delivery_orders.id'),
            'payments' => static fn ($query) => $query
                ->with(['creator:id,name', 'voider:id,name'])
                ->orderByDesc('id'),
            'creator:id,name',
            'poster:id,name',
            'canceller:id,name',
            'voider:id,name',
        ]);

        $subtotal = bcadd((string) $salesInvoice->subtotal, '0', 2);
        $totalCogs = $canViewMargin ? bcadd((string) $salesInvoice->total_cogs, '0', 2) : null;
        $grossProfit = $canViewMargin && $totalCogs !== null ? bcsub($subtotal, $totalCogs, 2) : null;
        $grossMarginPercent = $canViewMargin && $grossProfit !== null
            ? $this->calculateMarginPercent($grossProfit, $subtotal)
            : null;

        $soItemsById = $salesInvoice->items->pluck('salesOrderItem')->filter()->keyBy('id');

        $items = $salesInvoice->items->map(static fn (SalesInvoiceItem $item): array => [
            'id' => $item->id,
            'sales_order_item_id' => $item->sales_order_item_id,
            'product_id' => $item->product_id,
            'sku' => $item->product?->sku ?? '',
            'product_name' => $item->product?->name ?? '',
            'product_is_active' => (bool) ($item->product?->is_active ?? false),
            'uom_code' => $item->product?->uom?->code ?? '',
            'so_ordered_qty' => (int) ($item->salesOrderItem?->ordered_qty ?? 0),
            'so_delivered_qty' => (int) ($item->salesOrderItem?->delivered_qty ?? 0),
            'quantity' => (int) $item->quantity,
            'unit_price' => bcadd((string) $item->unit_price, '0', 2),
            'line_total' => bcadd((string) $item->line_total, '0', 2),
            'cogs_total' => $canViewMargin ? bcadd((string) $item->cogs_total, '0', 2) : null,
        ])->values()->all();

        $linkedDeliveryOrders = $salesInvoice->deliveryOrders->map(static function (DeliveryOrder $do) use ($soItemsById, $canViewMargin): array {
            $dppTotal = '0.00';
            $cogsTotal = '0.00';

            foreach ($do->items as $doItem) {
                $soItem = $soItemsById->get($doItem->sales_order_item_id);
                if ($soItem !== null) {
                    $lineTotal = bcmul((string) (int) $doItem->quantity, bcadd((string) $soItem->unit_price, '0', 2), 2);
                    $dppTotal = bcadd($dppTotal, $lineTotal, 2);
                }

                if ($canViewMargin && $doItem->unit_cost !== null) {
                    $lineCogs = bcmul((string) (int) $doItem->quantity, bcadd((string) $doItem->unit_cost, '0', 2), 2);
                    $cogsTotal = bcadd($cogsTotal, $lineCogs, 2);
                }
            }

            return [
                'id' => $do->id,
                'delivery_number' => $do->delivery_number,
                'delivery_date' => $do->delivery_date?->toDateString(),
                'recipient_name' => $do->recipient_name,
                'vehicle_number' => $do->vehicle_number,
                'warehouse_code' => $do->warehouse?->code ?? '',
                'status' => $do->status->value,
                'status_label' => $do->status->label(),
                'items_count' => (int) $do->items_count,
                'total_quantity' => (int) ($do->total_quantity ?? 0),
                'total_dpp_value' => $dppTotal,
                'total_cogs' => $canViewMargin ? $cogsTotal : null,
                'posted_by' => $do->poster?->name,
                'is_active_claim' => (bool) ($do->pivot->is_active_claim ?? false),
            ];
        })->values()->all();

        $payments = $salesInvoice->payments->map(static fn (CustomerPayment $payment): array => [
            'id' => $payment->id,
            'payment_number' => $payment->payment_number,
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
        ])->values()->all();

        return Inertia::render('sales/sales-invoices/Show', [
            'canViewMargin' => $canViewMargin,
            'invoice' => [
                'id' => $salesInvoice->id,
                'invoice_number' => $salesInvoice->invoice_number,
                'status' => $salesInvoice->status->value,
                'status_label' => $salesInvoice->status->label(),
                'is_overdue' => $salesInvoice->is_overdue,
                'invoice_date' => $salesInvoice->invoice_date?->toDateString(),
                'due_date' => $salesInvoice->due_date?->toDateString(),
                'tax_rate' => bcadd((string) $salesInvoice->tax_rate, '0', 2),
                'subtotal' => $subtotal,
                'tax_amount' => bcadd((string) $salesInvoice->tax_amount, '0', 2),
                'grand_total' => bcadd((string) $salesInvoice->grand_total, '0', 2),
                'total_cogs' => $totalCogs,
                'gross_profit' => $grossProfit,
                'gross_margin_percent' => $grossMarginPercent,
                'paid_amount' => bcadd((string) $salesInvoice->paid_amount, '0', 2),
                'balance_due' => $salesInvoice->balance_due,
                'notes' => $salesInvoice->notes,
                'sales_order' => $salesInvoice->salesOrder ? [
                    'id' => $salesInvoice->salesOrder->id,
                    'so_number' => $salesInvoice->salesOrder->so_number,
                    'customer_po_number' => $salesInvoice->salesOrder->customer_po_number,
                    'status' => $salesInvoice->salesOrder->status->value,
                    'status_label' => $salesInvoice->salesOrder->status->label(),
                    'payment_terms_days' => (int) $salesInvoice->salesOrder->payment_terms_days,
                    'warehouse' => $salesInvoice->salesOrder->warehouse,
                ] : null,
                'customer' => $salesInvoice->customer,
                'created_by' => $salesInvoice->creator?->name ?? 'System',
                'created_at' => $salesInvoice->created_at?->toIso8601String(),
                'posted_by' => $salesInvoice->poster?->name,
                'posted_at' => $salesInvoice->posted_at?->toIso8601String(),
                'cancelled_by' => $salesInvoice->canceller?->name,
                'cancelled_at' => $salesInvoice->cancelled_at?->toIso8601String(),
                'cancellation_reason' => $salesInvoice->cancellation_reason,
                'voided_by' => $salesInvoice->voider?->name,
                'voided_at' => $salesInvoice->voided_at?->toIso8601String(),
                'void_reason' => $salesInvoice->void_reason,
                'items' => $items,
                'delivery_orders' => $linkedDeliveryOrders,
            ],
            'payments' => $payments,
            'paymentMethods' => PaymentMethod::options(),
            'defaultPaymentDate' => now()->toDateString(),
        ]);
    }

    public function edit(Request $request, SalesInvoice $salesInvoice): Response|RedirectResponse|JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($salesInvoice->isVisibleTo($user), 403, 'You do not have access to this sales invoice.');

        $canViewMargin = $user->can(SystemPermission::SalesInvoicesViewMargin->value);

        if ($salesInvoice->status !== SalesInvoiceStatus::Draft) {
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => 'Only draft sales invoices can be edited.',
                ], 422);
            }

            return redirect()
                ->route('sales.sales-invoices.show', $salesInvoice)
                ->with('error', 'Only draft sales invoices can be edited.');
        }

        $invoiceId = $salesInvoice->id;

        $so = SalesOrder::query()
            ->with([
                'customer:id,code,name,is_active',
                'warehouse:id,code,name,is_active',
                'items.product:id,sku,name,uom_id,is_active',
                'items.product.uom:id,code',
                'deliveryOrders' => static function ($query) use ($invoiceId): void {
                    $query->where('status', DeliveryOrderStatus::Posted->value)
                        ->where(static function ($subQuery) use ($invoiceId): void {
                            $subQuery->whereDoesntHave('salesInvoices', static fn ($q) => $q->where('sales_invoice_delivery_orders.is_active_claim', true))
                                ->orWhereHas('salesInvoices', static fn ($q) => $q
                                    ->where('sales_invoices.id', $invoiceId)
                                    ->where('sales_invoice_delivery_orders.is_active_claim', true));
                        })
                        ->with('items:id,delivery_order_id,sales_order_item_id,quantity,unit_cost')
                        ->orderBy('id');
                },
            ])
            ->findOrFail($salesInvoice->sales_order_id);

        $selectedDoIds = $salesInvoice->deliveryOrders()
            ->wherePivot('is_active_claim', true)
            ->pluck('delivery_orders.id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->values()
            ->all();

        return Inertia::render('sales/sales-invoices/Edit', [
            'canViewMargin' => $canViewMargin,
            'invoice' => [
                'id' => $salesInvoice->id,
                'invoice_number' => $salesInvoice->invoice_number,
                'invoice_date' => $salesInvoice->invoice_date?->toDateString() ?? now()->toDateString(),
                'due_date' => $salesInvoice->due_date?->toDateString() ?? now()->toDateString(),
                'notes' => $salesInvoice->notes ?? '',
                'selected_do_ids' => $selectedDoIds,
                'sales_order' => $this->mapSalesOrderForInvoicing($so, $canViewMargin),
            ],
        ]);
    }

    public function update(UpdateSalesInvoiceRequest $request, SalesInvoice $salesInvoice): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $invoice = $this->salesInvoiceService->updateDraft($user, $salesInvoice, $request->validated());

        return redirect()
            ->route('sales.sales-invoices.show', $invoice)
            ->with('success', "Sales invoice draft {$invoice->invoice_number} updated.");
    }

    public function cancel(Request $request, SalesInvoice $salesInvoice): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($salesInvoice->isVisibleTo($user), 403, 'You do not have access to this sales invoice.');

        $rawReason = $request->input('cancellation_reason');
        if (is_string($rawReason)) {
            $request->merge(['cancellation_reason' => trim($rawReason)]);
        }

        $validated = $request->validate([
            'cancellation_reason' => ['nullable', 'string', 'max:500'],
        ]);

        $invoice = $this->salesInvoiceService->cancelDraft($user, $salesInvoice, $validated['cancellation_reason'] ?? null);

        return redirect()
            ->route('sales.sales-invoices.show', $invoice)
            ->with('success', "Sales invoice draft {$invoice->invoice_number} cancelled.");
    }

    public function post(Request $request, SalesInvoice $salesInvoice): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($salesInvoice->isVisibleTo($user), 403, 'You do not have access to this sales invoice.');

        $invoice = $this->salesInvoiceService->post($user, $salesInvoice);

        return redirect()
            ->route('sales.sales-invoices.show', $invoice)
            ->with('success', "Sales invoice {$invoice->invoice_number} posted as unpaid AR.");
    }

    public function void(VoidSalesInvoiceRequest $request, SalesInvoice $salesInvoice): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $invoice = $this->salesInvoiceService->void($user, $salesInvoice, (string) $request->validated('void_reason'));

        return redirect()
            ->route('sales.sales-invoices.show', $invoice)
            ->with('success', "Sales invoice {$invoice->invoice_number} voided and linked delivery orders released.");
    }

    /**
     * @return array<string, mixed>
     */
    private function mapSalesOrderForInvoicing(SalesOrder $so, bool $canViewMargin): array
    {
        $soItemsById = $so->items->keyBy('id');

        $deliveryOrders = $so->deliveryOrders->map(static function (DeliveryOrder $do) use ($soItemsById, $canViewMargin): array {
            $totalQty = 0;
            $dppTotal = '0.00';
            $cogsTotal = '0.00';
            $items = [];

            foreach ($do->items as $doItem) {
                $soItem = $soItemsById->get($doItem->sales_order_item_id);
                if ($soItem === null) {
                    continue;
                }

                $qty = (int) $doItem->quantity;
                $unitPrice = bcadd((string) $soItem->unit_price, '0', 2);
                $lineTotal = bcmul((string) $qty, $unitPrice, 2);
                $lineCogs = null;

                if ($canViewMargin && $doItem->unit_cost !== null) {
                    $lineCogs = bcmul((string) $qty, bcadd((string) $doItem->unit_cost, '0', 2), 2);
                    $cogsTotal = bcadd($cogsTotal, $lineCogs, 2);
                }

                $totalQty += $qty;
                $dppTotal = bcadd($dppTotal, $lineTotal, 2);

                $items[] = [
                    'sales_order_item_id' => $soItem->id,
                    'product_id' => $soItem->product_id,
                    'sku' => $soItem->product?->sku ?? '',
                    'product_name' => $soItem->product?->name ?? '',
                    'product_is_active' => (bool) ($soItem->product?->is_active ?? false),
                    'uom_code' => $soItem->product?->uom?->code ?? '',
                    'quantity' => $qty,
                    'unit_price' => $unitPrice,
                    'cogs_total' => $lineCogs,
                ];
            }

            return [
                'id' => $do->id,
                'delivery_number' => $do->delivery_number,
                'delivery_date' => $do->delivery_date?->toDateString(),
                'recipient_name' => $do->recipient_name,
                'vehicle_number' => $do->vehicle_number,
                'total_quantity' => $totalQty,
                'total_dpp_value' => $dppTotal,
                'total_cogs' => $canViewMargin ? $cogsTotal : null,
                'items' => $items,
            ];
        })->values()->all();

        return [
            'id' => $so->id,
            'so_number' => $so->so_number,
            'customer_po_number' => $so->customer_po_number,
            'status' => $so->status->value,
            'status_label' => $so->status->label(),
            'customer_id' => $so->customer_id,
            'customer_code' => $so->customer?->code ?? '',
            'customer_name' => $so->customer?->name ?? '',
            'customer_is_active' => (bool) ($so->customer?->is_active ?? false),
            'warehouse_code' => $so->warehouse?->code ?? '',
            'warehouse_name' => $so->warehouse?->name ?? '',
            'payment_terms_days' => (int) $so->payment_terms_days,
            'tax_rate' => bcadd((string) $so->tax_rate, '0', 2),
            'delivery_orders' => $deliveryOrders,
        ];
    }

    private function calculateMarginPercent(string $grossProfit, string $subtotal): ?string
    {
        if (bccomp($subtotal, '0.00', 2) === 0) {
            return null;
        }

        $negative = bccomp($grossProfit, '0.00', 2) < 0;
        $absProfit = $negative ? bcmul($grossProfit, '-1', 2) : $grossProfit;
        $absProfitCents = bcmul($absProfit, '100', 0);
        $subtotalCents = bcmul($subtotal, '100', 0);
        $numerator = bcmul($absProfitCents, '10000', 0);
        $quotient = bcdiv($numerator, $subtotalCents, 0);
        $remainder = bcmod($numerator, $subtotalCents, 0);

        if (bccomp(bcmul($remainder, '2', 0), $subtotalCents, 0) >= 0) {
            $quotient = bcadd($quotient, '1', 0);
        }

        $percentage = bcdiv($quotient, '100', 2);

        return $negative && bccomp($percentage, '0.00', 2) !== 0 ? '-'.$percentage : $percentage;
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    private function statusOptions(): array
    {
        $options = [];

        foreach (SalesInvoiceStatus::cases() as $status) {
            $options[] = [
                'value' => $status->value,
                'label' => $status->label(),
            ];
        }

        $options[] = ['value' => 'overdue', 'label' => 'Overdue'];

        return $options;
    }

    /**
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
            throw ValidationException::withMessages($errors)->redirectTo(route('sales.sales-invoices.index'));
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
