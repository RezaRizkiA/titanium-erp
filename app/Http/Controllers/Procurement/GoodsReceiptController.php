<?php

namespace App\Http\Controllers\Procurement;

use App\Enums\GoodsReceiptStatus;
use App\Enums\PurchaseOrderStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Procurement\CancelPostedGoodsReceiptRequest;
use App\Http\Requests\Procurement\StoreGoodsReceiptRequest;
use App\Http\Requests\Procurement\UpdateGoodsReceiptRequest;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptItem;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Procurement\GoodsReceiptService;
use App\Support\QueryFilter;
use DateTimeImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class GoodsReceiptController extends Controller
{
    public function __construct(
        private readonly GoodsReceiptService $goodsReceiptService,
    ) {}

    public function index(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();

        $search = QueryFilter::string($request, 'search');
        $rawStatus = QueryFilter::string($request, 'status');
        $status = GoodsReceiptStatus::tryFrom($rawStatus);
        $rawBillingStatus = QueryFilter::string($request, 'billing_status');
        $billingStatus = in_array($rawBillingStatus, ['unbilled', 'billed'], true) ? $rawBillingStatus : 'all';
        $selectedWarehouseId = QueryFilter::positiveBigint(QueryFilter::string($request, 'warehouse_id'));

        if ($selectedWarehouseId !== null && ! $user->canAccessWarehouse($selectedWarehouseId)) {
            abort(403);
        }

        [$dateFrom, $dateTo] = $this->validateDateRange($request);

        $query = GoodsReceipt::query()
            ->visibleTo($user)
            ->with([
                'purchaseOrder:id,po_number,supplier_id,status',
                'purchaseOrder.supplier:id,code,name,is_active',
                'warehouse:id,code,name,is_active',
                'creator:id,name',
                'supplierInvoices' => static fn ($q) => $q
                    ->wherePivot('is_active_claim', true)
                    ->select('supplier_invoices.id', 'supplier_invoices.invoice_number', 'supplier_invoices.status'),
            ])
            ->withCount('items')
            ->withSum('items as total_quantity', 'quantity');

        if ($search !== '') {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_strtolower($search));
            $needle = "%{$escaped}%";

            $query->where(function ($subQuery) use ($needle): void {
                $subQuery->whereRaw("LOWER(goods_receipts.receipt_number) LIKE ? ESCAPE '\\'", [$needle])
                    ->orWhereRaw("LOWER(COALESCE(goods_receipts.supplier_delivery_note, '')) LIKE ? ESCAPE '\\'", [$needle])
                    ->orWhereHas('purchaseOrder', function ($poQuery) use ($needle): void {
                        $poQuery->whereRaw("LOWER(purchase_orders.po_number) LIKE ? ESCAPE '\\'", [$needle]);
                    });
            });
        }

        if ($status !== null) {
            $query->where('goods_receipts.status', $status->value);
        }

        if ($billingStatus === 'unbilled') {
            $query->where('goods_receipts.status', GoodsReceiptStatus::Posted->value)
                ->whereDoesntHave('supplierInvoices', static fn ($q) => $q->where('supplier_invoice_goods_receipts.is_active_claim', true));
        } elseif ($billingStatus === 'billed') {
            $query->whereHas('supplierInvoices', static fn ($q) => $q->where('supplier_invoice_goods_receipts.is_active_claim', true));
        }

        if ($selectedWarehouseId !== null) {
            $query->where('goods_receipts.warehouse_id', $selectedWarehouseId);
        }

        if ($dateFrom !== '') {
            $query->where('goods_receipts.received_date', '>=', $dateFrom);
        }

        if ($dateTo !== '') {
            $query->where('goods_receipts.received_date', '<=', $dateTo);
        }

        $goodsReceipts = $query
            ->orderByDesc('goods_receipts.id')
            ->paginate(15)
            ->withQueryString()
            ->through(function (GoodsReceipt $gr): array {
                $activeInvoice = $gr->supplierInvoices->first();

                return [
                    'id' => $gr->id,
                    'receipt_number' => $gr->receipt_number,
                    'purchase_order_id' => $gr->purchase_order_id,
                    'po_number' => $gr->purchaseOrder?->po_number ?? '',
                    'supplier_name' => $gr->purchaseOrder?->supplier?->name ?? '',
                    'warehouse_id' => $gr->warehouse_id,
                    'warehouse_code' => $gr->warehouse?->code ?? '',
                    'warehouse_name' => $gr->warehouse?->name ?? '',
                    'warehouse_is_active' => (bool) ($gr->warehouse?->is_active ?? false),
                    'received_date' => $gr->received_date?->toDateString(),
                    'supplier_delivery_note' => $gr->supplier_delivery_note,
                    'status' => $gr->status->value,
                    'status_label' => $gr->status->label(),
                    'items_count' => (int) $gr->items_count,
                    'total_quantity' => (int) ($gr->total_quantity ?? 0),
                    'creator_name' => $gr->creator?->name ?? 'System',
                    'created_at' => $gr->created_at?->toIso8601String(),
                    'active_supplier_invoice' => $activeInvoice ? [
                        'id' => $activeInvoice->id,
                        'invoice_number' => $activeInvoice->invoice_number,
                        'status' => $activeInvoice->status->value,
                        'status_label' => $activeInvoice->status->label(),
                    ] : null,
                ];
            });

        return Inertia::render('procurement/goods-receipts/Index', [
            'goodsReceipts' => $goodsReceipts,
            'warehouses' => Warehouse::query()
                ->accessibleBy($user)
                ->orderBy('code')
                ->get(['id', 'code', 'name', 'is_active']),
            'statuses' => array_map(
                static fn (GoodsReceiptStatus $option): array => [
                    'value' => $option->value,
                    'label' => $option->label(),
                ],
                GoodsReceiptStatus::cases(),
            ),
            'filters' => [
                'search' => $search,
                'status' => $status?->value ?? '',
                'billing_status' => $billingStatus,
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

        $requestedPoId = QueryFilter::positiveBigint(QueryFilter::string($request, 'purchase_order_id'));

        if ($requestedPoId !== null) {
            $requestedPo = PurchaseOrder::query()->select(['id', 'warehouse_id'])->find($requestedPoId);

            if ($requestedPo !== null && ! $user->canAccessWarehouse((int) $requestedPo->warehouse_id)) {
                abort(403);
            }
        }

        $receivableOrders = PurchaseOrder::query()
            ->visibleTo($user)
            ->whereIn('status', [
                PurchaseOrderStatus::Approved->value,
                PurchaseOrderStatus::PartiallyReceived->value,
            ])
            ->with([
                'supplier:id,code,name,is_active',
                'warehouse:id,code,name,is_active',
                'items.product:id,sku,name,uom_id,is_active',
                'items.product.uom:id,code',
            ])
            ->orderByDesc('id')
            ->get()
            ->map(function (PurchaseOrder $po): array {
                $openItems = $po->items
                    ->filter(static fn (PurchaseOrderItem $item): bool => (int) $item->remaining_qty > 0)
                    ->map(static fn (PurchaseOrderItem $item): array => [
                        'purchase_order_item_id' => $item->id,
                        'product_id' => $item->product_id,
                        'sku' => $item->product?->sku ?? '',
                        'product_name' => $item->product?->name ?? '',
                        'product_is_active' => (bool) ($item->product?->is_active ?? false),
                        'uom_code' => $item->product?->uom?->code ?? '',
                        'ordered_qty' => (int) $item->ordered_qty,
                        'received_qty' => (int) $item->received_qty,
                        'remaining_qty' => (int) $item->remaining_qty,
                        'unit_price' => bcadd((string) $item->unit_price, '0', 2),
                    ])
                    ->values()
                    ->all();

                return [
                    'id' => $po->id,
                    'po_number' => $po->po_number,
                    'status' => $po->status->value,
                    'status_label' => $po->status->label(),
                    'supplier_name' => $po->supplier?->name ?? '',
                    'supplier_code' => $po->supplier?->code ?? '',
                    'supplier_is_active' => (bool) ($po->supplier?->is_active ?? false),
                    'warehouse_id' => $po->warehouse_id,
                    'warehouse_code' => $po->warehouse?->code ?? '',
                    'warehouse_name' => $po->warehouse?->name ?? '',
                    'order_date' => $po->order_date?->toDateString(),
                    'items' => $openItems,
                ];
            })
            ->filter(static fn (array $po): bool => $po['items'] !== [])
            ->values();

        $selectedPoId = $requestedPoId !== null && $receivableOrders->contains('id', $requestedPoId)
            ? $requestedPoId
            : null;

        return Inertia::render('procurement/goods-receipts/Create', [
            'purchaseOrders' => $receivableOrders->all(),
            'selectedPurchaseOrderId' => $selectedPoId,
            'defaultReceivedDate' => now()->toDateString(),
        ]);
    }

    public function store(StoreGoodsReceiptRequest $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $gr = $this->goodsReceiptService->createDraft($user, $request->validated());

        return redirect()
            ->route('procurement.goods-receipts.show', $gr)
            ->with('success', "Goods receipt draft {$gr->receipt_number} created.");
    }

    public function show(Request $request, GoodsReceipt $goodsReceipt): Response
    {
        /** @var User $user */
        $user = $request->user();

        if (! $goodsReceipt->isVisibleTo($user)) {
            abort(403);
        }

        $goodsReceipt->load([
            'purchaseOrder:id,po_number,supplier_id,warehouse_id,status,tax_rate',
            'purchaseOrder.supplier:id,code,name,is_active',
            'warehouse:id,code,name,is_active',
            'items.product:id,sku,name,uom_id,is_active',
            'items.product.uom:id,code',
            'items.purchaseOrderItem:id,ordered_qty,received_qty,unit_price',
            'creator:id,name',
            'poster:id,name',
            'canceller:id,name',
            'supplierInvoices' => static fn ($q) => $q
                ->wherePivot('is_active_claim', true)
                ->select('supplier_invoices.id', 'supplier_invoices.invoice_number', 'supplier_invoices.status'),
        ]);

        $activeInvoice = $goodsReceipt->supplierInvoices->first();

        $totalQuantity = 0;
        $totalDppValue = '0.00';

        $items = $goodsReceipt->items->map(function (GoodsReceiptItem $item) use (&$totalQuantity, &$totalDppValue): array {
            $qty = (int) $item->quantity;
            $unitCost = bcadd((string) $item->unit_cost, '0', 2);
            $lineTotal = bcmul((string) $qty, $unitCost, 2);

            $totalQuantity += $qty;
            $totalDppValue = bcadd($totalDppValue, $lineTotal, 2);

            return [
                'id' => $item->id,
                'purchase_order_item_id' => $item->purchase_order_item_id,
                'product_id' => $item->product_id,
                'sku' => $item->product?->sku ?? '',
                'product_name' => $item->product?->name ?? '',
                'product_is_active' => (bool) ($item->product?->is_active ?? false),
                'uom_code' => $item->product?->uom?->code ?? '',
                'po_ordered_qty' => (int) ($item->purchaseOrderItem?->ordered_qty ?? 0),
                'po_received_qty' => (int) ($item->purchaseOrderItem?->received_qty ?? 0),
                'quantity' => $qty,
                'unit_cost' => $unitCost,
                'line_total' => $lineTotal,
                'notes' => $item->notes,
            ];
        })->values()->all();

        return Inertia::render('procurement/goods-receipts/Show', [
            'goodsReceipt' => [
                'id' => $goodsReceipt->id,
                'receipt_number' => $goodsReceipt->receipt_number,
                'status' => $goodsReceipt->status->value,
                'status_label' => $goodsReceipt->status->label(),
                'received_date' => $goodsReceipt->received_date?->toDateString(),
                'supplier_delivery_note' => $goodsReceipt->supplier_delivery_note,
                'notes' => $goodsReceipt->notes,
                'purchase_order' => $goodsReceipt->purchaseOrder ? [
                    'id' => $goodsReceipt->purchaseOrder->id,
                    'po_number' => $goodsReceipt->purchaseOrder->po_number,
                    'status' => $goodsReceipt->purchaseOrder->status->value,
                    'status_label' => $goodsReceipt->purchaseOrder->status->label(),
                    'supplier' => $goodsReceipt->purchaseOrder->supplier,
                ] : null,
                'warehouse' => $goodsReceipt->warehouse,
                'created_by' => $goodsReceipt->creator?->name ?? 'System',
                'created_at' => $goodsReceipt->created_at?->toIso8601String(),
                'posted_by' => $goodsReceipt->poster?->name,
                'posted_at' => $goodsReceipt->posted_at?->toIso8601String(),
                'cancelled_by' => $goodsReceipt->canceller?->name,
                'cancelled_at' => $goodsReceipt->cancelled_at?->toIso8601String(),
                'cancellation_reason' => $goodsReceipt->cancellation_reason,
                'summary' => [
                    'items_count' => count($items),
                    'total_quantity' => $totalQuantity,
                    'total_dpp_value' => $totalDppValue,
                ],
                'active_supplier_invoice' => $activeInvoice ? [
                    'id' => $activeInvoice->id,
                    'invoice_number' => $activeInvoice->invoice_number,
                    'status' => $activeInvoice->status->value,
                    'status_label' => $activeInvoice->status->label(),
                ] : null,
                'items' => $items,
            ],
        ]);
    }

    public function edit(Request $request, GoodsReceipt $goodsReceipt): Response|RedirectResponse|JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        if (! $goodsReceipt->isVisibleTo($user)) {
            abort(403);
        }

        if ($goodsReceipt->status !== GoodsReceiptStatus::Draft) {
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => 'Only draft goods receipts can be edited.',
                ], 422);
            }

            return redirect()
                ->route('procurement.goods-receipts.show', $goodsReceipt)
                ->with('error', 'Only draft goods receipts can be edited.');
        }

        $goodsReceipt->load([
            'purchaseOrder.supplier:id,code,name,is_active',
            'purchaseOrder.items.product:id,sku,name,uom_id,is_active',
            'purchaseOrder.items.product.uom:id,code',
            'warehouse:id,code,name,is_active',
            'items:id,goods_receipt_id,purchase_order_item_id,quantity,unit_cost,notes',
        ]);

        $existingByPoItem = $goodsReceipt->items->keyBy('purchase_order_item_id');

        $poLines = $goodsReceipt->purchaseOrder?->items
            ->map(function (PurchaseOrderItem $item) use ($existingByPoItem): array {
                $existing = $existingByPoItem->get($item->id);

                return [
                    'purchase_order_item_id' => $item->id,
                    'product_id' => $item->product_id,
                    'sku' => $item->product?->sku ?? '',
                    'product_name' => $item->product?->name ?? '',
                    'product_is_active' => (bool) ($item->product?->is_active ?? false),
                    'uom_code' => $item->product?->uom?->code ?? '',
                    'ordered_qty' => (int) $item->ordered_qty,
                    'received_qty' => (int) $item->received_qty,
                    'remaining_qty' => (int) $item->remaining_qty,
                    'unit_price' => bcadd((string) $item->unit_price, '0', 2),
                    'selected' => $existing !== null,
                    'quantity' => $existing !== null ? (int) $existing->quantity : '',
                    'notes' => $existing?->notes ?? '',
                ];
            })
            ->filter(static fn (array $line): bool => $line['remaining_qty'] > 0 || $line['selected'])
            ->values()
            ->all() ?? [];

        return Inertia::render('procurement/goods-receipts/Edit', [
            'goodsReceipt' => [
                'id' => $goodsReceipt->id,
                'receipt_number' => $goodsReceipt->receipt_number,
                'po_number' => $goodsReceipt->purchaseOrder?->po_number ?? '',
                'supplier_name' => $goodsReceipt->purchaseOrder?->supplier?->name ?? '',
                'warehouse_code' => $goodsReceipt->warehouse?->code ?? '',
                'warehouse_name' => $goodsReceipt->warehouse?->name ?? '',
                'received_date' => $goodsReceipt->received_date?->toDateString() ?? now()->toDateString(),
                'supplier_delivery_note' => $goodsReceipt->supplier_delivery_note ?? '',
                'notes' => $goodsReceipt->notes ?? '',
                'lines' => $poLines,
            ],
        ]);
    }

    public function update(UpdateGoodsReceiptRequest $request, GoodsReceipt $goodsReceipt): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $gr = $this->goodsReceiptService->updateDraft($user, $goodsReceipt, $request->validated());

        return redirect()
            ->route('procurement.goods-receipts.show', $gr)
            ->with('success', "Goods receipt draft {$gr->receipt_number} updated.");
    }

    public function cancel(Request $request, GoodsReceipt $goodsReceipt): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        if (! $goodsReceipt->isVisibleTo($user)) {
            abort(403);
        }

        $rawReason = $request->input('cancellation_reason');
        if (is_string($rawReason)) {
            $request->merge(['cancellation_reason' => trim($rawReason)]);
        }

        $validated = $request->validate([
            'cancellation_reason' => ['nullable', 'string', 'max:500'],
        ]);

        $gr = $this->goodsReceiptService->cancelDraft($user, $goodsReceipt, $validated['cancellation_reason'] ?? null);

        return redirect()
            ->route('procurement.goods-receipts.show', $gr)
            ->with('success', "Goods receipt draft {$gr->receipt_number} cancelled.");
    }

    public function post(Request $request, GoodsReceipt $goodsReceipt): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        if (! $goodsReceipt->isVisibleTo($user)) {
            abort(403);
        }

        $gr = $this->goodsReceiptService->post($user, $goodsReceipt);

        return redirect()
            ->route('procurement.goods-receipts.show', $gr)
            ->with('success', "Goods receipt {$gr->receipt_number} posted to inventory ledger.");
    }

    public function cancelPosted(CancelPostedGoodsReceiptRequest $request, GoodsReceipt $goodsReceipt): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $gr = $this->goodsReceiptService->cancelPosted($user, $goodsReceipt, (string) $request->validated('cancellation_reason'));

        return redirect()
            ->route('procurement.goods-receipts.show', $gr)
            ->with('success', "Posted goods receipt {$gr->receipt_number} cancelled and stock reversed.");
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
            throw ValidationException::withMessages($errors)->redirectTo(route('procurement.goods-receipts.index'));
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
