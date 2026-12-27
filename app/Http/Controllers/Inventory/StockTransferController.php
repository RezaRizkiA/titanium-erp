<?php

namespace App\Http\Controllers\Inventory;

use App\Enums\StockMovementType;
use App\Enums\StockTransferStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Inventory\CancelInTransitStockTransferRequest;
use App\Http\Requests\Inventory\StoreStockTransferRequest;
use App\Http\Requests\Inventory\UpdateStockTransferRequest;
use App\Models\InventoryStock;
use App\Models\Product;
use App\Models\StockTransfer;
use App\Models\StockTransferItem;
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

class StockTransferController extends Controller
{
    public function index(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();

        $search = QueryFilter::string($request, 'search');
        $selectedWarehouseId = QueryFilter::positiveBigint(QueryFilter::string($request, 'warehouse_id'));
        $rawStatus = QueryFilter::string($request, 'status');
        $status = StockTransferStatus::tryFrom($rawStatus);

        if ($selectedWarehouseId !== null && ! $user->canAccessWarehouse($selectedWarehouseId)) {
            abort(403);
        }

        $query = StockTransfer::query()
            ->visibleTo($user)
            ->with([
                'sourceWarehouse:id,code,name,is_active',
                'destinationWarehouse:id,code,name,is_active',
                'creator:id,name',
            ])
            ->withCount('items');

        if ($search !== '') {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_strtolower($search));
            $query->whereRaw("LOWER(stock_transfers.transfer_number) LIKE ? ESCAPE '\\'", ["%{$escaped}%"]);
        }

        if ($status !== null) {
            $query->where('stock_transfers.status', $status->value);
        }

        if ($selectedWarehouseId !== null) {
            $query->where(function ($subQuery) use ($selectedWarehouseId): void {
                $subQuery->where('stock_transfers.source_warehouse_id', $selectedWarehouseId)
                    ->orWhere('stock_transfers.destination_warehouse_id', $selectedWarehouseId);
            });
        }

        $transfers = $query
            ->orderByDesc('stock_transfers.id')
            ->paginate(15)
            ->withQueryString()
            ->through(fn (StockTransfer $transfer): array => [
                'id' => $transfer->id,
                'transfer_number' => $transfer->transfer_number,
                'source_warehouse_id' => $transfer->source_warehouse_id,
                'source_warehouse_code' => $transfer->sourceWarehouse?->code ?? '',
                'source_warehouse_name' => $transfer->sourceWarehouse?->name ?? '',
                'destination_warehouse_id' => $transfer->destination_warehouse_id,
                'destination_warehouse_code' => $transfer->destinationWarehouse?->code ?? '',
                'destination_warehouse_name' => $transfer->destinationWarehouse?->name ?? '',
                'status' => $transfer->status->value,
                'status_label' => $transfer->status->label(),
                'items_count' => (int) $transfer->items_count,
                'creator_name' => $transfer->creator?->name ?? 'System',
                'created_at' => $transfer->created_at?->toIso8601String(),
                'shipped_at' => $transfer->shipped_at?->toIso8601String(),
                'received_at' => $transfer->received_at?->toIso8601String(),
                'cancelled_at' => $transfer->cancelled_at?->toIso8601String(),
            ]);

        $statuses = array_map(
            static fn (StockTransferStatus $case): array => [
                'value' => $case->value,
                'label' => $case->label(),
            ],
            StockTransferStatus::cases(),
        );

