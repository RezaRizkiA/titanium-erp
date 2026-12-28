<?php

namespace App\Http\Controllers\Sales;

use App\Enums\DeliveryOrderStatus;
use App\Enums\SalesOrderStatus;
use App\Enums\SystemPermission;
use App\Http\Controllers\Controller;
use App\Http\Requests\Sales\CancelPostedDeliveryOrderRequest;
use App\Http\Requests\Sales\StoreDeliveryOrderRequest;
use App\Http\Requests\Sales\UpdateDeliveryOrderRequest;
use App\Models\DeliveryOrder;
use App\Models\DeliveryOrderItem;
use App\Models\InventoryStock;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Sales\DeliveryOrderService;
use App\Support\QueryFilter;
use DateTimeImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class DeliveryOrderController extends Controller
{
    public function __construct(
        private readonly DeliveryOrderService $deliveryOrderService,
    ) {}

    public function index(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();

        $search = QueryFilter::string($request, 'search');
        $rawStatus = QueryFilter::string($request, 'status');
        $status = DeliveryOrderStatus::tryFrom($rawStatus);
        $rawBillingStatus = QueryFilter::string($request, 'billing_status');
        $billingStatus = in_array($rawBillingStatus, ['unbilled', 'billed'], true) ? $rawBillingStatus : '';
        $selectedWarehouseId = QueryFilter::positiveBigint(QueryFilter::string($request, 'warehouse_id'));

        if ($selectedWarehouseId !== null && ! $user->canAccessWarehouse($selectedWarehouseId)) {
            abort(403);
        }

        [$dateFrom, $dateTo] = $this->validateDateRange($request);

        $query = DeliveryOrder::query()
            ->visibleTo($user)
            ->with([
                'salesOrder:id,so_number,customer_id,customer_po_number,status',
                'salesOrder.customer:id,code,name,is_active',
                'warehouse:id,code,name,is_active',
                'creator:id,name',
                'salesInvoices' => static fn ($q) => $q
                    ->wherePivot('is_active_claim', true)
                    ->select(['sales_invoices.id', 'sales_invoices.invoice_number', 'sales_invoices.status']),
            ])
            ->withCount('items')
            ->withSum('items as total_quantity', 'quantity');

        if ($search !== '') {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_strtolower($search));
            $needle = "%{$escaped}%";

            $query->where(function ($subQuery) use ($needle): void {
                $subQuery->whereRaw("LOWER(delivery_orders.delivery_number) LIKE ? ESCAPE '\\'", [$needle])
                    ->orWhereRaw("LOWER(COALESCE(delivery_orders.recipient_name, '')) LIKE ? ESCAPE '\\'", [$needle])
                    ->orWhereHas('salesOrder', function ($soQuery) use ($needle): void {
                        $soQuery->whereRaw("LOWER(sales_orders.so_number) LIKE ? ESCAPE '\\'", [$needle])
                            ->orWhereRaw("LOWER(COALESCE(sales_orders.customer_po_number, '')) LIKE ? ESCAPE '\\'", [$needle]);
                    });
            });
        }

        if ($status !== null) {
            $query->where('delivery_orders.status', $status->value);
        }

        if ($billingStatus === 'billed') {
            $query->whereHas('salesInvoices', static fn ($q) => $q->where('sales_invoice_delivery_orders.is_active_claim', true));
        } elseif ($billingStatus === 'unbilled') {
            $query->where('delivery_orders.status', DeliveryOrderStatus::Posted->value)
                ->whereDoesntHave('salesInvoices', static fn ($q) => $q->where('sales_invoice_delivery_orders.is_active_claim', true));
        }

        if ($selectedWarehouseId !== null) {
            $query->where('delivery_orders.warehouse_id', $selectedWarehouseId);
        }

        if ($dateFrom !== '') {
            $query->where('delivery_orders.delivery_date', '>=', $dateFrom);
        }

        if ($dateTo !== '') {
            $query->where('delivery_orders.delivery_date', '<=', $dateTo);
        }

        $deliveryOrders = $query
            ->orderByDesc('delivery_orders.id')
            ->paginate(15)
            ->withQueryString()
            ->through(function (DeliveryOrder $do): array {
                $activeInvoice = $do->salesInvoices->first();
                $rowBillingStatus = $activeInvoice !== null
                    ? 'billed'
                    : ($do->status === DeliveryOrderStatus::Posted ? 'unbilled' : null);

                return [
                    'id' => $do->id,
                    'delivery_number' => $do->delivery_number,
                    'sales_order_id' => $do->sales_order_id,
                    'so_number' => $do->salesOrder?->so_number ?? '',
                    'customer_po_number' => $do->salesOrder?->customer_po_number,
                    'customer_name' => $do->salesOrder?->customer?->name ?? '',
                    'warehouse_id' => $do->warehouse_id,
                    'warehouse_code' => $do->warehouse?->code ?? '',
                    'warehouse_name' => $do->warehouse?->name ?? '',
                    'warehouse_is_active' => (bool) ($do->warehouse?->is_active ?? false),
                    'delivery_date' => $do->delivery_date?->toDateString(),
                    'recipient_name' => $do->recipient_name,
                    'vehicle_number' => $do->vehicle_number,
                    'status' => $do->status->value,
                    'status_label' => $do->status->label(),
                    'billing_status' => $rowBillingStatus,
                    'active_invoice' => $activeInvoice !== null ? [
                        'id' => $activeInvoice->id,
                        'invoice_number' => $activeInvoice->invoice_number,
                        'status' => $activeInvoice->status->value,
                        'status_label' => $activeInvoice->status->label(),
                    ] : null,
                    'items_count' => (int) $do->items_count,
                    'total_quantity' => (int) ($do->total_quantity ?? 0),
                    'creator_name' => $do->creator?->name ?? 'System',
                    'created_at' => $do->created_at?->toIso8601String(),
                ];
            });

        return Inertia::render('sales/delivery-orders/Index', [
            'deliveryOrders' => $deliveryOrders,
            'warehouses' => Warehouse::query()
                ->accessibleBy($user)
                ->orderBy('code')
                ->get(['id', 'code', 'name', 'is_active']),
            'statuses' => array_map(
                static fn (DeliveryOrderStatus $option): array => [
                    'value' => $option->value,
                    'label' => $option->label(),
                ],
                DeliveryOrderStatus::cases(),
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

        $requestedSoId = QueryFilter::positiveBigint(QueryFilter::string($request, 'sales_order_id'));

        if ($requestedSoId !== null) {
            $requestedSo = SalesOrder::query()->select(['id', 'warehouse_id'])->find($requestedSoId);

            if ($requestedSo !== null && ! $user->canAccessWarehouse((int) $requestedSo->warehouse_id)) {
                abort(403);
            }
        }

        $orders = SalesOrder::query()
            ->visibleTo($user)
            ->whereIn('status', [
                SalesOrderStatus::Confirmed->value,
                SalesOrderStatus::PartiallyDelivered->value,
            ])
            ->with([
                'customer:id,code,name,address,is_active',
                'warehouse:id,code,name,is_active',
                'items.product:id,sku,name,uom_id,is_active',
                'items.product.uom:id,code',
            ])
            ->orderByDesc('id')
            ->get();

        $warehouseIds = $orders->pluck('warehouse_id')->unique()->values()->all();
        $productIds = $orders
            ->flatMap(static fn (SalesOrder $so) => $so->items->pluck('product_id'))
            ->unique()
            ->values()
            ->all();

        $stockByKey = [];
        if ($warehouseIds !== [] && $productIds !== []) {
            $stocks = InventoryStock::query()
                ->whereIn('warehouse_id', $warehouseIds)
                ->whereIn('product_id', $productIds)
                ->get(['warehouse_id', 'product_id', 'qty_on_hand']);

            foreach ($stocks as $stock) {
                $stockByKey["{$stock->warehouse_id}:{$stock->product_id}"] = (int) $stock->qty_on_hand;
            }
        }

        $deliverableOrders = $orders
            ->map(function (SalesOrder $so) use ($stockByKey): array {
                $openItems = $so->items
                    ->filter(static fn (SalesOrderItem $item): bool => (int) $item->remaining_qty > 0)
                    ->map(static fn (SalesOrderItem $item): array => [
                        'sales_order_item_id' => $item->id,
                        'product_id' => $item->product_id,
                        'sku' => $item->product?->sku ?? '',
                        'product_name' => $item->product?->name ?? '',
                        'product_is_active' => (bool) ($item->product?->is_active ?? false),
                        'uom_code' => $item->product?->uom?->code ?? '',
                        'ordered_qty' => (int) $item->ordered_qty,
                        'delivered_qty' => (int) $item->delivered_qty,
                        'remaining_qty' => (int) $item->remaining_qty,
                        'qty_on_hand' => (int) ($stockByKey["{$so->warehouse_id}:{$item->product_id}"] ?? 0),
                    ])
                    ->values()
                    ->all();

                return [
                    'id' => $so->id,
                    'so_number' => $so->so_number,
                    'customer_po_number' => $so->customer_po_number,
                    'status' => $so->status->value,
                    'status_label' => $so->status->label(),
                    'customer_name' => $so->customer?->name ?? '',
                    'customer_code' => $so->customer?->code ?? '',
                    'customer_address' => $so->customer?->address ?? '',
                    'customer_is_active' => (bool) ($so->customer?->is_active ?? false),
                    'warehouse_id' => $so->warehouse_id,
                    'warehouse_code' => $so->warehouse?->code ?? '',
                    'warehouse_name' => $so->warehouse?->name ?? '',
                    'order_date' => $so->order_date?->toDateString(),
                    'items' => $openItems,
                ];
            })
            ->filter(static fn (array $so): bool => $so['items'] !== [])
            ->values();

        $selectedSoId = $requestedSoId !== null && $deliverableOrders->contains('id', $requestedSoId)
            ? $requestedSoId
            : null;

        return Inertia::render('sales/delivery-orders/Create', [
            'salesOrders' => $deliverableOrders->all(),
            'selectedSalesOrderId' => $selectedSoId,
            'defaultDeliveryDate' => now()->toDateString(),
        ]);
    }

    public function store(StoreDeliveryOrderRequest $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $do = $this->deliveryOrderService->createDraft($user, $request->validated());

        return redirect()
            ->route('sales.delivery-orders.show', $do)
            ->with('success', "Delivery order draft {$do->delivery_number} created.");
    }

    public function show(Request $request, DeliveryOrder $deliveryOrder): Response
    {
        /** @var User $user */
        $user = $request->user();

        if (! $deliveryOrder->isVisibleTo($user)) {
            abort(403);
        }

        $canViewMargin = $user->can(SystemPermission::SalesInvoicesViewMargin->value);

        $deliveryOrder->load([
            'salesOrder:id,so_number,customer_id,warehouse_id,customer_po_number,status',
            'salesOrder.customer:id,code,name,is_active',
            'warehouse:id,code,name,is_active',
            'items.product:id,sku,name,uom_id,is_active',
            'items.product.uom:id,code',
            'items.salesOrderItem:id,ordered_qty,delivered_qty',
            'creator:id,name',
            'poster:id,name',
            'canceller:id,name',
            'salesInvoices' => static fn ($q) => $q
                ->wherePivot('is_active_claim', true)
                ->select(['sales_invoices.id', 'sales_invoices.invoice_number', 'sales_invoices.status']),
        ]);

        $activeInvoice = $deliveryOrder->salesInvoices->first();

        $totalQuantity = 0;
        $totalCogs = '0.00';
        $hasAnyCost = false;

        $items = $deliveryOrder->items->map(function (DeliveryOrderItem $item) use ($canViewMargin, &$totalQuantity, &$totalCogs, &$hasAnyCost): array {
            $qty = (int) $item->quantity;
            $totalQuantity += $qty;

            $unitCost = null;
            $lineCogs = null;

            if ($canViewMargin && $item->unit_cost !== null) {
                $unitCost = bcadd((string) $item->unit_cost, '0', 2);
                $lineCogs = bcmul((string) $qty, $unitCost, 2);
                $totalCogs = bcadd($totalCogs, $lineCogs, 2);
                $hasAnyCost = true;
            }

            return [
                'id' => $item->id,
                'sales_order_item_id' => $item->sales_order_item_id,
                'product_id' => $item->product_id,
                'sku' => $item->product?->sku ?? '',
                'product_name' => $item->product?->name ?? '',
                'product_is_active' => (bool) ($item->product?->is_active ?? false),
                'uom_code' => $item->product?->uom?->code ?? '',
                'so_ordered_qty' => (int) ($item->salesOrderItem?->ordered_qty ?? 0),
                'so_delivered_qty' => (int) ($item->salesOrderItem?->delivered_qty ?? 0),
                'quantity' => $qty,
                'unit_cost' => $unitCost,
                'line_cogs' => $lineCogs,
                'notes' => $item->notes,
            ];
        })->values()->all();

        return Inertia::render('sales/delivery-orders/Show', [
            'canViewMargin' => $canViewMargin,
            'deliveryOrder' => [
                'id' => $deliveryOrder->id,
                'delivery_number' => $deliveryOrder->delivery_number,
                'status' => $deliveryOrder->status->value,
                'status_label' => $deliveryOrder->status->label(),
                'delivery_date' => $deliveryOrder->delivery_date?->toDateString(),
                'recipient_name' => $deliveryOrder->recipient_name,
                'shipping_address' => $deliveryOrder->shipping_address,
                'vehicle_number' => $deliveryOrder->vehicle_number,
                'notes' => $deliveryOrder->notes,
                'sales_order' => $deliveryOrder->salesOrder ? [
                    'id' => $deliveryOrder->salesOrder->id,
                    'so_number' => $deliveryOrder->salesOrder->so_number,
                    'customer_po_number' => $deliveryOrder->salesOrder->customer_po_number,
                    'status' => $deliveryOrder->salesOrder->status->value,
                    'status_label' => $deliveryOrder->salesOrder->status->label(),
                    'customer' => $deliveryOrder->salesOrder->customer,
                ] : null,
                'warehouse' => $deliveryOrder->warehouse,
                'created_by' => $deliveryOrder->creator?->name ?? 'System',
                'created_at' => $deliveryOrder->created_at?->toIso8601String(),
                'posted_by' => $deliveryOrder->poster?->name,
                'posted_at' => $deliveryOrder->posted_at?->toIso8601String(),
                'cancelled_by' => $deliveryOrder->canceller?->name,
                'cancelled_at' => $deliveryOrder->cancelled_at?->toIso8601String(),
                'cancellation_reason' => $deliveryOrder->cancellation_reason,
                'active_invoice' => $activeInvoice !== null ? [
                    'id' => $activeInvoice->id,
                    'invoice_number' => $activeInvoice->invoice_number,
                    'status' => $activeInvoice->status->value,
                    'status_label' => $activeInvoice->status->label(),
                ] : null,
                'summary' => [
                    'items_count' => count($items),
                    'total_quantity' => $totalQuantity,
                    'total_cogs' => $canViewMargin && $hasAnyCost ? $totalCogs : null,
                ],
                'items' => $items,
            ],
        ]);
    }

    public function edit(Request $request, DeliveryOrder $deliveryOrder): Response|RedirectResponse|JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        if (! $deliveryOrder->isVisibleTo($user)) {
            abort(403);
        }

        if ($deliveryOrder->status !== DeliveryOrderStatus::Draft) {
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => 'Only draft delivery orders can be edited.',
                ], 422);
            }

            return redirect()
                ->route('sales.delivery-orders.show', $deliveryOrder)
                ->with('error', 'Only draft delivery orders can be edited.');
        }

        $deliveryOrder->load([
            'salesOrder.customer:id,code,name,is_active',
            'salesOrder.items.product:id,sku,name,uom_id,is_active',
            'salesOrder.items.product.uom:id,code',
            'warehouse:id,code,name,is_active',
            'items:id,delivery_order_id,sales_order_item_id,quantity,notes',
        ]);

        $productIds = $deliveryOrder->salesOrder?->items->pluck('product_id')->unique()->values()->all() ?? [];
        $stocksByProduct = $productIds === []
            ? []
            : InventoryStock::query()
                ->where('warehouse_id', $deliveryOrder->warehouse_id)
                ->whereIn('product_id', $productIds)
                ->pluck('qty_on_hand', 'product_id')
                ->map(static fn (mixed $qty): int => (int) $qty)
                ->all();

        $existingBySoItem = $deliveryOrder->items->keyBy('sales_order_item_id');

        $soLines = $deliveryOrder->salesOrder?->items
            ->map(function (SalesOrderItem $item) use ($existingBySoItem, $stocksByProduct): array {
                $existing = $existingBySoItem->get($item->id);

                return [
                    'sales_order_item_id' => $item->id,
                    'product_id' => $item->product_id,
                    'sku' => $item->product?->sku ?? '',
                    'product_name' => $item->product?->name ?? '',
                    'product_is_active' => (bool) ($item->product?->is_active ?? false),
                    'uom_code' => $item->product?->uom?->code ?? '',
                    'ordered_qty' => (int) $item->ordered_qty,
                    'delivered_qty' => (int) $item->delivered_qty,
                    'remaining_qty' => (int) $item->remaining_qty,
                    'qty_on_hand' => (int) ($stocksByProduct[$item->product_id] ?? 0),
                    'selected' => $existing !== null,
                    'quantity' => $existing !== null ? (int) $existing->quantity : '',
                    'notes' => $existing?->notes ?? '',
                ];
            })
            ->filter(static fn (array $line): bool => $line['remaining_qty'] > 0 || $line['selected'])
            ->values()
            ->all() ?? [];

        return Inertia::render('sales/delivery-orders/Edit', [
            'deliveryOrder' => [
                'id' => $deliveryOrder->id,
                'delivery_number' => $deliveryOrder->delivery_number,
                'so_number' => $deliveryOrder->salesOrder?->so_number ?? '',
                'customer_po_number' => $deliveryOrder->salesOrder?->customer_po_number ?? '',
                'customer_name' => $deliveryOrder->salesOrder?->customer?->name ?? '',
                'warehouse_code' => $deliveryOrder->warehouse?->code ?? '',
                'warehouse_name' => $deliveryOrder->warehouse?->name ?? '',
                'delivery_date' => $deliveryOrder->delivery_date?->toDateString() ?? now()->toDateString(),
                'recipient_name' => $deliveryOrder->recipient_name ?? '',
                'shipping_address' => $deliveryOrder->shipping_address ?? '',
                'vehicle_number' => $deliveryOrder->vehicle_number ?? '',
                'notes' => $deliveryOrder->notes ?? '',
                'lines' => $soLines,
            ],
        ]);
    }

    public function update(UpdateDeliveryOrderRequest $request, DeliveryOrder $deliveryOrder): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $do = $this->deliveryOrderService->updateDraft($user, $deliveryOrder, $request->validated());

        return redirect()
            ->route('sales.delivery-orders.show', $do)
            ->with('success', "Delivery order draft {$do->delivery_number} updated.");
    }

    public function cancel(Request $request, DeliveryOrder $deliveryOrder): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        if (! $deliveryOrder->isVisibleTo($user)) {
            abort(403);
        }

        $rawReason = $request->input('cancellation_reason');
        if (is_string($rawReason)) {
            $request->merge(['cancellation_reason' => trim($rawReason)]);
        }

        $validated = $request->validate([
            'cancellation_reason' => ['nullable', 'string', 'max:500'],
        ]);

        $do = $this->deliveryOrderService->cancelDraft($user, $deliveryOrder, $validated['cancellation_reason'] ?? null);

        return redirect()
            ->route('sales.delivery-orders.show', $do)
            ->with('success', "Delivery order draft {$do->delivery_number} cancelled.");
    }

    public function post(Request $request, DeliveryOrder $deliveryOrder): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        if (! $deliveryOrder->isVisibleTo($user)) {
            abort(403);
        }

        $do = $this->deliveryOrderService->post($user, $deliveryOrder);

        return redirect()
            ->route('sales.delivery-orders.show', $do)
            ->with('success', "Delivery order {$do->delivery_number} posted to inventory ledger.");
    }

    public function cancelPosted(CancelPostedDeliveryOrderRequest $request, DeliveryOrder $deliveryOrder): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $do = $this->deliveryOrderService->cancelPosted($user, $deliveryOrder, (string) $request->validated('cancellation_reason'));

        return redirect()
            ->route('sales.delivery-orders.show', $do)
            ->with('success', "Posted delivery order {$do->delivery_number} cancelled and stock restored.");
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
            throw ValidationException::withMessages($errors)->redirectTo(route('sales.delivery-orders.index'));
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
