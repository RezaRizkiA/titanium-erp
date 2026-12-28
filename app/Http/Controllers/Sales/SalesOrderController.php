<?php

namespace App\Http\Controllers\Sales;

use App\Enums\DeliveryOrderStatus;
use App\Enums\SalesOrderStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Sales\ApproveCreditSalesOrderRequest;
use App\Http\Requests\Sales\CancelSalesOrderRequest;
use App\Http\Requests\Sales\CloseSalesOrderRequest;
use App\Http\Requests\Sales\RejectCreditSalesOrderRequest;
use App\Http\Requests\Sales\StoreSalesOrderRequest;
use App\Http\Requests\Sales\UpdateSalesOrderRequest;
use App\Models\Customer;
use App\Models\DeliveryOrder;
use App\Models\InventoryStock;
use App\Models\Product;
use App\Models\SalesInvoice;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Sales\CustomerCreditService;
use App\Services\Sales\SalesOrderService;
use App\Support\QueryFilter;
use DateTimeImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class SalesOrderController extends Controller
{
    public function __construct(
        private readonly SalesOrderService $salesOrderService,
        private readonly CustomerCreditService $creditService,
    ) {}

    public function index(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();

        $search = QueryFilter::string($request, 'search');
        $rawStatus = QueryFilter::string($request, 'status');
        $isReadyToDeliverAlias = $rawStatus === 'ready_to_deliver';
        $status = $isReadyToDeliverAlias ? null : SalesOrderStatus::tryFrom($rawStatus);
        $selectedCustomerId = QueryFilter::positiveBigint(QueryFilter::string($request, 'customer_id'));
        $selectedWarehouseId = QueryFilter::positiveBigint(QueryFilter::string($request, 'warehouse_id'));

        if ($selectedWarehouseId !== null && ! $user->canAccessWarehouse($selectedWarehouseId)) {
            abort(403);
        }

        [$dateFrom, $dateTo] = $this->validateDateRange($request);

        $query = SalesOrder::query()
            ->visibleTo($user)
            ->with([
                'customer:id,code,name,is_active',
                'warehouse:id,code,name,is_active',
                'creator:id,name',
            ])
            ->withCount('items');

        if ($search !== '') {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_strtolower($search));
            $needle = "%{$escaped}%";

            $query->where(function ($subQuery) use ($needle): void {
                $subQuery->whereRaw("LOWER(sales_orders.so_number) LIKE ? ESCAPE '\\'", [$needle])
                    ->orWhereRaw("LOWER(COALESCE(sales_orders.customer_po_number, '')) LIKE ? ESCAPE '\\'", [$needle])
                    ->orWhereHas('customer', function ($customerQuery) use ($needle): void {
                        $customerQuery->whereRaw("LOWER(customers.name) LIKE ? ESCAPE '\\'", [$needle]);
                    });
            });
        }

        if ($isReadyToDeliverAlias) {
            $query->whereIn('sales_orders.status', SalesOrderStatus::readyToDeliverValues());
        } elseif ($status !== null) {
            $query->where('sales_orders.status', $status->value);
        }

        if ($selectedCustomerId !== null) {
            $query->where('sales_orders.customer_id', $selectedCustomerId);
        }

        if ($selectedWarehouseId !== null) {
            $query->where('sales_orders.warehouse_id', $selectedWarehouseId);
        }

        if ($dateFrom !== '') {
            $query->where('sales_orders.order_date', '>=', $dateFrom);
        }

        if ($dateTo !== '') {
            $query->where('sales_orders.order_date', '<=', $dateTo);
        }

        $salesOrders = $query
            ->orderByDesc('sales_orders.id')
            ->paginate(15)
            ->withQueryString()
            ->through(fn (SalesOrder $so): array => [
                'id' => $so->id,
                'so_number' => $so->so_number,
                'customer_po_number' => $so->customer_po_number,
                'customer_id' => $so->customer_id,
                'customer_code' => $so->customer?->code ?? '',
                'customer_name' => $so->customer?->name ?? '',
                'customer_is_active' => (bool) ($so->customer?->is_active ?? false),
                'warehouse_id' => $so->warehouse_id,
                'warehouse_code' => $so->warehouse?->code ?? '',
                'warehouse_name' => $so->warehouse?->name ?? '',
                'warehouse_is_active' => (bool) ($so->warehouse?->is_active ?? false),
                'order_date' => $so->order_date?->toDateString(),
                'expected_delivery_date' => $so->expected_delivery_date?->toDateString(),
                'payment_terms_days' => (int) $so->payment_terms_days,
                'grand_total' => bcadd((string) $so->grand_total, '0', 2),
                'status' => $so->status->value,
                'status_label' => $so->status->label(),
                'items_count' => (int) $so->items_count,
                'creator_name' => $so->creator?->name ?? 'System',
                'created_at' => $so->created_at?->toIso8601String(),
            ]);

        return Inertia::render('sales/sales-orders/Index', [
            'salesOrders' => $salesOrders,
            'warehouses' => Warehouse::query()
                ->accessibleBy($user)
                ->orderBy('code')
                ->get(['id', 'code', 'name', 'is_active']),
            'customers' => Customer::query()
                ->orderBy('name')
                ->get(['id', 'code', 'name', 'is_active']),
            'statuses' => $this->statusOptions(),
            'filters' => [
                'search' => $search,
                'status' => $isReadyToDeliverAlias ? 'ready_to_deliver' : ($status?->value ?? ''),
                'customer_id' => $selectedCustomerId !== null ? (string) $selectedCustomerId : '',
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

        return Inertia::render('sales/sales-orders/Create', [
            ...$this->formOptions($user),
            'defaultOrderDate' => now()->toDateString(),
            'defaultTaxRate' => '11.00',
        ]);
    }

    public function store(StoreSalesOrderRequest $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $so = $this->salesOrderService->createDraft($user, $request->validated());

        return redirect()
            ->route('sales.sales-orders.show', $so)
            ->with('success', "Sales order draft {$so->so_number} created.");
    }

    public function show(Request $request, SalesOrder $salesOrder): Response
    {
        /** @var User $user */
        $user = $request->user();

        if (! $salesOrder->isVisibleTo($user)) {
            abort(403);
        }

        $salesOrder->load([
            'customer:id,code,name,contact_person,phone,email,payment_terms_days,credit_limit,is_active',
            'warehouse:id,code,name,is_active',
            'items.product:id,sku,name,uom_id,purchase_price,selling_price,is_active',
            'items.product.uom:id,code',
            'creator:id,name',
            'submitter:id,name',
            'confirmer:id,name',
            'creditApprover:id,name',
            'rejecter:id,name',
            'closer:id,name',
            'canceller:id,name',
            'deliveryOrders' => static fn ($query) => $query
                ->with([
                    'creator:id,name',
                    'poster:id,name',
                    'salesInvoices' => static fn ($q) => $q
                        ->wherePivot('is_active_claim', true)
                        ->select(['sales_invoices.id', 'sales_invoices.invoice_number', 'sales_invoices.status']),
                ])
                ->withCount('items')
                ->withSum('items as total_quantity', 'quantity')
                ->orderByDesc('id'),
            'salesInvoices' => static fn ($query) => $query
                ->with(['creator:id,name', 'poster:id,name'])
                ->withCount('deliveryOrders as linked_do_count')
                ->orderByDesc('id'),
        ]);

        $productIds = $salesOrder->items->pluck('product_id')->unique()->values()->all();
        $stocksByProduct = $productIds === []
            ? []
            : InventoryStock::query()
                ->where('warehouse_id', $salesOrder->warehouse_id)
                ->whereIn('product_id', $productIds)
                ->pluck('qty_on_hand', 'product_id')
                ->map(static fn (mixed $qty): int => (int) $qty)
                ->all();

        $totalOrderedQty = 0;
        $totalDeliveredQty = 0;

        $items = $salesOrder->items->map(function (SalesOrderItem $item) use (&$totalOrderedQty, &$totalDeliveredQty, $stocksByProduct): array {
            $orderedQty = (int) $item->ordered_qty;
            $deliveredQty = (int) $item->delivered_qty;
            $remainingQty = (int) $item->remaining_qty;
            $qtyOnHand = (int) ($stocksByProduct[$item->product_id] ?? 0);
            $unitPrice = bcadd((string) $item->unit_price, '0', 2);
            $purchasePrice = bcadd((string) ($item->product?->purchase_price ?? '0'), '0', 2);

            $totalOrderedQty += $orderedQty;
            $totalDeliveredQty += $deliveredQty;

            return [
                'id' => $item->id,
                'product_id' => $item->product_id,
                'sku' => $item->product?->sku ?? '',
                'product_name' => $item->product?->name ?? '',
                'product_is_active' => (bool) ($item->product?->is_active ?? false),
                'uom_code' => $item->product?->uom?->code ?? '',
                'ordered_qty' => $orderedQty,
                'delivered_qty' => $deliveredQty,
                'remaining_qty' => $remainingQty,
                'qty_on_hand' => $qtyOnHand,
                'is_stock_short' => $orderedQty > $qtyOnHand,
                'unit_price' => $unitPrice,
                'purchase_price' => $purchasePrice,
                'is_below_purchase_price' => bccomp($unitPrice, $purchasePrice, 2) < 0,
                'line_total' => bcadd((string) $item->line_total, '0', 2),
                'notes' => $item->notes,
            ];
        })->values()->all();

        $isPreConfirm = in_array($salesOrder->status, [
            SalesOrderStatus::Draft,
            SalesOrderStatus::PendingCreditApproval,
        ], true);

        $creditSummary = $salesOrder->customer !== null
            ? $this->creditService->evaluate(
                $salesOrder->customer,
                $isPreConfirm ? (string) $salesOrder->grand_total : '0.00',
                $isPreConfirm ? $salesOrder->id : null,
            )
            : null;

        $hasUnbilledPostedDos = $salesOrder->deliveryOrders->contains(
            static fn (DeliveryOrder $do): bool => $do->status === DeliveryOrderStatus::Posted && $do->salesInvoices->isEmpty(),
        );

        return Inertia::render('sales/sales-orders/Show', [
            'salesOrder' => [
                'id' => $salesOrder->id,
                'so_number' => $salesOrder->so_number,
                'customer_po_number' => $salesOrder->customer_po_number,
                'status' => $salesOrder->status->value,
                'status_label' => $salesOrder->status->label(),
                'order_date' => $salesOrder->order_date?->toDateString(),
                'expected_delivery_date' => $salesOrder->expected_delivery_date?->toDateString(),
                'payment_terms_days' => (int) $salesOrder->payment_terms_days,
                'tax_rate' => bcadd((string) $salesOrder->tax_rate, '0', 2),
                'subtotal' => bcadd((string) $salesOrder->subtotal, '0', 2),
                'tax_amount' => bcadd((string) $salesOrder->tax_amount, '0', 2),
                'grand_total' => bcadd((string) $salesOrder->grand_total, '0', 2),
                'credit_check_triggers' => $salesOrder->credit_check_triggers ?? [],
                'credit_limit_snapshot' => $salesOrder->credit_limit_snapshot !== null
                    ? bcadd((string) $salesOrder->credit_limit_snapshot, '0', 2)
                    : null,
                'credit_exposure_snapshot' => $salesOrder->credit_exposure_snapshot !== null
                    ? bcadd((string) $salesOrder->credit_exposure_snapshot, '0', 2)
                    : null,
                'notes' => $salesOrder->notes,
                'customer' => $salesOrder->customer !== null ? [
                    'id' => $salesOrder->customer->id,
                    'code' => $salesOrder->customer->code,
                    'name' => $salesOrder->customer->name,
                    'contact_person' => $salesOrder->customer->contact_person,
                    'phone' => $salesOrder->customer->phone,
                    'email' => $salesOrder->customer->email,
                    'payment_terms_days' => (int) $salesOrder->customer->payment_terms_days,
                    'credit_limit' => bcadd((string) $salesOrder->customer->credit_limit, '0', 2),
                    'is_active' => (bool) $salesOrder->customer->is_active,
                ] : null,
                'warehouse' => $salesOrder->warehouse,
                'created_by' => $salesOrder->creator?->name ?? 'System',
                'created_at' => $salesOrder->created_at?->toIso8601String(),
                'submitted_by' => $salesOrder->submitter?->name,
                'submitted_at' => $salesOrder->submitted_at?->toIso8601String(),
                'confirmed_by' => $salesOrder->confirmer?->name,
                'confirmed_at' => $salesOrder->confirmed_at?->toIso8601String(),
                'credit_approved_by' => $salesOrder->creditApprover?->name,
                'credit_approved_at' => $salesOrder->credit_approved_at?->toIso8601String(),
                'credit_override_reason' => $salesOrder->credit_override_reason,
                'rejected_by' => $salesOrder->rejecter?->name,
                'rejected_at' => $salesOrder->rejected_at?->toIso8601String(),
                'rejection_reason' => $salesOrder->rejection_reason,
                'closed_by' => $salesOrder->closer?->name,
                'closed_at' => $salesOrder->closed_at?->toIso8601String(),
                'close_reason' => $salesOrder->close_reason,
                'cancelled_by' => $salesOrder->canceller?->name,
                'cancelled_at' => $salesOrder->cancelled_at?->toIso8601String(),
                'cancellation_reason' => $salesOrder->cancellation_reason,
                'summary' => [
                    'items_count' => count($items),
                    'total_ordered_qty' => $totalOrderedQty,
                    'total_delivered_qty' => $totalDeliveredQty,
                    'total_remaining_qty' => $totalOrderedQty - $totalDeliveredQty,
                ],
                'items' => $items,
                'has_unbilled_posted_dos' => $hasUnbilledPostedDos,
                'delivery_orders' => $salesOrder->deliveryOrders->map(static function (DeliveryOrder $do): array {
                    $activeInvoice = $do->salesInvoices->first();

                    return [
                        'id' => $do->id,
                        'delivery_number' => $do->delivery_number,
                        'delivery_date' => $do->delivery_date?->toDateString(),
                        'recipient_name' => $do->recipient_name,
                        'vehicle_number' => $do->vehicle_number,
                        'status' => $do->status->value,
                        'status_label' => $do->status->label(),
                        'items_count' => (int) $do->items_count,
                        'total_quantity' => (int) ($do->total_quantity ?? 0),
                        'creator_name' => $do->creator?->name ?? 'System',
                        'posted_by' => $do->poster?->name,
                        'posted_at' => $do->posted_at?->toIso8601String(),
                        'active_invoice' => $activeInvoice !== null ? [
                            'id' => $activeInvoice->id,
                            'invoice_number' => $activeInvoice->invoice_number,
                            'status' => $activeInvoice->status->value,
                            'status_label' => $activeInvoice->status->label(),
                        ] : null,
                    ];
                })->values()->all(),
                'sales_invoices' => $salesOrder->salesInvoices->map(static fn (SalesInvoice $invoice): array => [
                    'id' => $invoice->id,
                    'invoice_number' => $invoice->invoice_number,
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
                    'posted_by' => $invoice->poster?->name,
                    'posted_at' => $invoice->posted_at?->toIso8601String(),
                ])->values()->all(),
            ],
            'creditSummary' => $creditSummary,
        ]);
    }

    public function edit(Request $request, SalesOrder $salesOrder): Response|RedirectResponse|JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        if (! $user->canAccessWarehouse((int) $salesOrder->warehouse_id)) {
            abort(403);
        }

        if ($salesOrder->status !== SalesOrderStatus::Draft) {
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => 'Only draft sales orders can be edited.',
                ], 422);
            }

            return redirect()
                ->route('sales.sales-orders.show', $salesOrder)
                ->with('error', 'Only draft sales orders can be edited.');
        }

        $salesOrder->load('items:id,sales_order_id,product_id,ordered_qty,unit_price,notes');

        return Inertia::render('sales/sales-orders/Edit', [
            ...$this->formOptions($user, $salesOrder),
            'salesOrder' => [
                'id' => $salesOrder->id,
                'so_number' => $salesOrder->so_number,
                'customer_id' => $salesOrder->customer_id,
                'warehouse_id' => $salesOrder->warehouse_id,
                'customer_po_number' => $salesOrder->customer_po_number ?? '',
                'order_date' => $salesOrder->order_date?->toDateString() ?? now()->toDateString(),
                'expected_delivery_date' => $salesOrder->expected_delivery_date?->toDateString() ?? '',
                'payment_terms_days' => (int) $salesOrder->payment_terms_days,
                'tax_rate' => bcadd((string) $salesOrder->tax_rate, '0', 2),
                'notes' => $salesOrder->notes ?? '',
                'items' => $salesOrder->items->map(static fn (SalesOrderItem $item): array => [
                    'product_id' => $item->product_id,
                    'ordered_qty' => (int) $item->ordered_qty,
                    'unit_price' => bcadd((string) $item->unit_price, '0', 2),
                    'notes' => $item->notes ?? '',
                ])->values()->all(),
            ],
        ]);
    }

    public function update(UpdateSalesOrderRequest $request, SalesOrder $salesOrder): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $so = $this->salesOrderService->updateDraft($user, $salesOrder, $request->validated());

        return redirect()
            ->route('sales.sales-orders.show', $so)
            ->with('success', "Sales order draft {$so->so_number} updated.");
    }

    public function confirm(Request $request, SalesOrder $salesOrder): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $so = $this->salesOrderService->confirm($user, $salesOrder);

        $message = $so->status === SalesOrderStatus::Confirmed
            ? "Sales order {$so->so_number} confirmed."
            : "Sales order {$so->so_number} escalated for credit approval.";

        return redirect()
            ->route('sales.sales-orders.show', $so)
            ->with('success', $message);
    }

    public function cancelDraft(Request $request, SalesOrder $salesOrder): RedirectResponse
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

        $so = $this->salesOrderService->cancelDraft($user, $salesOrder, $validated['cancellation_reason'] ?? null);

        return redirect()
            ->route('sales.sales-orders.show', $so)
            ->with('success', "Sales order draft {$so->so_number} cancelled.");
    }

    public function approveCredit(ApproveCreditSalesOrderRequest $request, SalesOrder $salesOrder): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $so = $this->salesOrderService->approveCreditOverride(
            $user,
            $salesOrder,
            (string) $request->validated('credit_override_reason'),
        );

        return redirect()
            ->route('sales.sales-orders.show', $so)
            ->with('success', "Credit override approved for sales order {$so->so_number}.");
    }

    public function rejectCredit(RejectCreditSalesOrderRequest $request, SalesOrder $salesOrder): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $so = $this->salesOrderService->rejectCredit(
            $user,
            $salesOrder,
            (string) $request->validated('rejection_reason'),
        );

        return redirect()
            ->route('sales.sales-orders.show', $so)
            ->with('success', "Sales order {$so->so_number} credit approval rejected.");
    }

    public function cancel(CancelSalesOrderRequest $request, SalesOrder $salesOrder): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $so = $this->salesOrderService->cancel(
            $user,
            $salesOrder,
            (string) $request->validated('cancellation_reason'),
        );

        return redirect()
            ->route('sales.sales-orders.show', $so)
            ->with('success', "Sales order {$so->so_number} cancelled.");
    }

    public function close(CloseSalesOrderRequest $request, SalesOrder $salesOrder): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $so = $this->salesOrderService->closeShort(
            $user,
            $salesOrder,
            (string) $request->validated('close_reason'),
        );

        return redirect()
            ->route('sales.sales-orders.show', $so)
            ->with('success', "Sales order {$so->so_number} closed short.");
    }

    /**
     * @return array<string, mixed>
     */
    private function formOptions(User $user, ?SalesOrder $existingSo = null): array
    {
        $selectedCustomerId = $existingSo?->customer_id;
        $selectedWarehouseId = $existingSo?->warehouse_id;
        $selectedProductIds = $existingSo?->items->pluck('product_id')->all() ?? [];

        $customers = Customer::query()
            ->where(function ($query) use ($selectedCustomerId): void {
                $query->where('is_active', true);
                if ($selectedCustomerId !== null) {
                    $query->orWhere('id', $selectedCustomerId);
                }
            })
            ->orderBy('name')
            ->get(['id', 'code', 'name', 'payment_terms_days', 'credit_limit', 'is_active'])
            ->map(static fn (Customer $customer): array => [
                'id' => $customer->id,
                'code' => $customer->code,
                'name' => $customer->name,
                'payment_terms_days' => (int) $customer->payment_terms_days,
                'credit_limit' => bcadd((string) $customer->credit_limit, '0', 2),
                'is_active' => (bool) $customer->is_active,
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
            ->get(['id', 'sku', 'name', 'uom_id', 'purchase_price', 'selling_price', 'is_active'])
            ->map(static fn (Product $product): array => [
                'id' => $product->id,
                'sku' => $product->sku,
                'name' => $product->name,
                'uom_code' => $product->uom?->code ?? '',
                'purchase_price' => bcadd((string) $product->purchase_price, '0', 2),
                'selling_price' => bcadd((string) $product->selling_price, '0', 2),
                'is_active' => (bool) $product->is_active,
            ])
            ->values()
            ->all();

        $warehouseIds = $warehouses->pluck('id')->all();
        $productIds = array_column($products, 'id');

        $stockByWarehouse = [];
        if ($warehouseIds !== [] && $productIds !== []) {
            $stocks = InventoryStock::query()
                ->whereIn('warehouse_id', $warehouseIds)
                ->whereIn('product_id', $productIds)
                ->get(['warehouse_id', 'product_id', 'qty_on_hand']);

            foreach ($stocks as $stock) {
                $stockByWarehouse[(string) $stock->warehouse_id][(string) $stock->product_id] = (int) $stock->qty_on_hand;
            }
        }

        return [
            'customers' => $customers,
            'warehouses' => $warehouses,
            'products' => $products,
            'stockByWarehouse' => $stockByWarehouse,
        ];
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    private function statusOptions(): array
    {
        $options = [
            ['value' => 'ready_to_deliver', 'label' => 'Ready to Deliver'],
        ];

        foreach (SalesOrderStatus::cases() as $status) {
            $options[] = [
                'value' => $status->value,
                'label' => $status->label(),
            ];
        }

        return $options;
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
            throw ValidationException::withMessages($errors)->redirectTo(route('sales.sales-orders.index'));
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
