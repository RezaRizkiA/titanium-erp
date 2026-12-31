<?php

namespace App\Http\Controllers\Procurement;

use App\Enums\GoodsReceiptStatus;
use App\Enums\PaymentMethod;
use App\Enums\SupplierInvoiceStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Procurement\StoreSupplierInvoiceRequest;
use App\Http\Requests\Procurement\UpdateSupplierInvoiceRequest;
use App\Http\Requests\Procurement\VoidSupplierInvoiceRequest;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptItem;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\SupplierInvoiceItem;
use App\Models\SupplierInvoicePayment;
use App\Models\User;
use App\Services\Procurement\SupplierInvoiceService;
use App\Support\QueryFilter;
use DateTimeImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class SupplierInvoiceController extends Controller
{
    public function __construct(
        private readonly SupplierInvoiceService $supplierInvoiceService,
    ) {}

    public function index(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();
        $search = QueryFilter::string($request, 'search');
        $rawStatus = QueryFilter::string($request, 'status');
        $selectedSupplierId = QueryFilter::positiveBigint(QueryFilter::string($request, 'supplier_id'));
        $today = now()->toDateString();

        $validStatuses = [
            ...array_column(SupplierInvoiceStatus::cases(), 'value'),
            'overdue',
        ];
        $statusFilter = in_array($rawStatus, $validStatuses, true) ? $rawStatus : '';

        [$dateFrom, $dateTo] = $this->validateDateRange($request);

        $kpiQuery = SupplierInvoice::query()
            ->visibleTo($user)
            ->whereIn('status', [
                SupplierInvoiceStatus::Unpaid->value,
                SupplierInvoiceStatus::PartiallyPaid->value,
            ]);

        if ($selectedSupplierId !== null) {
            $kpiQuery->where('supplier_id', $selectedSupplierId);
        }

        $kpisRow = $kpiQuery
            ->selectRaw('COALESCE(SUM(grand_total - paid_amount), 0) AS outstanding_ap')
            ->selectRaw('COALESCE(SUM(CASE WHEN due_date < ? THEN grand_total - paid_amount ELSE 0 END), 0) AS overdue_ap', [$today])
            ->selectRaw('COALESCE(SUM(CASE WHEN due_date < ? THEN 1 ELSE 0 END), 0) AS overdue_count', [$today])
            ->first();

        $kpis = [
            'outstanding_ap' => bcadd((string) ($kpisRow->outstanding_ap ?? '0'), '0', 2),
            'overdue_ap' => bcadd((string) ($kpisRow->overdue_ap ?? '0'), '0', 2),
            'overdue_count' => (int) ($kpisRow->overdue_count ?? 0),
        ];

        $query = SupplierInvoice::query()
            ->visibleTo($user)
            ->with([
                'purchaseOrder:id,po_number,warehouse_id',
                'purchaseOrder.warehouse:id,code,name',
                'supplier:id,code,name,is_active',
                'creator:id,name',
            ])
            ->withCount('goodsReceipts as linked_gr_count');

        if ($search !== '') {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_strtolower($search));
            $needle = "%{$escaped}%";

            $query->where(function ($subQuery) use ($needle): void {
                $subQuery->whereRaw("LOWER(supplier_invoices.invoice_number) LIKE ? ESCAPE '\\'", [$needle])
                    ->orWhereRaw("LOWER(supplier_invoices.supplier_invoice_number) LIKE ? ESCAPE '\\'", [$needle])
                    ->orWhereHas('purchaseOrder', function ($poQuery) use ($needle): void {
                        $poQuery->whereRaw("LOWER(purchase_orders.po_number) LIKE ? ESCAPE '\\'", [$needle]);
                    })
                    ->orWhereHas('supplier', function ($supplierQuery) use ($needle): void {
                        $supplierQuery->whereRaw("LOWER(suppliers.name) LIKE ? ESCAPE '\\'", [$needle]);
                    });
            });
        }

        if ($selectedSupplierId !== null) {
            $query->where('supplier_invoices.supplier_id', $selectedSupplierId);
        }

        if ($statusFilter === 'overdue') {
            $query->whereIn('supplier_invoices.status', [
                SupplierInvoiceStatus::Unpaid->value,
                SupplierInvoiceStatus::PartiallyPaid->value,
            ])->where('supplier_invoices.due_date', '<', $today);
        } elseif ($statusFilter !== '') {
            $query->where('supplier_invoices.status', $statusFilter);
        }

        if ($dateFrom !== '') {
            $query->where('supplier_invoices.invoice_date', '>=', $dateFrom);
        }

        if ($dateTo !== '') {
            $query->where('supplier_invoices.invoice_date', '<=', $dateTo);
        }

        $invoices = $query
            ->orderByDesc('supplier_invoices.id')
            ->paginate(15)
            ->withQueryString()
            ->through(fn (SupplierInvoice $invoice): array => [
                'id' => $invoice->id,
                'invoice_number' => $invoice->invoice_number,
                'supplier_invoice_number' => $invoice->supplier_invoice_number,
                'purchase_order_id' => $invoice->purchase_order_id,
                'po_number' => $invoice->purchaseOrder?->po_number ?? '',
                'warehouse_code' => $invoice->purchaseOrder?->warehouse?->code ?? '',
                'supplier_id' => $invoice->supplier_id,
                'supplier_code' => $invoice->supplier?->code ?? '',
                'supplier_name' => $invoice->supplier?->name ?? '',
                'supplier_is_active' => (bool) ($invoice->supplier?->is_active ?? false),
                'invoice_date' => $invoice->invoice_date?->toDateString(),
                'due_date' => $invoice->due_date?->toDateString(),
                'grand_total' => bcadd((string) $invoice->grand_total, '0', 2),
                'paid_amount' => bcadd((string) $invoice->paid_amount, '0', 2),
                'balance_due' => $invoice->balance_due,
                'status' => $invoice->status->value,
                'status_label' => $invoice->status->label(),
                'is_overdue' => $invoice->is_overdue,
                'linked_gr_count' => (int) $invoice->linked_gr_count,
                'creator_name' => $invoice->creator?->name ?? 'System',
                'created_at' => $invoice->created_at?->toIso8601String(),
            ]);

        return Inertia::render('procurement/supplier-invoices/Index', [
            'invoices' => $invoices,
            'kpis' => $kpis,
            'suppliers' => Supplier::query()
                ->orderBy('name')
                ->get(['id', 'code', 'name', 'is_active']),
            'statuses' => $this->statusOptions(),
            'filters' => [
                'search' => $search,
                'supplier_id' => $selectedSupplierId !== null ? (string) $selectedSupplierId : '',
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
        $requestedPoId = QueryFilter::positiveBigint(QueryFilter::string($request, 'purchase_order_id'));

        if ($requestedPoId !== null) {
            $requestedPo = PurchaseOrder::query()->select(['id', 'warehouse_id'])->find($requestedPoId);

            if ($requestedPo !== null && ! $user->canAccessWarehouse((int) $requestedPo->warehouse_id)) {
                abort(403, 'You do not have access to this purchase order.');
            }
        }

        $billableOrders = PurchaseOrder::query()
            ->visibleTo($user)
            ->whereHas('goodsReceipts', static function ($query) use ($user): void {
                $query->visibleTo($user)
                    ->where('status', GoodsReceiptStatus::Posted->value)
                    ->whereDoesntHave('supplierInvoices', static fn ($q) => $q->where('supplier_invoice_goods_receipts.is_active_claim', true));
            })
            ->with([
                'supplier:id,code,name,is_active',
                'warehouse:id,code,name,is_active',
                'items.product:id,sku,name,uom_id,is_active',
                'items.product.uom:id,code',
                'goodsReceipts' => static fn ($query) => $query
                    ->visibleTo($user)
                    ->where('status', GoodsReceiptStatus::Posted->value)
                    ->whereDoesntHave('supplierInvoices', static fn ($q) => $q->where('supplier_invoice_goods_receipts.is_active_claim', true))
                    ->with('items:id,goods_receipt_id,purchase_order_item_id,quantity')
                    ->orderBy('id'),
            ])
            ->orderByDesc('id')
            ->get()
            ->map(fn (PurchaseOrder $po): array => $this->mapPurchaseOrderForMatching($po))
            ->filter(static fn (array $po): bool => $po['goods_receipts'] !== [])
            ->values();

        $selectedPoId = $requestedPoId !== null && $billableOrders->contains('id', $requestedPoId)
            ? $requestedPoId
            : null;

        return Inertia::render('procurement/supplier-invoices/Create', [
            'purchaseOrders' => $billableOrders->all(),
            'selectedPurchaseOrderId' => $selectedPoId,
            'defaultInvoiceDate' => now()->toDateString(),
        ]);
    }

    public function store(StoreSupplierInvoiceRequest $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $invoice = $this->supplierInvoiceService->createDraft($user, $request->validated());

        return redirect()
            ->route('procurement.supplier-invoices.show', $invoice)
            ->with('success', "Supplier invoice draft {$invoice->invoice_number} created.");
    }

    public function show(Request $request, SupplierInvoice $supplierInvoice): Response
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($supplierInvoice->isVisibleTo($user), 403, 'You do not have access to this supplier invoice.');

        $supplierInvoice->load([
            'purchaseOrder:id,po_number,warehouse_id,status,payment_terms_days,tax_rate',
            'purchaseOrder.warehouse:id,code,name,is_active',
            'supplier:id,code,name,is_active',
            'items.product:id,sku,name,uom_id,is_active',
            'items.product.uom:id,code',
            'items.purchaseOrderItem:id,ordered_qty,received_qty,unit_price',
            'goodsReceipts' => static fn ($query) => $query
                ->with(['warehouse:id,code,name', 'poster:id,name', 'items:id,goods_receipt_id,quantity,unit_cost'])
                ->withCount('items')
                ->withSum('items as total_quantity', 'quantity')
                ->orderBy('goods_receipts.id'),
            'payments' => static fn ($query) => $query
                ->with(['creator:id,name', 'voider:id,name'])
                ->orderByDesc('id'),
            'creator:id,name',
            'poster:id,name',
            'canceller:id,name',
            'voider:id,name',
        ]);

        $items = $supplierInvoice->items->map(static fn (SupplierInvoiceItem $item): array => [
            'id' => $item->id,
            'purchase_order_item_id' => $item->purchase_order_item_id,
            'product_id' => $item->product_id,
            'sku' => $item->product?->sku ?? '',
            'product_name' => $item->product?->name ?? '',
            'product_is_active' => (bool) ($item->product?->is_active ?? false),
            'uom_code' => $item->product?->uom?->code ?? '',
            'po_ordered_qty' => (int) ($item->purchaseOrderItem?->ordered_qty ?? 0),
            'po_received_qty' => (int) ($item->purchaseOrderItem?->received_qty ?? 0),
            'quantity' => (int) $item->quantity,
            'unit_price' => bcadd((string) $item->unit_price, '0', 2),
            'line_total' => bcadd((string) $item->line_total, '0', 2),
        ])->values()->all();

        $linkedGoodsReceipts = $supplierInvoice->goodsReceipts->map(static function (GoodsReceipt $gr): array {
            $dppTotal = '0.00';
            foreach ($gr->items as $grItem) {
                $lineTotal = bcmul((string) (int) $grItem->quantity, bcadd((string) $grItem->unit_cost, '0', 2), 2);
                $dppTotal = bcadd($dppTotal, $lineTotal, 2);
            }

            return [
                'id' => $gr->id,
                'receipt_number' => $gr->receipt_number,
                'received_date' => $gr->received_date?->toDateString(),
                'supplier_delivery_note' => $gr->supplier_delivery_note,
                'warehouse_code' => $gr->warehouse?->code ?? '',
                'status' => $gr->status->value,
                'status_label' => $gr->status->label(),
                'items_count' => (int) $gr->items_count,
                'total_quantity' => (int) ($gr->total_quantity ?? 0),
                'total_dpp_value' => $dppTotal,
                'posted_by' => $gr->poster?->name,
                'is_active_claim' => (bool) ($gr->pivot->is_active_claim ?? false),
            ];
        })->values()->all();

        $payments = $supplierInvoice->payments->map(static fn (SupplierInvoicePayment $payment): array => [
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

        return Inertia::render('procurement/supplier-invoices/Show', [
            'invoice' => [
                'id' => $supplierInvoice->id,
                'invoice_number' => $supplierInvoice->invoice_number,
                'supplier_invoice_number' => $supplierInvoice->supplier_invoice_number,
                'status' => $supplierInvoice->status->value,
                'status_label' => $supplierInvoice->status->label(),
                'is_overdue' => $supplierInvoice->is_overdue,
                'invoice_date' => $supplierInvoice->invoice_date?->toDateString(),
                'due_date' => $supplierInvoice->due_date?->toDateString(),
                'tax_rate' => bcadd((string) $supplierInvoice->tax_rate, '0', 2),
                'subtotal' => bcadd((string) $supplierInvoice->subtotal, '0', 2),
                'tax_amount' => bcadd((string) $supplierInvoice->tax_amount, '0', 2),
                'grand_total' => bcadd((string) $supplierInvoice->grand_total, '0', 2),
                'paid_amount' => bcadd((string) $supplierInvoice->paid_amount, '0', 2),
                'balance_due' => $supplierInvoice->balance_due,
                'notes' => $supplierInvoice->notes,
                'purchase_order' => $supplierInvoice->purchaseOrder ? [
                    'id' => $supplierInvoice->purchaseOrder->id,
                    'po_number' => $supplierInvoice->purchaseOrder->po_number,
                    'status' => $supplierInvoice->purchaseOrder->status->value,
                    'status_label' => $supplierInvoice->purchaseOrder->status->label(),
                    'payment_terms_days' => (int) $supplierInvoice->purchaseOrder->payment_terms_days,
                    'warehouse' => $supplierInvoice->purchaseOrder->warehouse,
                ] : null,
                'supplier' => $supplierInvoice->supplier,
                'created_by' => $supplierInvoice->creator?->name ?? 'System',
                'created_at' => $supplierInvoice->created_at?->toIso8601String(),
                'posted_by' => $supplierInvoice->poster?->name,
                'posted_at' => $supplierInvoice->posted_at?->toIso8601String(),
                'cancelled_by' => $supplierInvoice->canceller?->name,
                'cancelled_at' => $supplierInvoice->cancelled_at?->toIso8601String(),
                'cancellation_reason' => $supplierInvoice->cancellation_reason,
                'voided_by' => $supplierInvoice->voider?->name,
                'voided_at' => $supplierInvoice->voided_at?->toIso8601String(),
                'void_reason' => $supplierInvoice->void_reason,
                'items' => $items,
                'goods_receipts' => $linkedGoodsReceipts,
            ],
            'payments' => $payments,
            'paymentMethods' => PaymentMethod::options(),
            'defaultPaymentDate' => now()->toDateString(),
        ]);
    }

    public function edit(Request $request, SupplierInvoice $supplierInvoice): Response|RedirectResponse|JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($supplierInvoice->isVisibleTo($user), 403, 'You do not have access to this supplier invoice.');

        if ($supplierInvoice->status !== SupplierInvoiceStatus::Draft) {
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => 'Only draft supplier invoices can be edited.',
                ], 422);
            }

            return redirect()
                ->route('procurement.supplier-invoices.show', $supplierInvoice)
                ->with('error', 'Only draft supplier invoices can be edited.');
        }

        $invoiceId = $supplierInvoice->id;

        $po = PurchaseOrder::query()
            ->with([
                'supplier:id,code,name,is_active',
                'warehouse:id,code,name,is_active',
                'items.product:id,sku,name,uom_id,is_active',
                'items.product.uom:id,code',
                'goodsReceipts' => static function ($query) use ($invoiceId): void {
                    $query->where('status', GoodsReceiptStatus::Posted->value)
                        ->where(static function ($subQuery) use ($invoiceId): void {
                            $subQuery->whereDoesntHave('supplierInvoices', static fn ($q) => $q->where('supplier_invoice_goods_receipts.is_active_claim', true))
                                ->orWhereHas('supplierInvoices', static fn ($q) => $q
                                    ->where('supplier_invoices.id', $invoiceId)
                                    ->where('supplier_invoice_goods_receipts.is_active_claim', true));
                        })
                        ->with('items:id,goods_receipt_id,purchase_order_item_id,quantity')
                        ->orderBy('id');
                },
            ])
            ->findOrFail($supplierInvoice->purchase_order_id);

        $selectedGrIds = $supplierInvoice->goodsReceipts()
            ->wherePivot('is_active_claim', true)
            ->pluck('goods_receipts.id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->values()
            ->all();

        return Inertia::render('procurement/supplier-invoices/Edit', [
            'invoice' => [
                'id' => $supplierInvoice->id,
                'invoice_number' => $supplierInvoice->invoice_number,
                'supplier_invoice_number' => $supplierInvoice->supplier_invoice_number,
                'invoice_date' => $supplierInvoice->invoice_date?->toDateString() ?? now()->toDateString(),
                'due_date' => $supplierInvoice->due_date?->toDateString() ?? now()->toDateString(),
                'notes' => $supplierInvoice->notes ?? '',
                'selected_gr_ids' => $selectedGrIds,
                'purchase_order' => $this->mapPurchaseOrderForMatching($po),
            ],
        ]);
    }

    public function update(UpdateSupplierInvoiceRequest $request, SupplierInvoice $supplierInvoice): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $invoice = $this->supplierInvoiceService->updateDraft($user, $supplierInvoice, $request->validated());

        return redirect()
            ->route('procurement.supplier-invoices.show', $invoice)
            ->with('success', "Supplier invoice draft {$invoice->invoice_number} updated.");
    }

    public function cancel(Request $request, SupplierInvoice $supplierInvoice): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($supplierInvoice->isVisibleTo($user), 403, 'You do not have access to this supplier invoice.');

        $rawReason = $request->input('cancellation_reason');
        if (is_string($rawReason)) {
            $request->merge(['cancellation_reason' => trim($rawReason)]);
        }

        $validated = $request->validate([
            'cancellation_reason' => ['nullable', 'string', 'max:500'],
        ]);

        $invoice = $this->supplierInvoiceService->cancelDraft($user, $supplierInvoice, $validated['cancellation_reason'] ?? null);

        return redirect()
            ->route('procurement.supplier-invoices.show', $invoice)
            ->with('success', "Supplier invoice draft {$invoice->invoice_number} cancelled.");
    }

    public function post(Request $request, SupplierInvoice $supplierInvoice): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($supplierInvoice->isVisibleTo($user), 403, 'You do not have access to this supplier invoice.');

        $invoice = $this->supplierInvoiceService->post($user, $supplierInvoice);

        return redirect()
            ->route('procurement.supplier-invoices.show', $invoice)
            ->with('success', "Supplier invoice {$invoice->invoice_number} posted as unpaid AP.");
    }

    public function void(VoidSupplierInvoiceRequest $request, SupplierInvoice $supplierInvoice): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $invoice = $this->supplierInvoiceService->void($user, $supplierInvoice, (string) $request->validated('void_reason'));

        return redirect()
            ->route('procurement.supplier-invoices.show', $invoice)
            ->with('success', "Supplier invoice {$invoice->invoice_number} voided and linked goods receipts released.");
    }

    /**
     * @return array<string, mixed>
     */
    private function mapPurchaseOrderForMatching(PurchaseOrder $po): array
    {
        $poItemsById = $po->items->keyBy('id');

        $goodsReceipts = $po->goodsReceipts->map(static function (GoodsReceipt $gr) use ($poItemsById): array {
            $totalQuantity = 0;
            $dppTotal = '0.00';

            $items = $gr->items->map(static function (GoodsReceiptItem $grItem) use ($poItemsById, &$totalQuantity, &$dppTotal): ?array {
                /** @var PurchaseOrderItem|null $poItem */
                $poItem = $poItemsById->get($grItem->purchase_order_item_id);
                if ($poItem === null) {
                    return null;
                }

                $qty = (int) $grItem->quantity;
                $unitPrice = bcadd((string) $poItem->unit_price, '0', 2);
                $lineTotal = bcmul((string) $qty, $unitPrice, 2);

                $totalQuantity += $qty;
                $dppTotal = bcadd($dppTotal, $lineTotal, 2);

                return [
                    'purchase_order_item_id' => $poItem->id,
                    'product_id' => (int) $poItem->product_id,
                    'sku' => $poItem->product?->sku ?? '',
                    'product_name' => $poItem->product?->name ?? '',
                    'product_is_active' => (bool) ($poItem->product?->is_active ?? false),
                    'uom_code' => $poItem->product?->uom?->code ?? '',
                    'quantity' => $qty,
                    'unit_price' => $unitPrice,
                ];
            })->filter()->values()->all();

            return [
                'id' => $gr->id,
                'receipt_number' => $gr->receipt_number,
                'received_date' => $gr->received_date?->toDateString(),
                'supplier_delivery_note' => $gr->supplier_delivery_note,
                'total_quantity' => $totalQuantity,
                'total_dpp_value' => $dppTotal,
                'items' => $items,
            ];
        })->values()->all();

        return [
            'id' => $po->id,
            'po_number' => $po->po_number,
            'status' => $po->status->value,
            'status_label' => $po->status->label(),
            'supplier_id' => $po->supplier_id,
            'supplier_code' => $po->supplier?->code ?? '',
            'supplier_name' => $po->supplier?->name ?? '',
            'supplier_is_active' => (bool) ($po->supplier?->is_active ?? false),
            'warehouse_code' => $po->warehouse?->code ?? '',
            'warehouse_name' => $po->warehouse?->name ?? '',
            'payment_terms_days' => (int) $po->payment_terms_days,
            'tax_rate' => bcadd((string) $po->tax_rate, '0', 2),
            'goods_receipts' => $goodsReceipts,
        ];
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    private function statusOptions(): array
    {
        return [
            ['value' => SupplierInvoiceStatus::Draft->value, 'label' => SupplierInvoiceStatus::Draft->label()],
            ['value' => SupplierInvoiceStatus::Unpaid->value, 'label' => SupplierInvoiceStatus::Unpaid->label()],
            ['value' => SupplierInvoiceStatus::PartiallyPaid->value, 'label' => SupplierInvoiceStatus::PartiallyPaid->label()],
            ['value' => 'overdue', 'label' => 'Overdue'],
            ['value' => SupplierInvoiceStatus::Paid->value, 'label' => SupplierInvoiceStatus::Paid->label()],
            ['value' => SupplierInvoiceStatus::Cancelled->value, 'label' => SupplierInvoiceStatus::Cancelled->label()],
            ['value' => SupplierInvoiceStatus::Void->value, 'label' => SupplierInvoiceStatus::Void->label()],
        ];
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
            throw ValidationException::withMessages($errors)->redirectTo(route('procurement.supplier-invoices.index'));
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
