<?php

namespace App\Services\Sales;

use App\Enums\DeliveryOrderStatus;
use App\Enums\SalesOrderStatus;
use App\Enums\StockMovementType;
use App\Models\DeliveryOrder;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Models\User;
use App\Services\Inventory\DocumentNumberGenerator;
use App\Services\Inventory\StockLedgerEntryData;
use App\Services\Inventory\StockLedgerService;
use App\Support\AuditLogger;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

class DeliveryOrderService
{
    public function __construct(
        private readonly DocumentNumberGenerator $numberGenerator,
        private readonly StockLedgerService $stockLedgerService,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function createDraft(User $actor, array $data): DeliveryOrder
    {
        return DB::transaction(function () use ($actor, $data): DeliveryOrder {
            // Canonical lock order: sales_orders -> sales_order_items (id ASC)
            $so = $this->lockSalesOrderById((int) $data['sales_order_id']);
            $soItems = $this->lockSalesOrderItems($so);

            if (! $actor->canAccessWarehouse((int) $so->warehouse_id)) {
                abort(403);
            }

            $this->assertSalesOrderDeliverable($so);

            $resolvedItems = $this->validateAndResolveItems(array_values($data['items'] ?? []), $soItems);
            $deliveryNumber = $this->numberGenerator->generate('DO');

            $do = DeliveryOrder::query()->create([
                'delivery_number' => $deliveryNumber,
                'sales_order_id' => $so->id,
                'warehouse_id' => $so->warehouse_id,
                'delivery_date' => (string) $data['delivery_date'],
                'recipient_name' => $this->nullableTrimmed($data['recipient_name'] ?? null),
                'shipping_address' => $this->nullableTrimmed($data['shipping_address'] ?? null),
                'vehicle_number' => $this->nullableTrimmed($data['vehicle_number'] ?? null),
                'status' => DeliveryOrderStatus::Draft,
                'notes' => $this->nullableTrimmed($data['notes'] ?? null),
                'created_by' => $actor->id,
            ]);

            $this->insertItems($do, $resolvedItems);

            AuditLogger::record(
                'DeliveryOrder',
                'created',
                "Created delivery order draft {$do->delivery_number} for {$so->so_number}.",
                $do,
                [
                    'delivery_number' => $do->delivery_number,
                    'so_number' => $so->so_number,
                    'warehouse' => $this->warehouseCode((int) $do->warehouse_id),
                    'items_count' => count($resolvedItems),
                ],
                $actor,
            );

            return $do;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function updateDraft(User $actor, DeliveryOrder $do, array $data): DeliveryOrder
    {
        return DB::transaction(function () use ($actor, $do, $data): DeliveryOrder {
            // Canonical lock order: sales_orders -> sales_order_items (id ASC) -> delivery_orders
            $so = $this->lockSalesOrderById((int) $do->sales_order_id);
            $soItems = $this->lockSalesOrderItems($so);
            $lockedDo = $this->lockDeliveryOrder($do);

            if (! $actor->canAccessWarehouse((int) $so->warehouse_id) || ! $actor->canAccessWarehouse((int) $lockedDo->warehouse_id)) {
                abort(403);
            }

            if ($lockedDo->status !== DeliveryOrderStatus::Draft) {
                throw ValidationException::withMessages([
                    'status' => ['Only draft delivery orders can be edited.'],
                ]);
            }

            $this->assertSalesOrderDeliverable($so);

            $resolvedItems = $this->validateAndResolveItems(array_values($data['items'] ?? []), $soItems);

            $lockedDo->update([
                'delivery_date' => (string) $data['delivery_date'],
                'recipient_name' => $this->nullableTrimmed($data['recipient_name'] ?? null),
                'shipping_address' => $this->nullableTrimmed($data['shipping_address'] ?? null),
                'vehicle_number' => $this->nullableTrimmed($data['vehicle_number'] ?? null),
                'notes' => $this->nullableTrimmed($data['notes'] ?? null),
            ]);

            $lockedDo->items()->delete();
            $this->insertItems($lockedDo, $resolvedItems);

            AuditLogger::record(
                'DeliveryOrder',
                'updated',
                "Updated delivery order draft {$lockedDo->delivery_number} for {$so->so_number}.",
                $lockedDo,
                [
                    'delivery_number' => $lockedDo->delivery_number,
                    'so_number' => $so->so_number,
                    'warehouse' => $this->warehouseCode((int) $lockedDo->warehouse_id),
                    'items_count' => count($resolvedItems),
                ],
                $actor,
            );

            return $lockedDo;
        });
    }

    public function cancelDraft(User $actor, DeliveryOrder $do, ?string $reason = null): DeliveryOrder
    {
        return DB::transaction(function () use ($actor, $do, $reason): DeliveryOrder {
            // Canonical lock order: sales_orders -> sales_order_items (id ASC) -> delivery_orders
            $so = $this->lockSalesOrderById((int) $do->sales_order_id);
            $this->lockSalesOrderItems($so);
            $lockedDo = $this->lockDeliveryOrder($do);

            if (! $actor->canAccessWarehouse((int) $so->warehouse_id) || ! $actor->canAccessWarehouse((int) $lockedDo->warehouse_id)) {
                abort(403);
            }

            if ($lockedDo->status !== DeliveryOrderStatus::Draft) {
                throw ValidationException::withMessages([
                    'status' => ['Only draft delivery orders can be cancelled via draft cancellation.'],
                ]);
            }

            $normalizedReason = $this->nullableTrimmed($reason);
            $itemsCount = $lockedDo->items()->count();

            $lockedDo->update([
                'status' => DeliveryOrderStatus::Cancelled,
                'cancelled_by' => $actor->id,
                'cancelled_at' => now(),
                'cancellation_reason' => $normalizedReason,
            ]);

            AuditLogger::record(
                'DeliveryOrder',
                'cancelled_draft',
                "Cancelled delivery order draft {$lockedDo->delivery_number} for {$so->so_number}.",
                $lockedDo,
                [
                    'delivery_number' => $lockedDo->delivery_number,
                    'so_number' => $so->so_number,
                    'warehouse' => $this->warehouseCode((int) $lockedDo->warehouse_id),
                    'items_count' => $itemsCount,
                    'cancellation_reason' => $normalizedReason,
                ],
                $actor,
            );

            return $lockedDo;
        });
    }

    public function post(User $actor, DeliveryOrder $do): DeliveryOrder
    {
        return DB::transaction(function () use ($actor, $do): DeliveryOrder {
            // Canonical lock order: sales_orders -> sales_order_items (id ASC) -> delivery_orders -> inventory_stocks
            $so = $this->lockSalesOrderById((int) $do->sales_order_id);
            $soItems = $this->lockSalesOrderItems($so);
            $lockedDo = $this->lockDeliveryOrder($do);

            if (! $actor->canAccessWarehouse((int) $so->warehouse_id) || ! $actor->canAccessWarehouse((int) $lockedDo->warehouse_id)) {
                abort(403);
            }

            if ($lockedDo->status !== DeliveryOrderStatus::Draft) {
                throw ValidationException::withMessages([
                    'status' => ['Only draft delivery orders can be posted.'],
                ]);
            }

            $this->assertSalesOrderDeliverable($so);

            $doItems = $lockedDo->items()->orderBy('id')->get()->values();
            if ($doItems->isEmpty()) {
                throw ValidationException::withMessages([
                    'items' => ['Delivery order must contain at least one item before posting.'],
                ]);
            }

            $ledgerEntries = [];
            $now = now();
            $note = "Delivery order {$lockedDo->delivery_number} for {$so->so_number}";

            foreach ($doItems as $doItem) {
                $soItem = $soItems->get((int) $doItem->sales_order_item_id);

                if ($soItem === null) {
                    throw ValidationException::withMessages([
                        'items' => ['One or more delivery order items do not belong to the parent sales order.'],
                    ]);
                }

                $remaining = (int) $soItem->ordered_qty - (int) $soItem->delivered_qty;
                if ((int) $doItem->quantity <= 0 || (int) $doItem->quantity > $remaining) {
                    throw ValidationException::withMessages([
                        'items' => [
                            "Quantity {$doItem->quantity} exceeds the remaining deliverable quantity ({$remaining}) for sales order item #{$soItem->id}.",
                        ],
                    ]);
                }

                $ledgerEntries[] = new StockLedgerEntryData(
                    warehouseId: (int) $lockedDo->warehouse_id,
                    productId: (int) $doItem->product_id,
                    movementType: StockMovementType::DeliveryOrderOut,
                    quantityDelta: -((int) $doItem->quantity),
                    unitCost: null,
                    referenceType: 'delivery_order',
                    referenceId: (int) $lockedDo->id,
                    referenceNumber: $lockedDo->delivery_number,
                    actorId: $actor->id,
                    notes: $note,
                    occurredAt: $now,
                );
            }

            // Posting is intentionally allowed even if the customer or product was deactivated after SO confirmation (Spec §5.2 #5).
            // StockLedgerService locks inventory_stocks sorted by (warehouse_id ASC, product_id ASC) and returns movements in input order.
            $movements = $this->stockLedgerService->recordMany($ledgerEntries);

            foreach ($doItems as $index => $doItem) {
                // '0.00' is a valid COGS snapshot for zero-cost opening stock and must not be rejected.
                $doItem->unit_cost = bcadd((string) $movements[$index]->unit_cost, '0', 2);
                $doItem->save();

                /** @var SalesOrderItem $soItem */
                $soItem = $soItems->get((int) $doItem->sales_order_item_id);
                $soItem->delivered_qty = (int) $soItem->delivered_qty + (int) $doItem->quantity;
                $soItem->save();
            }

            $allFullyDelivered = $soItems->every(
                static fn (SalesOrderItem $item): bool => (int) $item->delivered_qty === (int) $item->ordered_qty,
            );

            $so->status = $allFullyDelivered
                ? SalesOrderStatus::Delivered
                : SalesOrderStatus::PartiallyDelivered;
            $so->save();

            $lockedDo->update([
                'status' => DeliveryOrderStatus::Posted,
                'posted_by' => $actor->id,
                'posted_at' => $now,
            ]);

            AuditLogger::record(
                'DeliveryOrder',
                'posted',
                "Posted delivery order {$lockedDo->delivery_number} for {$so->so_number}.",
                $lockedDo,
                [
                    'delivery_number' => $lockedDo->delivery_number,
                    'so_number' => $so->so_number,
                    'warehouse' => $this->warehouseCode((int) $lockedDo->warehouse_id),
                    'items_count' => $doItems->count(),
                ],
                $actor,
            );

            return $lockedDo;
        });
    }

    public function cancelPosted(User $actor, DeliveryOrder $do, string $reason): DeliveryOrder
    {
        return DB::transaction(function () use ($actor, $do, $reason): DeliveryOrder {
            // Canonical lock order: sales_orders -> sales_order_items (id ASC) -> delivery_orders -> inventory_stocks
            $so = $this->lockSalesOrderById((int) $do->sales_order_id);
            $soItems = $this->lockSalesOrderItems($so);
            $lockedDo = $this->lockDeliveryOrder($do);

            if (! $actor->canAccessWarehouse((int) $so->warehouse_id) || ! $actor->canAccessWarehouse((int) $lockedDo->warehouse_id)) {
                abort(403);
            }

            // Guard 1: Delivery order must be posted.
            if ($lockedDo->status !== DeliveryOrderStatus::Posted) {
                throw ValidationException::withMessages([
                    'status' => ['Only posted delivery orders can be cancelled via cancel-posted.'],
                ]);
            }

            // Guard 2: Parent sales order must not be closed short.
            if ($so->status === SalesOrderStatus::Closed) {
                throw ValidationException::withMessages([
                    'status' => ['Cannot cancel a posted delivery order on a closed short sales order.'],
                ]);
            }

            // Guard 3: Delivery order must not have an active claim from any sales invoice (draft or posted).
            $hasActiveClaim = DB::table('sales_invoice_delivery_orders')
                ->where('delivery_order_id', $lockedDo->id)
                ->where('is_active_claim', true)
                ->exists();

            if ($hasActiveClaim) {
                throw ValidationException::withMessages([
                    'status' => ['Cannot cancel a posted delivery order that is actively linked to a sales invoice. Cancel or void the invoice first.'],
                ]);
            }

            // Guard 4: Mandatory cancellation reason.
            $normalizedReason = trim($reason);
            if ($normalizedReason === '') {
                throw ValidationException::withMessages([
                    'cancellation_reason' => ['The cancellation reason field is required.'],
                ]);
            }

            $doItems = $lockedDo->items()->orderBy('id')->get();
            if ($doItems->isEmpty()) {
                throw ValidationException::withMessages([
                    'items' => ['Delivery order has no items to reverse.'],
                ]);
            }

            $ledgerEntries = [];
            $now = now();
            $note = "Cancelled posted DO {$lockedDo->delivery_number}: {$normalizedReason}";

            foreach ($doItems as $doItem) {
                $soItem = $soItems->get((int) $doItem->sales_order_item_id);

                if ($soItem === null || (int) $soItem->delivered_qty < (int) $doItem->quantity) {
                    throw ValidationException::withMessages([
                        'items' => ['Cannot reverse delivery order because parent sales order delivered quantity is inconsistent.'],
                    ]);
                }

                if ($doItem->unit_cost === null) {
                    throw new LogicException("Posted delivery order item #{$doItem->id} is missing its unit_cost snapshot.");
                }

                $ledgerEntries[] = new StockLedgerEntryData(
                    warehouseId: (int) $lockedDo->warehouse_id,
                    productId: (int) $doItem->product_id,
                    movementType: StockMovementType::DeliveryOrderCancelIn,
                    quantityDelta: (int) $doItem->quantity,
                    // '0.00' is permitted for delivery_order_cancel_in (weighted average reversal of zero-cost stock).
                    unitCost: bcadd((string) $doItem->unit_cost, '0', 2),
                    referenceType: 'delivery_order',
                    referenceId: (int) $lockedDo->id,
                    referenceNumber: $lockedDo->delivery_number,
                    actorId: $actor->id,
                    notes: $note,
                    occurredAt: $now,
                );
            }

            $this->stockLedgerService->recordMany($ledgerEntries);

            foreach ($doItems as $doItem) {
                /** @var SalesOrderItem $soItem */
                $soItem = $soItems->get((int) $doItem->sales_order_item_id);
                $soItem->delivered_qty = (int) $soItem->delivered_qty - (int) $doItem->quantity;
                $soItem->save();
            }

            $totalDeliveredQty = (int) $soItems->sum('delivered_qty');
            $so->status = $totalDeliveredQty === 0
                ? SalesOrderStatus::Confirmed
                : SalesOrderStatus::PartiallyDelivered;
            $so->save();

            $lockedDo->update([
                'status' => DeliveryOrderStatus::Cancelled,
                'cancelled_by' => $actor->id,
                'cancelled_at' => $now,
                'cancellation_reason' => $normalizedReason,
            ]);

            AuditLogger::record(
                'DeliveryOrder',
                'cancelled_posted',
                "Cancelled posted delivery order {$lockedDo->delivery_number} for {$so->so_number}.",
                $lockedDo,
                [
                    'delivery_number' => $lockedDo->delivery_number,
                    'so_number' => $so->so_number,
                    'warehouse' => $this->warehouseCode((int) $lockedDo->warehouse_id),
                    'items_count' => $doItems->count(),
                    'cancellation_reason' => $normalizedReason,
                ],
                $actor,
            );

            return $lockedDo;
        });
    }

    private function lockSalesOrderById(int $salesOrderId): SalesOrder
    {
        return SalesOrder::query()
            ->whereKey($salesOrderId)
            ->lockForUpdate()
            ->firstOrFail();
    }

    /**
     * @return Collection<int, SalesOrderItem>
     */
    private function lockSalesOrderItems(SalesOrder $so): Collection
    {
        return SalesOrderItem::query()
            ->where('sales_order_id', $so->id)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');
    }

    private function lockDeliveryOrder(DeliveryOrder $do): DeliveryOrder
    {
        return DeliveryOrder::query()
            ->whereKey($do->id)
            ->lockForUpdate()
            ->firstOrFail();
    }

    private function assertSalesOrderDeliverable(SalesOrder $so): void
    {
        if (! in_array($so->status, [SalesOrderStatus::Confirmed, SalesOrderStatus::PartiallyDelivered], true)) {
            throw ValidationException::withMessages([
                'sales_order_id' => ['Delivery orders can only be created, edited, or posted for confirmed or partially delivered sales orders.'],
            ]);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $itemsData
     * @param  Collection<int, SalesOrderItem>  $soItems
     * @return list<array{sales_order_item_id: int, product_id: int, quantity: int, unit_cost: null, notes: ?string}>
     */
    private function validateAndResolveItems(array $itemsData, Collection $soItems): array
    {
        if ($itemsData === []) {
            throw ValidationException::withMessages([
                'items' => ['Delivery order must contain at least one item.'],
            ]);
        }

        $seen = [];
        $resolved = [];
        $errors = [];

        foreach ($itemsData as $index => $row) {
            $soItemId = (int) ($row['sales_order_item_id'] ?? 0);
            $quantity = (int) ($row['quantity'] ?? 0);

            if (isset($seen[$soItemId])) {
                $errors["items.{$index}.sales_order_item_id"] = ['Duplicate sales order line item in delivery order.'];

                continue;
            }
            $seen[$soItemId] = true;

            $soItem = $soItems->get($soItemId);
            if ($soItem === null) {
                $errors["items.{$index}.sales_order_item_id"] = ['Selected item does not belong to the parent sales order.'];

                continue;
            }

            $remaining = (int) $soItem->ordered_qty - (int) $soItem->delivered_qty;

            if ($quantity < 1) {
                $errors["items.{$index}.quantity"] = ['Delivery quantity must be at least 1.'];

                continue;
            }

            if ($quantity > $remaining) {
                $errors["items.{$index}.quantity"] = ["Delivery quantity ({$quantity}) exceeds the remaining deliverable quantity ({$remaining})."];

                continue;
            }

            // unit_cost is always null on draft and snapshotted strictly from StockLedgerService on post().
            $resolved[] = [
                'sales_order_item_id' => $soItem->id,
                'product_id' => (int) $soItem->product_id,
                'quantity' => $quantity,
                'unit_cost' => null,
                'notes' => $this->nullableTrimmed($row['notes'] ?? null),
            ];
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $resolved;
    }

    /**
     * @param  list<array{sales_order_item_id: int, product_id: int, quantity: int, unit_cost: null, notes: ?string}>  $resolvedItems
     */
    private function insertItems(DeliveryOrder $do, array $resolvedItems): void
    {
        foreach ($resolvedItems as $item) {
            $do->items()->create($item);
        }
    }

    private function warehouseCode(int $warehouseId): string
    {
        return (string) (DB::table('warehouses')->where('id', $warehouseId)->value('code') ?? "#{$warehouseId}");
    }

    private function nullableTrimmed(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }
}
