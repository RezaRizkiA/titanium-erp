<?php

namespace App\Http\Controllers\Procurement;

use App\Enums\GoodsReceiptStatus;
use App\Enums\PurchaseOrderStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Procurement\CancelPurchaseOrderRequest;
use App\Http\Requests\Procurement\ClosePurchaseOrderRequest;
use App\Http\Requests\Procurement\RejectPurchaseOrderRequest;
use App\Http\Requests\Procurement\StorePurchaseOrderRequest;
use App\Http\Requests\Procurement\UpdatePurchaseOrderRequest;
use App\Models\GoodsReceipt;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Procurement\PurchaseOrderService;
use App\Support\QueryFilter;
use DateTimeImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class PurchaseOrderController extends Controller
{
    public function __construct(
        private readonly PurchaseOrderService $purchaseOrderService,
    ) {}

    public function index(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();

        $search = QueryFilter::string($request, 'search');
        $rawStatus = QueryFilter::string($request, 'status');
        $status = PurchaseOrderStatus::tryFrom($rawStatus);
        $selectedSupplierId = QueryFilter::positiveBigint(QueryFilter::string($request, 'supplier_id'));
        $selectedWarehouseId = QueryFilter::positiveBigint(QueryFilter::string($request, 'warehouse_id'));

        if ($selectedWarehouseId !== null && ! $user->canAccessWarehouse($selectedWarehouseId)) {
            abort(403);
        }

        [$dateFrom, $dateTo] = $this->validateDateRange($request);

        $query = PurchaseOrder::query()
            ->visibleTo($user)
            ->with([
                'supplier:id,code,name,is_active',
                'warehouse:id,code,name,is_active',
                'creator:id,name',
            ])
            ->withCount('items');

        if ($search !== '') {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_strtolower($search));
            $needle = "%{$escaped}%";

            $query->where(function ($subQuery) use ($needle): void {
                $subQuery->whereRaw("LOWER(purchase_orders.po_number) LIKE ? ESCAPE '\\'", [$needle])
                    ->orWhereHas('supplier', function ($supplierQuery) use ($needle): void {
                        $supplierQuery->whereRaw("LOWER(suppliers.name) LIKE ? ESCAPE '\\'", [$needle]);
                    });
            });
        }

        if ($status !== null) {
            $query->where('purchase_orders.status', $status->value);
        }

        if ($selectedSupplierId !== null) {
            $query->where('purchase_orders.supplier_id', $selectedSupplierId);
        }

        if ($selectedWarehouseId !== null) {
            $query->where('purchase_orders.warehouse_id', $selectedWarehouseId);
        }

        if ($dateFrom !== '') {
            $query->where('purchase_orders.order_date', '>=', $dateFrom);
        }

        if ($dateTo !== '') {
            $query->where('purchase_orders.order_date', '<=', $dateTo);
        }

        $purchaseOrders = $query
            ->orderByDesc('purchase_orders.id')
            ->paginate(15)
            ->withQueryString()
            ->through(fn (PurchaseOrder $po): array => [
                'id' => $po->id,
                'po_number' => $po->po_number,
                'supplier_id' => $po->supplier_id,
                'supplier_code' => $po->supplier?->code ?? '',
                'supplier_name' => $po->supplier?->name ?? '',
                'supplier_is_active' => (bool) ($po->supplier?->is_active ?? false),
                'warehouse_id' => $po->warehouse_id,
                'warehouse_code' => $po->warehouse?->code ?? '',
                'warehouse_name' => $po->warehouse?->name ?? '',
                'warehouse_is_active' => (bool) ($po->warehouse?->is_active ?? false),
                'order_date' => $po->order_date?->toDateString(),
                'expected_delivery_date' => $po->expected_delivery_date?->toDateString(),
                'payment_terms_days' => (int) $po->payment_terms_days,
                'grand_total' => bcadd((string) $po->grand_total, '0', 2),
                'status' => $po->status->value,
                'status_label' => $po->status->label(),
                'items_count' => (int) $po->items_count,
                'creator_name' => $po->creator?->name ?? 'System',
                'created_at' => $po->created_at?->toIso8601String(),
            ]);

        return Inertia::render('procurement/purchase-orders/Index', [
            'purchaseOrders' => $purchaseOrders,
            'warehouses' => Warehouse::query()
                ->accessibleBy($user)
                ->orderBy('code')
                ->get(['id', 'code', 'name', 'is_active']),
            'suppliers' => Supplier::query()
                ->orderBy('name')
                ->get(['id', 'code', 'name', 'is_active']),
            'statuses' => $this->statusOptions(),
            'filters' => [
                'search' => $search,
                'status' => $status?->value ?? '',
                'supplier_id' => $selectedSupplierId !== null ? (string) $selectedSupplierId : '',
                'warehouse_id' => $selectedWarehouseId !== null ? (string) $selectedWarehouseId : '',
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
            ],
        ]);
    }

    public function create(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();

        return Inertia::render('procurement/purchase-orders/Create', [
            ...$this->formOptions($user),
            'defaultOrderDate' => now()->toDateString(),
            'defaultTaxRate' => '11.00',
        ]);
    }

    public function store(StorePurchaseOrderRequest $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $po = $this->purchaseOrderService->createDraft($user, $request->validated());

        return redirect()
            ->route('procurement.purchase-orders.show', $po)
            ->with('success', "Purchase order draft {$po->po_number} created.");
    }

    public function show(Request $request, PurchaseOrder $purchaseOrder): Response
    {
        /** @var User $user */
        $user = $request->user();

        if (! $purchaseOrder->isVisibleTo($user)) {
            abort(403);
        }

        $purchaseOrder->load([
            'supplier:id,code,name,contact_person,phone,email,payment_terms_days,is_active',
            'warehouse:id,code,name,is_active',
            'items.product:id,sku,name,uom_id,is_active',
            'items.product.uom:id,code',
            'creator:id,name',
            'submitter:id,name',
            'approver:id,name',
            'rejecter:id,name',
            'closer:id,name',
            'canceller:id,name',
            'goodsReceipts' => static fn ($query) => $query
                ->with(['creator:id,name', 'poster:id,name'])
                ->withCount('items')
                ->withSum('items as total_quantity', 'quantity')
                ->orderByDesc('id'),
            'supplierInvoices' => static fn ($query) => $query
                ->with('creator:id,name')
                ->orderByDesc('id'),
        ]);

        $hasUnbilledPostedGr = $purchaseOrder->goodsReceipts()
            ->where('status', GoodsReceiptStatus::Posted->value)
            ->whereDoesntHave('supplierInvoices', static fn ($q) => $q->where('supplier_invoice_goods_receipts.is_active_claim', true))
            ->exists();

        $totalOrderedQty = 0;
        $totalReceivedQty = 0;

        $items = $purchaseOrder->items->map(function (PurchaseOrderItem $item) use (&$totalOrderedQty, &$totalReceivedQty): array {
            $orderedQty = (int) $item->ordered_qty;
            $receivedQty = (int) $item->received_qty;
            $remainingQty = (int) $item->remaining_qty;

            $totalOrderedQty += $orderedQty;
            $totalReceivedQty += $receivedQty;

            return [
                'id' => $item->id,
                'product_id' => $item->product_id,
                'sku' => $item->product?->sku ?? '',
                'product_name' => $item->product?->name ?? '',
                'product_is_active' => (bool) ($item->product?->is_active ?? false),
                'uom_code' => $item->product?->uom?->code ?? '',
                'ordered_qty' => $orderedQty,
                'received_qty' => $receivedQty,
                'remaining_qty' => $remainingQty,
                'unit_price' => bcadd((string) $item->unit_price, '0', 2),
                'line_total' => bcadd((string) $item->line_total, '0', 2),
                'notes' => $item->notes,
            ];
        })->values()->all();

        return Inertia::render('procurement/purchase-orders/Show', [
            'purchaseOrder' => [
                'id' => $purchaseOrder->id,
                'po_number' => $purchaseOrder->po_number,
                'status' => $purchaseOrder->status->value,
                'status_label' => $purchaseOrder->status->label(),
                'order_date' => $purchaseOrder->order_date?->toDateString(),
                'expected_delivery_date' => $purchaseOrder->expected_delivery_date?->toDateString(),
                'payment_terms_days' => (int) $purchaseOrder->payment_terms_days,
                'tax_rate' => bcadd((string) $purchaseOrder->tax_rate, '0', 2),
                'subtotal' => bcadd((string) $purchaseOrder->subtotal, '0', 2),
                'tax_amount' => bcadd((string) $purchaseOrder->tax_amount, '0', 2),
                'grand_total' => bcadd((string) $purchaseOrder->grand_total, '0', 2),
                'notes' => $purchaseOrder->notes,
                'supplier' => $purchaseOrder->supplier,
                'warehouse' => $purchaseOrder->warehouse,
                'created_by' => $purchaseOrder->creator?->name ?? 'System',
                'created_at' => $purchaseOrder->created_at?->toIso8601String(),
                'submitted_by' => $purchaseOrder->submitter?->name,
                'submitted_at' => $purchaseOrder->submitted_at?->toIso8601String(),
                'approved_by' => $purchaseOrder->approver?->name,
                'approved_at' => $purchaseOrder->approved_at?->toIso8601String(),
                'rejected_by' => $purchaseOrder->rejecter?->name,
                'rejected_at' => $purchaseOrder->rejected_at?->toIso8601String(),
                'rejection_reason' => $purchaseOrder->rejection_reason,
                'closed_by' => $purchaseOrder->closer?->name,
                'closed_at' => $purchaseOrder->closed_at?->toIso8601String(),
                'close_reason' => $purchaseOrder->close_reason,
                'cancelled_by' => $purchaseOrder->canceller?->name,
                'cancelled_at' => $purchaseOrder->cancelled_at?->toIso8601String(),
                'cancellation_reason' => $purchaseOrder->cancellation_reason,
                'summary' => [
                    'items_count' => count($items),
                    'total_ordered_qty' => $totalOrderedQty,
                    'total_received_qty' => $totalReceivedQty,
                    'total_remaining_qty' => $totalOrderedQty - $totalReceivedQty,
                ],
                'items' => $items,
                'goods_receipts' => $purchaseOrder->goodsReceipts->map(static fn (GoodsReceipt $gr): array => [
                    'id' => $gr->id,
                    'receipt_number' => $gr->receipt_number,
                    'received_date' => $gr->received_date?->toDateString(),
                    'supplier_delivery_note' => $gr->supplier_delivery_note,
                    'status' => $gr->status->value,
                    'status_label' => $gr->status->label(),
                    'items_count' => (int) $gr->items_count,
                    'total_quantity' => (int) ($gr->total_quantity ?? 0),
                    'creator_name' => $gr->creator?->name ?? 'System',
                    'posted_by' => $gr->poster?->name,
                    'posted_at' => $gr->posted_at?->toIso8601String(),
                ])->values()->all(),
                'has_unbilled_posted_gr' => $hasUnbilledPostedGr,
                'supplier_invoices' => $purchaseOrder->supplierInvoices->map(static fn (SupplierInvoice $inv): array => [
                    'id' => $inv->id,
                    'invoice_number' => $inv->invoice_number,
                    'supplier_invoice_number' => $inv->supplier_invoice_number,
                    'invoice_date' => $inv->invoice_date?->toDateString(),
                    'due_date' => $inv->due_date?->toDateString(),
                    'grand_total' => bcadd((string) $inv->grand_total, '0', 2),
                    'paid_amount' => bcadd((string) $inv->paid_amount, '0', 2),
                    'balance_due' => $inv->balance_due,
                    'status' => $inv->status->value,
                    'status_label' => $inv->status->label(),
                    'is_overdue' => $inv->is_overdue,
                    'creator_name' => $inv->creator?->name ?? 'System',
                ])->values()->all(),
            ],
        ]);
    }

    public function edit(Request $request, PurchaseOrder $purchaseOrder): Response|RedirectResponse|JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        if (! $user->canAccessWarehouse((int) $purchaseOrder->warehouse_id)) {
            abort(403);
        }

        if ($purchaseOrder->status !== PurchaseOrderStatus::Draft) {
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => 'Only draft purchase orders can be edited.',
                ], 422);
            }

            return redirect()
                ->route('procurement.purchase-orders.show', $purchaseOrder)
                ->with('error', 'Only draft purchase orders can be edited.');
        }

        $purchaseOrder->load('items:id,purchase_order_id,product_id,ordered_qty,unit_price,notes');

        return Inertia::render('procurement/purchase-orders/Edit', [
            ...$this->formOptions($user, $purchaseOrder),
            'purchaseOrder' => [
                'id' => $purchaseOrder->id,
                'po_number' => $purchaseOrder->po_number,
                'supplier_id' => $purchaseOrder->supplier_id,
                'warehouse_id' => $purchaseOrder->warehouse_id,
                'order_date' => $purchaseOrder->order_date?->toDateString() ?? now()->toDateString(),
                'expected_delivery_date' => $purchaseOrder->expected_delivery_date?->toDateString() ?? '',
                'payment_terms_days' => (int) $purchaseOrder->payment_terms_days,
                'tax_rate' => bcadd((string) $purchaseOrder->tax_rate, '0', 2),
                'notes' => $purchaseOrder->notes ?? '',
                'items' => $purchaseOrder->items->map(static fn (PurchaseOrderItem $item): array => [
                    'product_id' => $item->product_id,
                    'ordered_qty' => (int) $item->ordered_qty,
                    'unit_price' => bcadd((string) $item->unit_price, '0', 2),
                    'notes' => $item->notes ?? '',
                ])->values()->all(),
            ],
        ]);
    }

    public function update(UpdatePurchaseOrderRequest $request, PurchaseOrder $purchaseOrder): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $po = $this->purchaseOrderService->updateDraft($user, $purchaseOrder, $request->validated());

        return redirect()
            ->route('procurement.purchase-orders.show', $po)
            ->with('success', "Purchase order draft {$po->po_number} updated.");
    }

    public function submit(Request $request, PurchaseOrder $purchaseOrder): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $po = $this->purchaseOrderService->submit($user, $purchaseOrder);

        return redirect()
            ->route('procurement.purchase-orders.show', $po)
            ->with('success', "Purchase order {$po->po_number} submitted for approval.");
    }

    public function cancelDraft(Request $request, PurchaseOrder $purchaseOrder): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $rawReason = $request->input('cancellation_reason');
        if (is_string($rawReason)) {
            $request->merge(['cancellation_reason' => trim($rawReason)]);
        }

        $validated = $request->validate([
            'cancellation_reason' => ['nullable', 'string', 'max:500'],
        ]);

        $po = $this->purchaseOrderService->cancelDraft($user, $purchaseOrder, $validated['cancellation_reason'] ?? null);

        return redirect()
            ->route('procurement.purchase-orders.show', $po)
            ->with('success', "Purchase order draft {$po->po_number} cancelled.");
    }

    public function approve(Request $request, PurchaseOrder $purchaseOrder): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $po = $this->purchaseOrderService->approve($user, $purchaseOrder);

        return redirect()
            ->route('procurement.purchase-orders.show', $po)
            ->with('success', "Purchase order {$po->po_number} approved.");
    }

    public function reject(RejectPurchaseOrderRequest $request, PurchaseOrder $purchaseOrder): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $po = $this->purchaseOrderService->reject($user, $purchaseOrder, (string) $request->validated('rejection_reason'));

        return redirect()
            ->route('procurement.purchase-orders.show', $po)
            ->with('success', "Purchase order {$po->po_number} rejected.");
    }

    public function cancel(CancelPurchaseOrderRequest $request, PurchaseOrder $purchaseOrder): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $po = $this->purchaseOrderService->cancel($user, $purchaseOrder, (string) $request->validated('cancellation_reason'));

        return redirect()
            ->route('procurement.purchase-orders.show', $po)
            ->with('success', "Purchase order {$po->po_number} cancelled.");
    }

    public function close(ClosePurchaseOrderRequest $request, PurchaseOrder $purchaseOrder): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $po = $this->purchaseOrderService->closeShort($user, $purchaseOrder, (string) $request->validated('close_reason'));

        return redirect()
            ->route('procurement.purchase-orders.show', $po)
            ->with('success', "Purchase order {$po->po_number} closed short.");
    }

    /**
     * @return array<string, mixed>
     */
    private function formOptions(User $user, ?PurchaseOrder $existingPo = null): array
    {
        $selectedSupplierId = $existingPo?->supplier_id;
        $selectedWarehouseId = $existingPo?->warehouse_id;
        $selectedProductIds = $existingPo?->items->pluck('product_id')->all() ?? [];

        $suppliers = Supplier::query()
            ->where(function ($query) use ($selectedSupplierId): void {
                $query->where('is_active', true);
                if ($selectedSupplierId !== null) {
                    $query->orWhere('id', $selectedSupplierId);
                }
            })
            ->orderBy('name')
            ->get(['id', 'code', 'name', 'payment_terms_days', 'is_active'])
            ->map(static fn (Supplier $supplier): array => [
                'id' => $supplier->id,
                'code' => $supplier->code,
                'name' => $supplier->name,
                'payment_terms_days' => (int) $supplier->payment_terms_days,
                'is_active' => (bool) $supplier->is_active,
            ])
            ->values()
            ->all();

        $warehouses = Warehouse::query()
            ->accessibleBy($user)
            ->where(function ($query) use ($selectedWarehouseId): void {
                $query->where('is_active', true);
                if ($selectedWarehouseId !== null) {
                    $query->orWhere('id', $selectedWarehouseId);
                }
            })
            ->orderBy('code')
            ->get(['id', 'code', 'name', 'is_active']);

        $products = Product::query()
            ->with('uom:id,code')
            ->where(function ($query) use ($selectedProductIds): void {
                $query->where('is_active', true);
                if ($selectedProductIds !== []) {
                    $query->orWhereIn('id', $selectedProductIds);
                }
            })
            ->orderBy('sku')
            ->get(['id', 'sku', 'name', 'uom_id', 'purchase_price', 'is_active'])
            ->map(static fn (Product $product): array => [
                'id' => $product->id,
                'sku' => $product->sku,
                'name' => $product->name,
                'uom_code' => $product->uom?->code ?? '',
                'purchase_price' => bcadd((string) $product->purchase_price, '0', 2),
                'is_active' => (bool) $product->is_active,
            ])
            ->values()
            ->all();

        return [
            'suppliers' => $suppliers,
            'warehouses' => $warehouses,
            'products' => $products,
        ];
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    private function statusOptions(): array
    {
        return array_map(
            static fn (PurchaseOrderStatus $status): array => [
                'value' => $status->value,
                'label' => $status->label(),
            ],
            PurchaseOrderStatus::cases(),
        );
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
            throw ValidationException::withMessages($errors)->redirectTo(route('procurement.purchase-orders.index'));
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