        return Inertia::render('inventory/transfers/Index', [
            'transfers' => $transfers,
            'warehouses' => Warehouse::query()
                ->accessibleBy($user)
                ->orderBy('code')
                ->get(['id', 'code', 'name', 'is_active']),
            'statuses' => $statuses,
            'filters' => [
                'search' => $search,
                'status' => $status?->value ?? '',
                'warehouse_id' => $selectedWarehouseId !== null ? (string) $selectedWarehouseId : '',
            ],
        ]);
    }

    public function create(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();

        return Inertia::render('inventory/transfers/Create', $this->formOptions($user));
    }

    public function store(StoreStockTransferRequest $request, DocumentNumberGenerator $generator): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $validated = $request->validated();
        $sourceWarehouseId = (int) $validated['source_warehouse_id'];

        if (! $user->canAccessWarehouse($sourceWarehouseId)) {
            abort(403);
        }

        $transfer = DB::transaction(function () use ($user, $validated, $sourceWarehouseId, $generator): StockTransfer {
            $transferNumber = $generator->generate('TRF');

            $transfer = StockTransfer::query()->create([
                'transfer_number' => $transferNumber,
                'source_warehouse_id' => $sourceWarehouseId,
                'destination_warehouse_id' => (int) $validated['destination_warehouse_id'],
                'status' => StockTransferStatus::Draft,
                'notes' => $validated['notes'] ?? null,
                'created_by' => $user->id,
            ]);

            $this->replaceItems($transfer, $validated['items']);

            $transfer->load(['sourceWarehouse:id,code', 'destinationWarehouse:id,code']);

            AuditLogger::record(
                'StockTransfer',
                'created',
                "Created stock transfer draft {$transfer->transfer_number}.",
                $transfer,
                [
                    'transfer_number' => $transfer->transfer_number,
                    'source_warehouse' => $transfer->sourceWarehouse?->code,
                    'destination_warehouse' => $transfer->destinationWarehouse?->code,
                    'items_count' => count($validated['items']),
                ],
                $user,
            );

            return $transfer;
        });

        return redirect()
            ->route('inventory.transfers.show', $transfer)
            ->with('success', "Stock transfer draft {$transfer->transfer_number} created.");
    }

    public function show(Request $request, StockTransfer $transfer): Response
    {
        /** @var User $user */
        $user = $request->user();

        if (! $transfer->isVisibleTo($user)) {
            abort(403);
        }

        $transfer->load([
            'sourceWarehouse:id,code,name,is_active',
            'destinationWarehouse:id,code,name,is_active',
            'items.product:id,sku,name,uom_id,is_active',
            'items.product.uom:id,code',
            'creator:id,name',
            'shipper:id,name',
            'receiver:id,name',
            'canceller:id,name',
        ]);

        $sourceStocks = [];
        if ($transfer->status === StockTransferStatus::Draft) {
            $productIds = $transfer->items->pluck('product_id')->all();
            if ($productIds !== []) {
                $sourceStocks = InventoryStock::query()
                    ->where('warehouse_id', $transfer->source_warehouse_id)
                    ->whereIn('product_id', $productIds)
                    ->pluck('qty_on_hand', 'product_id')
                    ->map(static fn (mixed $qty): int => (int) $qty)
                    ->all();
            }
        }

        $hasCost = false;
        $totalValue = '0.00';

        $items = $transfer->items->map(function (StockTransferItem $item) use (&$hasCost, &$totalValue, $sourceStocks): array {
            $unitCost = $item->unit_cost !== null ? bcadd((string) $item->unit_cost, '0', 2) : null;
            $lineValue = null;

            if ($unitCost !== null) {
                $hasCost = true;
                $lineValue = bcmul((string) $item->quantity, $unitCost, 2);
                $totalValue = bcadd($totalValue, $lineValue, 2);
            }

            return [
                'id' => $item->id,
                'product_id' => $item->product_id,
                'sku' => $item->product?->sku ?? '',
                'product_name' => $item->product?->name ?? '',
                'product_is_active' => (bool) ($item->product?->is_active ?? false),
                'uom_code' => $item->product?->uom?->code ?? '',
                'quantity' => (int) $item->quantity,
                'unit_cost' => $unitCost,
                'line_value' => $lineValue,
                'source_qty_on_hand' => $sourceStocks[$item->product_id] ?? 0,
                'notes' => $item->notes,
            ];
        })->values()->all();

        return Inertia::render('inventory/transfers/Show', [
            'transfer' => [
                'id' => $transfer->id,
                'transfer_number' => $transfer->transfer_number,
                'status' => $transfer->status->value,
                'status_label' => $transfer->status->label(),
                'source_warehouse' => $transfer->sourceWarehouse,
                'destination_warehouse' => $transfer->destinationWarehouse,
                'notes' => $transfer->notes,
                'created_by' => $transfer->creator?->name ?? 'System',
                'created_at' => $transfer->created_at?->toIso8601String(),
                'shipped_by' => $transfer->shipper?->name,
                'shipped_at' => $transfer->shipped_at?->toIso8601String(),
                'received_by' => $transfer->receiver?->name,
                'received_at' => $transfer->received_at?->toIso8601String(),
                'cancelled_by' => $transfer->canceller?->name,
                'cancelled_at' => $transfer->cancelled_at?->toIso8601String(),
                'cancellation_reason' => $transfer->cancellation_reason,
                'total_value' => $hasCost ? $totalValue : null,
                'items' => $items,
            ],
        ]);
    }

    public function edit(Request $request, StockTransfer $transfer): Response|RedirectResponse|JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        if (! $user->canAccessWarehouse((int) $transfer->source_warehouse_id)) {
            abort(403);
        }

        if ($transfer->status !== StockTransferStatus::Draft) {
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => 'Only draft stock transfers can be edited.',
                ], 422);
            }

            return redirect()
                ->route('inventory.transfers.show', $transfer)
                ->with('error', 'Only draft stock transfers can be edited.');
        }

        $transfer->load('items:id,stock_transfer_id,product_id,quantity,notes');

        return Inertia::render('inventory/transfers/Edit', [
            ...$this->formOptions($user, $transfer),
            'transfer' => [
                'id' => $transfer->id,
                'transfer_number' => $transfer->transfer_number,
                'source_warehouse_id' => $transfer->source_warehouse_id,
                'destination_warehouse_id' => $transfer->destination_warehouse_id,
                'notes' => $transfer->notes ?? '',
                'items' => $transfer->items->map(static fn (StockTransferItem $item): array => [
                    'product_id' => $item->product_id,
                    'quantity' => (int) $item->quantity,
                    'notes' => $item->notes ?? '',
                ])->values()->all(),
            ],
        ]);
    }

    public function update(UpdateStockTransferRequest $request, StockTransfer $transfer): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $validated = $request->validated();
        $newSourceWarehouseId = (int) $validated['source_warehouse_id'];

        DB::transaction(function () use ($user, $transfer, $validated, $newSourceWarehouseId): void {
            $locked = $this->lockTransfer($transfer);

            if (! $user->canAccessWarehouse((int) $locked->source_warehouse_id) || ! $user->canAccessWarehouse($newSourceWarehouseId)) {
                abort(403);
            }

            if ($locked->status !== StockTransferStatus::Draft) {
                throw ValidationException::withMessages([
                    'status' => ['Only draft stock transfers can be edited.'],
                ]);
            }

            $locked->update([
                'source_warehouse_id' => $newSourceWarehouseId,
                'destination_warehouse_id' => (int) $validated['destination_warehouse_id'],
                'notes' => $validated['notes'] ?? null,
            ]);

            $locked->items()->delete();
            $this->replaceItems($locked, $validated['items']);

            $locked->load(['sourceWarehouse:id,code', 'destinationWarehouse:id,code']);

            AuditLogger::record(
                'StockTransfer',
                'updated',
                "Updated stock transfer draft {$locked->transfer_number}.",
                $locked,
                [
                    'transfer_number' => $locked->transfer_number,
                    'source_warehouse' => $locked->sourceWarehouse?->code,
                    'destination_warehouse' => $locked->destinationWarehouse?->code,
                    'items_count' => count($validated['items']),
                ],
                $user,
            );
        });

        return redirect()
            ->route('inventory.transfers.show', $transfer)
            ->with('success', "Stock transfer draft {$transfer->transfer_number} updated.");
    }

    public function cancel(Request $request, StockTransfer $transfer): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $rawReason = $request->input('cancellation_reason');
        if (is_string($rawReason)) {
            $trimmed = trim($rawReason);
            $request->merge(['cancellation_reason' => $trimmed === '' ? null : $trimmed]);
        }

        $validated = $request->validate([
            'cancellation_reason' => ['nullable', 'string', 'max:500'],
        ]);

        DB::transaction(function () use ($user, $transfer, $validated): void {
            $locked = $this->lockTransfer($transfer);

            if (! $user->canAccessWarehouse((int) $locked->source_warehouse_id)) {
                abort(403);
            }

            if ($locked->status !== StockTransferStatus::Draft) {
                throw ValidationException::withMessages([
                    'status' => ['Only draft stock transfers can be cancelled here.'],
                ]);
            }

            $reason = $validated['cancellation_reason'] ?? null;

            $locked->update([
                'status' => StockTransferStatus::Cancelled,
                'cancelled_by' => $user->id,
                'cancelled_at' => now(),
                'cancellation_reason' => $reason,
            ]);

            $locked->load(['sourceWarehouse:id,code', 'destinationWarehouse:id,code'])->loadCount('items');

            $properties = [
                'transfer_number' => $locked->transfer_number,
                'source_warehouse' => $locked->sourceWarehouse?->code,
                'destination_warehouse' => $locked->destinationWarehouse?->code,
                'items_count' => (int) $locked->items_count,
            ];

            if ($reason !== null) {
                $properties['cancellation_reason'] = $reason;
            }

            AuditLogger::record(
                'StockTransfer',
                'cancelled',
                "Cancelled stock transfer draft {$locked->transfer_number}.",
                $locked,
                $properties,
                $user,
            );
        });

        return redirect()
            ->route('inventory.transfers.show', $transfer)
            ->with('success', "Stock transfer draft {$transfer->transfer_number} cancelled.");
    }

    public function ship(Request $request, StockTransfer $transfer, StockLedgerService $ledger): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        DB::transaction(function () use ($user, $transfer, $ledger): void {
            $locked = $this->lockTransfer($transfer);

            if (! $user->canAccessWarehouse((int) $locked->source_warehouse_id)) {
                abort(403);
            }

            if ($locked->status !== StockTransferStatus::Draft) {
                throw ValidationException::withMessages([
                    'status' => ['Only draft stock transfers can be shipped.'],
                ]);
            }

            $sourceWarehouse = Warehouse::query()->whereKey($locked->source_warehouse_id)->first();
            $destinationWarehouse = Warehouse::query()->whereKey($locked->destination_warehouse_id)->first();

            if ($sourceWarehouse === null || ! $sourceWarehouse->is_active) {
                throw ValidationException::withMessages([
                    'source_warehouse_id' => ['Cannot ship transfer because the source warehouse is inactive.'],
                ]);
            }

            if ($destinationWarehouse === null || ! $destinationWarehouse->is_active) {
                throw ValidationException::withMessages([
                    'destination_warehouse_id' => ['Cannot ship transfer because the destination warehouse is inactive.'],
                ]);
            }

            $items = $locked->items()->with('product:id,sku,is_active')->get();

            if ($items->isEmpty()) {
                throw ValidationException::withMessages([
                    'items' => ['Stock transfer must contain at least one item.'],
                ]);
            }

            $inactiveSkus = $items
                ->filter(static fn (StockTransferItem $item): bool => $item->product === null || ! $item->product->is_active)
                ->map(static fn (StockTransferItem $item): string => $item->product?->sku ?? "#{$item->product_id}")
                ->values()
                ->all();

            if ($inactiveSkus !== []) {
                throw ValidationException::withMessages([
                    'items' => ['Cannot ship transfer containing inactive product(s): '.implode(', ', $inactiveSkus).'.'],
                ]);
            }

            $entries = $items
                ->map(static fn (StockTransferItem $item): StockLedgerEntryData => new StockLedgerEntryData(
                    warehouseId: (int) $locked->source_warehouse_id,
                    productId: (int) $item->product_id,
                    movementType: StockMovementType::TransferOut,
                    quantityDelta: -((int) $item->quantity),
                    unitCost: null,
                    referenceType: 'stock_transfer',
                    referenceId: (int) $locked->id,
                    referenceNumber: $locked->transfer_number,
                    actorId: (int) $user->id,
                    notes: $item->notes,
                ))
                ->values()
                ->all();

            $movements = $ledger->recordMany($entries);

            foreach ($items->values() as $index => $item) {
                $item->update([
                    'unit_cost' => bcadd((string) $movements[$index]->unit_cost, '0', 2),
                ]);
            }

            $locked->update([
                'status' => StockTransferStatus::Shipped,
                'shipped_by' => $user->id,
                'shipped_at' => now(),
            ]);

            AuditLogger::record(
                'StockTransfer',
                'shipped',
                "Shipped stock transfer {$locked->transfer_number}.",
                $locked,
                [
                    'transfer_number' => $locked->transfer_number,
                    'source_warehouse' => $sourceWarehouse->code,
                    'destination_warehouse' => $destinationWarehouse->code,
                    'items_count' => $items->count(),
                ],
                $user,
            );
        });

        return redirect()
            ->route('inventory.transfers.show', $transfer)
            ->with('success', "Stock transfer {$transfer->transfer_number} shipped (in-transit).");
    }

    public function receive(Request $request, StockTransfer $transfer, StockLedgerService $ledger): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        DB::transaction(function () use ($user, $transfer, $ledger): void {
            $locked = $this->lockTransfer($transfer);

            if (! $user->canAccessWarehouse((int) $locked->destination_warehouse_id)) {
                abort(403);
            }

            if ($locked->status !== StockTransferStatus::Shipped) {
                throw ValidationException::withMessages([
                    'status' => ['Only shipped (in-transit) stock transfers can be received.'],
                ]);
            }

            $items = $locked->items()->get();

            if ($items->isEmpty()) {
                throw ValidationException::withMessages([
                    'items' => ['Stock transfer must contain at least one item.'],
                ]);
            }

            $entries = $items
                ->map(static function (StockTransferItem $item) use ($locked, $user): StockLedgerEntryData {
                    if ($item->unit_cost === null) {
                        throw ValidationException::withMessages([
                            'items' => ['Shipped transfer item is missing its locked unit cost.'],
                        ]);
                    }

                    return new StockLedgerEntryData(
                        warehouseId: (int) $locked->destination_warehouse_id,
                        productId: (int) $item->product_id,
                        movementType: StockMovementType::TransferIn,
                        quantityDelta: (int) $item->quantity,
                        unitCost: bcadd((string) $item->unit_cost, '0', 2),
                        referenceType: 'stock_transfer',
                        referenceId: (int) $locked->id,
                        referenceNumber: $locked->transfer_number,
                        actorId: (int) $user->id,
                        notes: $item->notes,
                    );
                })
                ->values()
                ->all();

            $ledger->recordMany($entries);

            $locked->update([
                'status' => StockTransferStatus::Received,
                'received_by' => $user->id,
                'received_at' => now(),
            ]);

            $locked->load(['sourceWarehouse:id,code', 'destinationWarehouse:id,code']);

            AuditLogger::record(
                'StockTransfer',
                'received',
                "Received stock transfer {$locked->transfer_number}.",
                $locked,
                [
                    'transfer_number' => $locked->transfer_number,
                    'source_warehouse' => $locked->sourceWarehouse?->code,
                    'destination_warehouse' => $locked->destinationWarehouse?->code,
                    'items_count' => $items->count(),
                ],
                $user,
            );
        });

        return redirect()
            ->route('inventory.transfers.show', $transfer)
            ->with('success', "Stock transfer {$transfer->transfer_number} received.");
    }

    public function cancelInTransit(
        CancelInTransitStockTransferRequest $request,
        StockTransfer $transfer,
        StockLedgerService $ledger,
    ): RedirectResponse {
        /** @var User $user */
        $user = $request->user();
        $reason = (string) $request->validated('cancellation_reason');

        DB::transaction(function () use ($user, $transfer, $ledger, $reason): void {
            $locked = $this->lockTransfer($transfer);

            if (! $user->canAccessWarehouse((int) $locked->source_warehouse_id)) {
                abort(403);
            }

            if ($locked->status !== StockTransferStatus::Shipped) {
                throw ValidationException::withMessages([
                    'status' => ['Only shipped (in-transit) stock transfers can be cancelled in transit.'],
                ]);
            }

            $items = $locked->items()->get();

            if ($items->isEmpty()) {
                throw ValidationException::withMessages([
                    'items' => ['Stock transfer must contain at least one item.'],
                ]);
            }

            $entries = $items
                ->map(static function (StockTransferItem $item) use ($locked, $user, $reason): StockLedgerEntryData {
                    if ($item->unit_cost === null) {
                        throw ValidationException::withMessages([
                            'items' => ['Shipped transfer item is missing its locked unit cost.'],
                        ]);
                    }

                    return new StockLedgerEntryData(
                        warehouseId: (int) $locked->source_warehouse_id,
                        productId: (int) $item->product_id,
                        movementType: StockMovementType::TransferCancelIn,
                        quantityDelta: (int) $item->quantity,
                        unitCost: bcadd((string) $item->unit_cost, '0', 2),
                        referenceType: 'stock_transfer',
                        referenceId: (int) $locked->id,
                        referenceNumber: $locked->transfer_number,
                        actorId: (int) $user->id,
                        notes: $reason,
                    );
                })
                ->values()
                ->all();

            $ledger->recordMany($entries);

            $locked->update([
                'status' => StockTransferStatus::Cancelled,
                'cancelled_by' => $user->id,
                'cancelled_at' => now(),
                'cancellation_reason' => $reason,
            ]);

            $locked->load(['sourceWarehouse:id,code', 'destinationWarehouse:id,code']);

            AuditLogger::record(
                'StockTransfer',
                'cancelled_in_transit',
                "Cancelled in-transit stock transfer {$locked->transfer_number}.",
                $locked,
                [
                    'transfer_number' => $locked->transfer_number,
                    'source_warehouse' => $locked->sourceWarehouse?->code,
                    'destination_warehouse' => $locked->destinationWarehouse?->code,
                    'items_count' => $items->count(),
                    'cancellation_reason' => $reason,
                ],
                $user,
            );
        });

        return redirect()
            ->route('inventory.transfers.show', $transfer)
            ->with('success', "In-transit stock transfer {$transfer->transfer_number} cancelled and stock returned to source warehouse.");
    }

    private function lockTransfer(StockTransfer $transfer): StockTransfer
    {
        return StockTransfer::query()
            ->whereKey($transfer->id)
            ->lockForUpdate()
            ->firstOrFail();
    }

    /**
     * @param  list<array{product_id: int|string, quantity: int|string, notes?: string|null}>  $items
     */
    private function replaceItems(StockTransfer $transfer, array $items): void
    {
        foreach ($items as $item) {
            $transfer->items()->create([
                'product_id' => (int) $item['product_id'],
                'quantity' => (int) $item['quantity'],
                'unit_cost' => null,
                'notes' => $item['notes'] ?? null,
            ]);
        }
    }

    /**
     * @return array{
     *     sourceWarehouses: array<int, array{id: int, code: string, name: string, is_active: bool}>,
     *     destinationWarehouses: array<int, array{id: int, code: string, name: string, is_active: bool}>,
     *     products: array<int, array{id: int, sku: string, name: string, uom_code: string, is_active: bool}>,
     *     stockByWarehouse: object
     * }
     */
    private function formOptions(User $user, ?StockTransfer $editingTransfer = null): array
    {
        $sourceWarehousesQuery = Warehouse::query()
            ->accessibleBy($user)
            ->where(function ($query) use ($editingTransfer): void {
                $query->where('is_active', true);

                if ($editingTransfer !== null) {
                    $query->orWhere('id', $editingTransfer->source_warehouse_id);
                }
            })
            ->orderBy('code')
            ->get(['id', 'code', 'name', 'is_active']);

        $sourceWarehouses = $sourceWarehousesQuery
            ->map(static fn (Warehouse $warehouse): array => [
                'id' => $warehouse->id,
                'code' => $warehouse->code,
                'name' => $warehouse->name,
                'is_active' => (bool) $warehouse->is_active,
            ])
            ->values()
            ->all();

        $destinationWarehouses = Warehouse::query()
            ->where(function ($query) use ($editingTransfer): void {
                $query->where('is_active', true);

                if ($editingTransfer !== null) {
                    $query->orWhere('id', $editingTransfer->destination_warehouse_id);
                }
            })
            ->orderBy('code')
            ->get(['id', 'code', 'name', 'is_active'])
            ->map(static fn (Warehouse $warehouse): array => [
                'id' => $warehouse->id,
                'code' => $warehouse->code,
                'name' => $warehouse->name,
                'is_active' => (bool) $warehouse->is_active,
            ])
            ->values()
            ->all();

        $existingProductIds = $editingTransfer !== null
            ? $editingTransfer->items->pluck('product_id')->map(static fn (mixed $id): int => (int) $id)->all()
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
            ->get(['id', 'sku', 'name', 'uom_id', 'is_active'])
            ->map(static fn (Product $product): array => [
                'id' => $product->id,
                'sku' => $product->sku,
                'name' => $product->name,
                'uom_code' => $product->uom?->code ?? '',
                'is_active' => (bool) $product->is_active,
            ])
            ->values()
            ->all();

        $sourceIds = $sourceWarehousesQuery->pluck('id')->all();
        $stockMap = [];

        if ($sourceIds !== []) {
            $stocks = InventoryStock::query()
                ->whereIn('warehouse_id', $sourceIds)
                ->get(['warehouse_id', 'product_id', 'qty_on_hand']);

            foreach ($stocks as $stock) {
                $stockMap[(int) $stock->warehouse_id][(int) $stock->product_id] = (int) $stock->qty_on_hand;
            }
        }

        $normalizedStockMap = [];
        foreach ($sourceIds as $warehouseId) {
            $normalizedStockMap[(string) $warehouseId] = (object) ($stockMap[(int) $warehouseId] ?? []);
        }

        return [
            'sourceWarehouses' => $sourceWarehouses,
            'destinationWarehouses' => $destinationWarehouses,
            'products' => $products,
            'stockByWarehouse' => (object) $normalizedStockMap,
        ];
    }
}
