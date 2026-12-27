<?php

namespace App\Http\Controllers\Inventory;

use App\Enums\StockMovementType;
use App\Enums\StockOpnameStatus;
use App\Enums\StockOpnameType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Inventory\RejectStockOpnameRequest;
use App\Http\Requests\Inventory\StoreStockOpnameRequest;
use App\Http\Requests\Inventory\UpdateStockOpnameRequest;
use App\Models\InventoryStock;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\StockOpname;
use App\Models\StockOpnameItem;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Inventory\DocumentNumberGenerator;
use App\Services\Inventory\StockLedgerEntryData;
use App\Services\Inventory\StockLedgerService;
use App\Support\AuditLogger;
use App\Support\QueryFilter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class StockOpnameController extends Controller
{
    public function index(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();

        $search = QueryFilter::string($request, 'search');
        $selectedWarehouseId = QueryFilter::positiveBigint(QueryFilter::string($request, 'warehouse_id'));
        $rawType = QueryFilter::string($request, 'type');
        $type = StockOpnameType::tryFrom($rawType);
        $rawStatus = QueryFilter::string($request, 'status');
        $status = StockOpnameStatus::tryFrom($rawStatus);

        if ($selectedWarehouseId !== null && ! $user->canAccessWarehouse($selectedWarehouseId)) {
            abort(403);
        }

        $query = StockOpname::query()
            ->with([
                'warehouse:id,code,name,is_active',
                'creator:id,name',
            ])
            ->withCount('items');

        $accessibleWarehouseIds = $user->accessibleWarehouseIds();
        if ($accessibleWarehouseIds !== null) {
            if ($accessibleWarehouseIds === []) {
                $query->whereRaw('1 = 0');
            } else {
                $query->whereIn('stock_opnames.warehouse_id', $accessibleWarehouseIds);
            }
        }

        if ($search !== '') {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_strtolower($search));
            $query->whereRaw("LOWER(stock_opnames.opname_number) LIKE ? ESCAPE '\\'", ["%{$escaped}%"]);
        }

        if ($selectedWarehouseId !== null) {
            $query->where('stock_opnames.warehouse_id', $selectedWarehouseId);
        }

        if ($type !== null) {
            $query->where('stock_opnames.type', $type->value);
        }

        if ($status !== null) {
            $query->where('stock_opnames.status', $status->value);
        }

        $opnames = $query
            ->orderByDesc('stock_opnames.id')
            ->paginate(15)
            ->withQueryString()
            ->through(fn (StockOpname $opname): array => [
                'id' => $opname->id,
                'opname_number' => $opname->opname_number,
                'warehouse_id' => $opname->warehouse_id,
                'warehouse_code' => $opname->warehouse?->code ?? '',
                'warehouse_name' => $opname->warehouse?->name ?? '',
                'warehouse_is_active' => (bool) ($opname->warehouse?->is_active ?? false),
                'type' => $opname->type->value,
                'type_label' => $opname->type->label(),
                'status' => $opname->status->value,
                'status_label' => $opname->status->label(),
                'counted_at' => $opname->counted_at?->toDateString(),
                'items_count' => (int) $opname->items_count,
                'creator_name' => $opname->creator?->name ?? 'System',
                'created_at' => $opname->created_at?->toIso8601String(),
                'submitted_at' => $opname->submitted_at?->toIso8601String(),
                'approved_at' => $opname->approved_at?->toIso8601String(),
                'rejected_at' => $opname->rejected_at?->toIso8601String(),
                'cancelled_at' => $opname->cancelled_at?->toIso8601String(),
            ]);

        return Inertia::render('inventory/stock-opnames/Index', [
            'opnames' => $opnames,
            'warehouses' => Warehouse::query()
                ->accessibleBy($user)
                ->orderBy('code')
                ->get(['id', 'code', 'name', 'is_active']),
            'types' => $this->typeOptions(),
            'statuses' => $this->statusOptions(),
            'filters' => [
                'search' => $search,
                'warehouse_id' => $selectedWarehouseId !== null ? (string) $selectedWarehouseId : '',
                'type' => $type?->value ?? '',
                'status' => $status?->value ?? '',
            ],
        ]);
    }

    public function create(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();

        return Inertia::render('inventory/stock-opnames/Create', [
            ...$this->formOptions($user),
            'types' => $this->typeOptions(),
            'defaultCountedAt' => now()->toDateString(),
        ]);
    }

    public function store(StoreStockOpnameRequest $request, DocumentNumberGenerator $generator): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $validated = $request->validated();
        $warehouseId = (int) $validated['warehouse_id'];

        if (! $user->canAccessWarehouse($warehouseId)) {
            abort(403);
        }

        $type = StockOpnameType::from((string) $validated['type']);

        $opname = DB::transaction(function () use ($user, $validated, $warehouseId, $type, $generator): StockOpname {
            $opnameNumber = $generator->generate('OPN');

            $opname = StockOpname::query()->create([
                'opname_number' => $opnameNumber,
                'warehouse_id' => $warehouseId,
                'type' => $type,
                'status' => StockOpnameStatus::Draft,
                'counted_at' => (string) $validated['counted_at'],
                'notes' => $validated['notes'] ?? null,
                'created_by' => $user->id,
            ]);

            $this->replaceItems($opname, $type, $warehouseId, $validated['items']);

            $this->recordOpnameAudit(
                'created',
                $opname,
                $user,
                "Created stock opname draft {$opname->opname_number}.",
                ['items_count' => count($validated['items'])],
            );

            return $opname;
        });

        return redirect()
            ->route('inventory.stock-opnames.show', $opname)
            ->with('success', "Stock opname draft {$opname->opname_number} created.");
    }

    public function show(Request $request, StockOpname $stockOpname): Response
    {
        /** @var User $user */
        $user = $request->user();

        if (! $user->canAccessWarehouse((int) $stockOpname->warehouse_id)) {
            abort(403);
        }

        $stockOpname->load([
            'warehouse:id,code,name,is_active',
            'items.product:id,sku,name,uom_id,is_active',
            'items.product.uom:id,code',
            'creator:id,name',
            'submitter:id,name',
            'approver:id,name',
            'rejecter:id,name',
            'canceller:id,name',
        ]);

        $isOpeningStock = $stockOpname->type === StockOpnameType::OpeningStock;
        $isApproved = $stockOpname->status === StockOpnameStatus::Approved;

        $totalSystemQty = 0;
        $totalCountedQty = 0;
        $totalDifferenceQty = 0;
        $hasCostValues = false;
        $totalValue = '0.00';

        $items = $stockOpname->items->map(function (StockOpnameItem $item) use (
            $isOpeningStock,
            $isApproved,
            &$totalSystemQty,
            &$totalCountedQty,
            &$totalDifferenceQty,
            &$hasCostValues,
            &$totalValue,
        ): array {
            $systemQty = (int) $item->system_qty;
            $countedQty = (int) $item->counted_qty;
            $differenceQty = (int) $item->difference_qty;

            $totalSystemQty += $systemQty;
            $totalCountedQty += $countedQty;
            $totalDifferenceQty += $differenceQty;

            $unitCost = null;
            $lineValue = null;

            if ($isOpeningStock) {
                $unitCost = bcadd((string) $item->unit_cost, '0', 2);
                $lineValue = bcmul((string) $countedQty, $unitCost, 2);
                $totalValue = bcadd($totalValue, $lineValue, 2);
                $hasCostValues = true;
            } elseif ($isApproved && $differenceQty !== 0) {
                $unitCost = bcadd((string) $item->unit_cost, '0', 2);
                $lineValue = bcmul((string) $differenceQty, $unitCost, 2);
                $totalValue = bcadd($totalValue, $lineValue, 2);
                $hasCostValues = true;
            }

            return [
                'id' => $item->id,
                'product_id' => $item->product_id,
                'sku' => $item->product?->sku ?? '',
                'product_name' => $item->product?->name ?? '',
                'product_is_active' => (bool) ($item->product?->is_active ?? false),
                'uom_code' => $item->product?->uom?->code ?? '',
                'system_qty' => $systemQty,
                'counted_qty' => $countedQty,
                'difference_qty' => $differenceQty,
                'unit_cost' => $unitCost,
                'line_value' => $lineValue,
                'notes' => $item->notes,
            ];
        })->values()->all();

        return Inertia::render('inventory/stock-opnames/Show', [
            'opname' => [
                'id' => $stockOpname->id,
                'opname_number' => $stockOpname->opname_number,
                'type' => $stockOpname->type->value,
                'type_label' => $stockOpname->type->label(),
                'status' => $stockOpname->status->value,
                'status_label' => $stockOpname->status->label(),
                'counted_at' => $stockOpname->counted_at?->toDateString(),
                'warehouse' => $stockOpname->warehouse,
                'notes' => $stockOpname->notes,
                'created_by' => $stockOpname->creator?->name ?? 'System',
                'created_at' => $stockOpname->created_at?->toIso8601String(),
                'submitted_by' => $stockOpname->submitter?->name,
                'submitted_at' => $stockOpname->submitted_at?->toIso8601String(),
                'approved_by' => $stockOpname->approver?->name,
                'approved_at' => $stockOpname->approved_at?->toIso8601String(),
                'rejected_by' => $stockOpname->rejecter?->name,
                'rejected_at' => $stockOpname->rejected_at?->toIso8601String(),
                'rejection_reason' => $stockOpname->rejection_reason,
                'cancelled_by' => $stockOpname->canceller?->name,
                'cancelled_at' => $stockOpname->cancelled_at?->toIso8601String(),
                'summary' => [
                    'items_count' => count($items),
                    'total_system_qty' => $totalSystemQty,
                    'total_counted_qty' => $totalCountedQty,
                    'total_difference_qty' => $totalDifferenceQty,
                    'total_value' => $hasCostValues ? $totalValue : null,
                ],
                'items' => $items,
            ],
        ]);
    }

    public function edit(Request $request, StockOpname $stockOpname): Response|RedirectResponse|JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        if (! $user->canAccessWarehouse((int) $stockOpname->warehouse_id)) {
            abort(403);
        }

        if ($stockOpname->status !== StockOpnameStatus::Draft) {
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => 'Only draft stock opnames can be edited.',
                ], 422);
            }

            return redirect()
                ->route('inventory.stock-opnames.show', $stockOpname)
                ->with('error', 'Only draft stock opnames can be edited.');
        }

        $stockOpname->load('items:id,stock_opname_id,product_id,counted_qty,unit_cost,notes');

        return Inertia::render('inventory/stock-opnames/Edit', [
            ...$this->formOptions($user, $stockOpname),
            'types' => $this->typeOptions(),
            'opname' => [
                'id' => $stockOpname->id,
                'opname_number' => $stockOpname->opname_number,
                'warehouse_id' => $stockOpname->warehouse_id,
                'type' => $stockOpname->type->value,
                'counted_at' => $stockOpname->counted_at?->toDateString() ?? now()->toDateString(),
                'notes' => $stockOpname->notes ?? '',
                'items' => $stockOpname->items->map(static fn (StockOpnameItem $item): array => [
                    'product_id' => $item->product_id,
                    'counted_qty' => (int) $item->counted_qty,
                    'unit_cost' => bcadd((string) $item->unit_cost, '0', 2),
                    'notes' => $item->notes ?? '',
                ])->values()->all(),
            ],
        ]);
    }

    public function update(UpdateStockOpnameRequest $request, StockOpname $stockOpname): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $validated = $request->validated();
        $newWarehouseId = (int) $validated['warehouse_id'];
        $type = StockOpnameType::from((string) $validated['type']);

        DB::transaction(function () use ($user, $stockOpname, $validated, $newWarehouseId, $type): void {
            $locked = $this->lockOpname($stockOpname);

            if (! $user->canAccessWarehouse((int) $locked->warehouse_id) || ! $user->canAccessWarehouse($newWarehouseId)) {
                abort(403);
            }

            if ($locked->status !== StockOpnameStatus::Draft) {
                throw ValidationException::withMessages([
                    'status' => ['Only draft stock opnames can be edited.'],
                ]);
            }

            $locked->update([
                'warehouse_id' => $newWarehouseId,
                'type' => $type,
                'counted_at' => (string) $validated['counted_at'],
                'notes' => $validated['notes'] ?? null,
            ]);

            $locked->items()->delete();
            $this->replaceItems($locked, $type, $newWarehouseId, $validated['items']);

            $this->recordOpnameAudit(
                'updated',
                $locked,
                $user,
                "Updated stock opname draft {$locked->opname_number}.",
                ['items_count' => count($validated['items'])],
            );
        });

        return redirect()
            ->route('inventory.stock-opnames.show', $stockOpname)
            ->with('success', "Stock opname draft {$stockOpname->opname_number} updated.");
    }

    public function cancel(Request $request, StockOpname $stockOpname): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        DB::transaction(function () use ($user, $stockOpname): void {
            $locked = $this->lockOpname($stockOpname);

            if (! $user->canAccessWarehouse((int) $locked->warehouse_id)) {
                abort(403);
            }

            if ($locked->status !== StockOpnameStatus::Draft) {
                throw ValidationException::withMessages([
                    'status' => ['Only draft stock opnames can be cancelled.'],
                ]);
            }

            $locked->update([
                'status' => StockOpnameStatus::Cancelled,
                'cancelled_by' => $user->id,
                'cancelled_at' => now(),
            ]);

            $this->recordOpnameAudit(
                'cancelled',
                $locked,
                $user,
                "Cancelled stock opname draft {$locked->opname_number}.",
            );
        });

        return redirect()
            ->route('inventory.stock-opnames.show', $stockOpname)
            ->with('success', "Stock opname draft {$stockOpname->opname_number} cancelled.");
    }

    public function submit(Request $request, StockOpname $stockOpname): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        DB::transaction(function () use ($user, $stockOpname): void {
            $locked = $this->lockOpname($stockOpname);

            if (! $user->canAccessWarehouse((int) $locked->warehouse_id)) {
                abort(403);
            }

            if ($locked->status !== StockOpnameStatus::Draft) {
                throw ValidationException::withMessages([
                    'status' => ['Only draft stock opnames can be submitted for approval.'],
                ]);
            }

            $warehouseQuery = Warehouse::query()->whereKey($locked->warehouse_id);
            if ($locked->type === StockOpnameType::OpeningStock) {
                $warehouseQuery->lockForUpdate();
            }

            $warehouse = $warehouseQuery->first();

            if ($warehouse === null || ! $warehouse->is_active) {
                throw ValidationException::withMessages([
                    'warehouse_id' => ['Cannot submit opname because the warehouse is inactive.'],
                ]);
            }

            $items = $locked->items()->with('product:id,sku,is_active')->orderBy('product_id')->get();

            if ($items->isEmpty()) {
                throw ValidationException::withMessages([
                    'items' => ['Stock opname must contain at least one item.'],
                ]);
            }

            $inactiveSkus = $items
                ->filter(static fn (StockOpnameItem $item): bool => $item->product === null || ! $item->product->is_active)
                ->map(static fn (StockOpnameItem $item): string => $item->product?->sku ?? "#{$item->product_id}")
                ->values()
                ->all();

            if ($inactiveSkus !== []) {
                throw ValidationException::withMessages([
                    'items' => ['Cannot submit opname containing inactive product(s): '.implode(', ', $inactiveSkus).'.'],
                ]);
            }

            $productIds = $items->pluck('product_id')->map(static fn (mixed $id): int => (int) $id)->all();

            if ($locked->type === StockOpnameType::OpeningStock) {
                $zeroQtySkus = $items
                    ->filter(static fn (StockOpnameItem $item): bool => (int) $item->counted_qty < 1)
                    ->map(static fn (StockOpnameItem $item): string => $item->product?->sku ?? "#{$item->product_id}")
                    ->values()
                    ->all();

                if ($zeroQtySkus !== []) {
                    throw ValidationException::withMessages([
                        'items' => ['Opening Stock requires counted quantity of at least 1 for SKU(s): '.implode(', ', $zeroQtySkus).'.'],
                    ]);
                }

                $movedProductIds = StockMovement::query()
                    ->where('warehouse_id', $locked->warehouse_id)
                    ->whereIn('product_id', $productIds)
                    ->distinct()
                    ->pluck('product_id')
                    ->map(static fn (mixed $id): int => (int) $id)
                    ->flip();

                if ($movedProductIds->isNotEmpty()) {
                    $skus = $items
                        ->filter(static fn (StockOpnameItem $item): bool => $movedProductIds->has((int) $item->product_id))
                        ->map(static fn (StockOpnameItem $item): string => $item->product?->sku ?? "#{$item->product_id}")
                        ->values()
                        ->all();

                    throw ValidationException::withMessages([
                        'items' => ['Opening Stock cannot be submitted because SKU(s) already have stock movements in this warehouse: '.implode(', ', $skus).'.'],
                    ]);
                }

                $pendingProductIds = StockOpnameItem::query()
                    ->whereIn('product_id', $productIds)
                    ->whereHas('opname', function ($query) use ($locked): void {
                        $query->where('warehouse_id', $locked->warehouse_id)
                            ->where('type', StockOpnameType::OpeningStock->value)
                            ->where('status', StockOpnameStatus::PendingApproval->value)
                            ->whereKeyNot($locked->id);
                    })
                    ->distinct()
                    ->pluck('product_id')
                    ->map(static fn (mixed $id): int => (int) $id)
                    ->flip();

                if ($pendingProductIds->isNotEmpty()) {
                    $skus = $items
                        ->filter(static fn (StockOpnameItem $item): bool => $pendingProductIds->has((int) $item->product_id))
                        ->map(static fn (StockOpnameItem $item): string => $item->product?->sku ?? "#{$item->product_id}")
                        ->values()
                        ->all();

                    throw ValidationException::withMessages([
                        'items' => ['Opening Stock cannot be submitted because another pending Opening Stock opname already covers SKU(s): '.implode(', ', $skus).'.'],
                    ]);
                }
            } else {
                $liveStocks = InventoryStock::query()
                    ->where('warehouse_id', $locked->warehouse_id)
                    ->whereIn('product_id', $productIds)
                    ->pluck('qty_on_hand', 'product_id');

                foreach ($items as $item) {
                    $liveQty = (int) ($liveStocks->get($item->product_id) ?? 0);
                    $item->update([
                        'system_qty' => $liveQty,
                        'difference_qty' => (int) $item->counted_qty - $liveQty,
                    ]);
                }
            }

            $locked->update([
                'status' => StockOpnameStatus::PendingApproval,
                'submitted_by' => $user->id,
                'submitted_at' => now(),
            ]);

            $this->recordOpnameAudit(
                'submitted',
                $locked,
                $user,
                "Submitted stock opname {$locked->opname_number} for approval.",
                ['items_count' => $items->count()],
            );
        });

        return redirect()
            ->route('inventory.stock-opnames.show', $stockOpname)
            ->with('success', "Stock opname {$stockOpname->opname_number} submitted for approval.");
    }

    public function approve(Request $request, StockOpname $stockOpname, StockLedgerService $ledger): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $postedCount = DB::transaction(function () use ($user, $stockOpname, $ledger): int {
            $locked = $this->lockOpname($stockOpname);

            if (! $user->canAccessWarehouse((int) $locked->warehouse_id)) {
                abort(403);
            }

            if ($locked->status !== StockOpnameStatus::PendingApproval) {
                throw ValidationException::withMessages([
                    'status' => ['Only stock opnames pending approval can be approved.'],
                ]);
            }

            $items = $locked->items()
                ->with('product:id,sku,purchase_price')
                ->orderBy('product_id')
                ->get();

            if ($items->isEmpty()) {
                throw ValidationException::withMessages([
                    'items' => ['Stock opname must contain at least one item.'],
                ]);
            }

            $warehouseId = (int) $locked->warehouse_id;
            $productIds = $items->pluck('product_id')->map(static fn (mixed $id): int => (int) $id)->unique()->sort()->values()->all();
            $now = now();

            DB::table('inventory_stocks')->insertOrIgnore(
                array_map(
                    static fn (int $productId): array => [
                        'warehouse_id' => $warehouseId,
                        'product_id' => $productId,
                        'qty_on_hand' => 0,
                        'average_cost' => '0.00',
                        'created_at' => $now,
                        'updated_at' => $now,
                    ],
                    $productIds,
                ),
            );

            /** @var array<int, InventoryStock> $lockedStocks */
            $lockedStocks = [];
            foreach ($productIds as $productId) {
                $lockedStocks[$productId] = InventoryStock::query()
                    ->where('warehouse_id', $warehouseId)
                    ->where('product_id', $productId)
                    ->lockForUpdate()
                    ->firstOrFail();
            }

            $movements = [];

            if ($locked->type === StockOpnameType::OpeningStock) {
                $movedProductIds = StockMovement::query()
                    ->where('warehouse_id', $warehouseId)
                    ->whereIn('product_id', $productIds)
                    ->distinct()
                    ->pluck('product_id')
                    ->map(static fn (mixed $id): int => (int) $id)
                    ->flip();

                if ($movedProductIds->isNotEmpty()) {
                    $initializedSkus = $items
                        ->filter(static fn (StockOpnameItem $item): bool => $movedProductIds->has((int) $item->product_id))
                        ->map(static fn (StockOpnameItem $item): string => $item->product?->sku ?? "#{$item->product_id}")
                        ->values()
                        ->all();

                    throw ValidationException::withMessages([
                        'items' => [
                            'Cannot approve Opening Stock because the following SKU(s) already have stock movements in this warehouse: '
                            .implode(', ', $initializedSkus)
                            .'.',
                        ],
                    ]);
                }

                $entries = $items
                    ->map(static fn (StockOpnameItem $item): StockLedgerEntryData => new StockLedgerEntryData(
                        warehouseId: $warehouseId,
                        productId: (int) $item->product_id,
                        movementType: StockMovementType::OpeningStock,
                        quantityDelta: (int) $item->counted_qty,
                        unitCost: bcadd((string) $item->unit_cost, '0', 2),
                        referenceType: 'stock_opname',
                        referenceId: (int) $locked->id,
                        referenceNumber: $locked->opname_number,
                        actorId: (int) $user->id,
                        notes: $item->notes,
                    ))
                    ->values()
                    ->all();

                $movements = $ledger->recordMany($entries);
            } else {
                $staleSkus = $items
                    ->filter(static fn (StockOpnameItem $item): bool => (int) $lockedStocks[(int) $item->product_id]->qty_on_hand !== (int) $item->system_qty)
                    ->map(static fn (StockOpnameItem $item): string => $item->product?->sku ?? "#{$item->product_id}")
                    ->values()
                    ->all();

                if ($staleSkus !== []) {
                    throw ValidationException::withMessages([
                        'items' => [
                            'Cannot approve opname because live stock changed after submission for SKU(s): '
                            .implode(', ', $staleSkus)
                            .'. Reject this opname and submit a fresh count.',
                        ],
                    ]);
                }

                $adjustedItems = $items
                    ->filter(static fn (StockOpnameItem $item): bool => (int) $item->difference_qty !== 0)
                    ->values();

                if ($adjustedItems->isNotEmpty()) {
                    $entries = $adjustedItems
                        ->map(static function (StockOpnameItem $item) use ($warehouseId, $locked, $user): StockLedgerEntryData {
                            $diff = (int) $item->difference_qty;
                            $isSurplus = $diff > 0;

                            return new StockLedgerEntryData(
                                warehouseId: $warehouseId,
                                productId: (int) $item->product_id,
                                movementType: $isSurplus ? StockMovementType::AdjustmentIn : StockMovementType::AdjustmentOut,
                                quantityDelta: $diff,
                                unitCost: null,
                                referenceType: 'stock_opname',
                                referenceId: (int) $locked->id,
                                referenceNumber: $locked->opname_number,
                                actorId: (int) $user->id,
                                notes: $item->notes,
                                fallbackUnitCost: $isSurplus ? bcadd((string) ($item->product?->purchase_price ?? '0.00'), '0', 2) : null,
                            );
                        })
                        ->values()
                        ->all();

                    $movements = $ledger->recordMany($entries);

                    foreach ($adjustedItems as $index => $item) {
                        $item->update([
                            'unit_cost' => bcadd((string) $movements[$index]->unit_cost, '0', 2),
                        ]);
                    }
                }
            }

            $locked->update([
                'status' => StockOpnameStatus::Approved,
                'approved_by' => $user->id,
                'approved_at' => now(),
            ]);

            $this->recordOpnameAudit(
                'approved',
                $locked,
                $user,
                "Approved stock opname {$locked->opname_number}.",
                [
                    'items_count' => $items->count(),
                    'posted_movements_count' => count($movements),
                ],
            );

            return count($movements);
        });

        return redirect()
            ->route('inventory.stock-opnames.show', $stockOpname)
            ->with('success', "Stock opname {$stockOpname->opname_number} approved ({$postedCount} stock movement(s) posted).");
    }

    public function reject(RejectStockOpnameRequest $request, StockOpname $stockOpname): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $reason = (string) $request->validated('rejection_reason');

        DB::transaction(function () use ($user, $stockOpname, $reason): void {
            $locked = $this->lockOpname($stockOpname);

            if (! $user->canAccessWarehouse((int) $locked->warehouse_id)) {
                abort(403);
            }

            if ($locked->status !== StockOpnameStatus::PendingApproval) {
                throw ValidationException::withMessages([
                    'status' => ['Only stock opnames pending approval can be rejected.'],
                ]);
            }

            $locked->update([
                'status' => StockOpnameStatus::Rejected,
                'rejected_by' => $user->id,
                'rejected_at' => now(),
                'rejection_reason' => $reason,
            ]);

            $this->recordOpnameAudit(
                'rejected',
                $locked,
                $user,
                "Rejected stock opname {$locked->opname_number}.",
                ['rejection_reason' => $reason],
            );
        });

        return redirect()
            ->route('inventory.stock-opnames.show', $stockOpname)
            ->with('success', "Stock opname {$stockOpname->opname_number} rejected.");
    }

    private function lockOpname(StockOpname $stockOpname): StockOpname
    {
        return StockOpname::query()
            ->whereKey($stockOpname->id)
            ->lockForUpdate()
            ->firstOrFail();
    }

    /**
     * @param  list<array{product_id: int|string, counted_qty: int|string, unit_cost?: int|float|string|null, notes?: string|null}>  $items
     */
    private function replaceItems(StockOpname $opname, StockOpnameType $type, int $warehouseId, array $items): void
    {
        $isOpeningStock = $type === StockOpnameType::OpeningStock;
        $liveStocks = collect();

        if (! $isOpeningStock) {
            $productIds = array_map(static fn (array $item): int => (int) $item['product_id'], $items);
            $liveStocks = InventoryStock::query()
                ->where('warehouse_id', $warehouseId)
                ->whereIn('product_id', $productIds)
                ->pluck('qty_on_hand', 'product_id');
        }

        foreach ($items as $item) {
            $productId = (int) $item['product_id'];
            $countedQty = (int) $item['counted_qty'];
            $systemQty = $isOpeningStock ? 0 : (int) ($liveStocks->get($productId) ?? 0);
            $differenceQty = $countedQty - $systemQty;
            $unitCost = $isOpeningStock ? bcadd((string) $item['unit_cost'], '0', 2) : '0.00';

            $opname->items()->create([
                'product_id' => $productId,
                'system_qty' => $systemQty,
                'counted_qty' => $countedQty,
                'difference_qty' => $differenceQty,
                'unit_cost' => $unitCost,
                'notes' => $item['notes'] ?? null,
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function recordOpnameAudit(
        string $event,
        StockOpname $opname,
        User $user,
        string $description,
        array $extra = [],
    ): void {
        $opname->loadMissing('warehouse:id,code');

        $itemsCount = $extra['items_count'] ?? $opname->items()->count();

        $properties = [
            'opname_number' => $opname->opname_number,
            'warehouse' => $opname->warehouse?->code,
            'type' => $opname->type->value,
            'items_count' => (int) $itemsCount,
            ...$extra,
        ];

        AuditLogger::record('StockOpname', $event, $description, $opname, $properties, $user);
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    private function typeOptions(): array
    {
        return array_map(
            static fn (StockOpnameType $case): array => [
                'value' => $case->value,
                'label' => $case->label(),
            ],
            StockOpnameType::cases(),
        );
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    private function statusOptions(): array
    {
        return array_map(
            static fn (StockOpnameStatus $case): array => [
                'value' => $case->value,
                'label' => $case->label(),
            ],
            StockOpnameStatus::cases(),
        );
    }

    /**
     * @return array{
     *     warehouses: array<int, array{id: int, code: string, name: string, is_active: bool}>,
     *     products: array<int, array{id: int, sku: string, name: string, uom_code: string, purchase_price: string, is_active: bool}>,
     *     stockByWarehouse: object,
     *     initializedProductIdsByWarehouse: object
     * }
     */
    private function formOptions(User $user, ?StockOpname $editingOpname = null): array
    {
        $warehousesQuery = Warehouse::query()
            ->accessibleBy($user)
            ->where(function ($query) use ($editingOpname): void {
                $query->where('is_active', true);

                if ($editingOpname !== null) {
                    $query->orWhere('id', $editingOpname->warehouse_id);
                }
            })
            ->orderBy('code')
            ->get(['id', 'code', 'name', 'is_active']);

        $warehouses = $warehousesQuery
            ->map(static fn (Warehouse $warehouse): array => [
                'id' => $warehouse->id,
                'code' => $warehouse->code,
                'name' => $warehouse->name,
                'is_active' => (bool) $warehouse->is_active,
            ])
            ->values()
            ->all();

        $existingProductIds = $editingOpname !== null
            ? $editingOpname->items->pluck('product_id')->map(static fn (mixed $id): int => (int) $id)->all()
            : [];

        $products = Product::query()
            ->with('uom:id,code')
            ->where(function ($query) use ($existingProductIds): void {
                $query->where('is_active', true);

                if ($existingProductIds !== []) {
                    $query->orWhereIn('id', $existingProductIds);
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

        $warehouseIds = $warehousesQuery->pluck('id')->all();
        $stockMap = [];
        $initializedMap = [];

        if ($warehouseIds !== []) {
            $stocks = InventoryStock::query()
                ->whereIn('warehouse_id', $warehouseIds)
                ->get(['warehouse_id', 'product_id', 'qty_on_hand']);

            foreach ($stocks as $stock) {
                $stockMap[(int) $stock->warehouse_id][(int) $stock->product_id] = (int) $stock->qty_on_hand;
            }

            $movedPairs = StockMovement::query()
                ->whereIn('warehouse_id', $warehouseIds)
                ->select('warehouse_id', 'product_id')
                ->distinct()
                ->get();

            foreach ($movedPairs as $pair) {
                $initializedMap[(int) $pair->warehouse_id][(int) $pair->product_id] = true;
            }

            $pendingPairsQuery = StockOpnameItem::query()
                ->join('stock_opnames', 'stock_opnames.id', '=', 'stock_opname_items.stock_opname_id')
                ->whereIn('stock_opnames.warehouse_id', $warehouseIds)
                ->where('stock_opnames.type', StockOpnameType::OpeningStock->value)
                ->where('stock_opnames.status', StockOpnameStatus::PendingApproval->value);

            if ($editingOpname !== null) {
                $pendingPairsQuery->where('stock_opnames.id', '!=', $editingOpname->id);
            }

            $pendingPairs = $pendingPairsQuery
                ->select('stock_opnames.warehouse_id', 'stock_opname_items.product_id')
                ->distinct()
                ->get();

            foreach ($pendingPairs as $pair) {
                $initializedMap[(int) $pair->warehouse_id][(int) $pair->product_id] = true;
            }
        }

        $normalizedStockMap = [];
        $normalizedInitializedMap = [];

        foreach ($warehouseIds as $warehouseId) {
            $normalizedStockMap[(string) $warehouseId] = (object) ($stockMap[(int) $warehouseId] ?? []);
            $initializedIds = array_keys($initializedMap[(int) $warehouseId] ?? []);
            sort($initializedIds);
            $normalizedInitializedMap[(string) $warehouseId] = $initializedIds;
        }

        return [
            'warehouses' => $warehouses,
            'products' => $products,
            'stockByWarehouse' => (object) $normalizedStockMap,
            'initializedProductIdsByWarehouse' => (object) $normalizedInitializedMap,
        ];
    }
}
