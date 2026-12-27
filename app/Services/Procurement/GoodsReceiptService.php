<?php

namespace App\Services\Procurement;

use App\Enums\GoodsReceiptStatus;
use App\Enums\PurchaseOrderStatus;
use App\Enums\StockMovementType;
use App\Models\GoodsReceipt;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\User;
use App\Services\Inventory\DocumentNumberGenerator;
use App\Services\Inventory\StockLedgerEntryData;
use App\Services\Inventory\StockLedgerService;
use App\Support\AuditLogger;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class GoodsReceiptService
{
    public function __construct(
        private readonly DocumentNumberGenerator $numberGenerator,
        private readonly StockLedgerService $stockLedgerService,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function createDraft(User $actor, array $data): GoodsReceipt
    {
        return DB::transaction(function () use ($actor, $data): GoodsReceipt {
            $po = $this->lockPurchaseOrderById((int) $data['purchase_order_id']);
            $poItems = $this->lockPurchaseOrderItems($po);

            if (! $actor->canAccessWarehouse((int) $po->warehouse_id)) {
                abort(403);
            }

            $this->assertPurchaseOrderReceivable($po);

            $resolvedItems = $this->validateAndResolveItems(array_values($data['items'] ?? []), $poItems);
            $receiptNumber = $this->numberGenerator->generate('GRN');

            $gr = GoodsReceipt::query()->create([
                'receipt_number' => $receiptNumber,
                'purchase_order_id' => $po->id,
                'warehouse_id' => $po->warehouse_id,
                'received_date' => (string) $data['received_date'],
                'supplier_delivery_note' => $this->nullableTrimmed($data['supplier_delivery_note'] ?? null),
                'status' => GoodsReceiptStatus::Draft,
                'notes' => $this->nullableTrimmed($data['notes'] ?? null),
                'created_by' => $actor->id,
            ]);

            $this->insertItems($gr, $resolvedItems);

            AuditLogger::record(
                'GoodsReceipt',
                'created',
                "Created goods receipt draft {$gr->receipt_number} for {$po->po_number}.",
                $gr,
                [
                    'receipt_number' => $gr->receipt_number,
                    'po_number' => $po->po_number,
                    'warehouse' => $this->warehouseCode((int) $gr->warehouse_id),
                    'items_count' => count($resolvedItems),
                ],
                $actor,
            );

            return $gr;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function updateDraft(User $actor, GoodsReceipt $gr, array $data): GoodsReceipt
    {
        return DB::transaction(function () use ($actor, $gr, $data): GoodsReceipt {
            $po = $this->lockPurchaseOrderById((int) $gr->purchase_order_id);
            $poItems = $this->lockPurchaseOrderItems($po);
            $lockedGr = $this->lockGoodsReceipt($gr);

            if (! $actor->canAccessWarehouse((int) $po->warehouse_id) || ! $actor->canAccessWarehouse((int) $lockedGr->warehouse_id)) {
                abort(403);
            }

            if ($lockedGr->status !== GoodsReceiptStatus::Draft) {
                throw ValidationException::withMessages([
                    'status' => ['Only draft goods receipts can be edited.'],
                ]);
            }

            $this->assertPurchaseOrderReceivable($po);

            $resolvedItems = $this->validateAndResolveItems(array_values($data['items'] ?? []), $poItems);

            $lockedGr->update([
                'received_date' => (string) $data['received_date'],
                'supplier_delivery_note' => $this->nullableTrimmed($data['supplier_delivery_note'] ?? null),
                'notes' => $this->nullableTrimmed($data['notes'] ?? null),
            ]);

            $lockedGr->items()->delete();
            $this->insertItems($lockedGr, $resolvedItems);

            AuditLogger::record(
                'GoodsReceipt',
                'updated',
                "Updated goods receipt draft {$lockedGr->receipt_number} for {$po->po_number}.",
                $lockedGr,
                [
                    'receipt_number' => $lockedGr->receipt_number,
                    'po_number' => $po->po_number,
                    'warehouse' => $this->warehouseCode((int) $lockedGr->warehouse_id),
                    'items_count' => count($resolvedItems),
                ],
                $actor,
            );

            return $lockedGr;
        });
    }

    public function cancelDraft(User $actor, GoodsReceipt $gr, ?string $reason = null): GoodsReceipt
    {
        return DB::transaction(function () use ($actor, $gr, $reason): GoodsReceipt {
            $po = $this->lockPurchaseOrderById((int) $gr->purchase_order_id);
            $this->lockPurchaseOrderItems($po);
            $lockedGr = $this->lockGoodsReceipt($gr);

            if (! $actor->canAccessWarehouse((int) $lockedGr->warehouse_id)) {
                abort(403);
            }

            if ($lockedGr->status !== GoodsReceiptStatus::Draft) {
                throw ValidationException::withMessages([
                    'status' => ['Only draft goods receipts can be cancelled via draft cancellation.'],
                ]);
            }

            $normalizedReason = $this->nullableTrimmed($reason);
            $itemsCount = $lockedGr->items()->count();

            $lockedGr->update([
                'status' => GoodsReceiptStatus::Cancelled,
                'cancelled_by' => $actor->id,
                'cancelled_at' => now(),
                'cancellation_reason' => $normalizedReason,
            ]);

            AuditLogger::record(
                'GoodsReceipt',
                'cancelled_draft',
                "Cancelled goods receipt draft {$lockedGr->receipt_number} for {$po->po_number}.",
                $lockedGr,
                [
                    'receipt_number' => $lockedGr->receipt_number,
                    'po_number' => $po->po_number,
                    'warehouse' => $this->warehouseCode((int) $lockedGr->warehouse_id),
                    'items_count' => $itemsCount,
                    'cancellation_reason' => $normalizedReason,
                ],
                $actor,
            );

            return $lockedGr;
        });
    }

    public function post(User $actor, GoodsReceipt $gr): GoodsReceipt
    {
        return DB::transaction(function () use ($actor, $gr): GoodsReceipt {
            $po = $this->lockPurchaseOrderById((int) $gr->purchase_order_id);
            $poItems = $this->lockPurchaseOrderItems($po);
            $lockedGr = $this->lockGoodsReceipt($gr);

            if (! $actor->canAccessWarehouse((int) $po->warehouse_id) || ! $actor->canAccessWarehouse((int) $lockedGr->warehouse_id)) {
                abort(403);
            }

            if ($lockedGr->status !== GoodsReceiptStatus::Draft) {
                throw ValidationException::withMessages([
                    'status' => ['Only draft goods receipts can be posted.'],
                ]);
            }

            $this->assertPurchaseOrderReceivable($po);

            $grItems = $lockedGr->items()->orderBy('id')->get();
            if ($grItems->isEmpty()) {
                throw ValidationException::withMessages([
                    'items' => ['Goods receipt must contain at least one item before posting.'],
                ]);
            }

            $ledgerEntries = [];
            $now = now();
            $note = $lockedGr->supplier_delivery_note !== null
                ? "Goods receipt {$lockedGr->receipt_number} (DN: {$lockedGr->supplier_delivery_note})"
                : "Goods receipt {$lockedGr->receipt_number}";

            foreach ($grItems as $grItem) {
                $poItem = $poItems->get((int) $grItem->purchase_order_item_id);

                if ($poItem === null) {
                    throw ValidationException::withMessages([
                        'items' => ['One or more goods receipt items do not belong to the parent purchase order.'],
                    ]);
                }

                $remaining = (int) $poItem->ordered_qty - (int) $poItem->received_qty;
                if ((int) $grItem->quantity <= 0 || (int) $grItem->quantity > $remaining) {
                    throw ValidationException::withMessages([
                        'items' => [
                            "Quantity {$grItem->quantity} exceeds the remaining receivable quantity ({$remaining}) for purchase order item #{$poItem->id}.",
                        ],
                    ]);
                }

                $poItem->received_qty = (int) $poItem->received_qty + (int) $grItem->quantity;
                $poItem->save();

                $ledgerEntries[] = new StockLedgerEntryData(
                    warehouseId: (int) $lockedGr->warehouse_id,
                    productId: (int) $grItem->product_id,
                    movementType: StockMovementType::GoodsReceiptIn,
                    quantityDelta: (int) $grItem->quantity,
                    unitCost: bcadd((string) $grItem->unit_cost, '0', 2),
                    referenceType: 'goods_receipt',
                    referenceId: (int) $lockedGr->id,
                    referenceNumber: $lockedGr->receipt_number,
                    actorId: $actor->id,
                    notes: $note,
                    occurredAt: $now,
                );
            }

            $allFullyReceived = $poItems->every(
                static fn (PurchaseOrderItem $item): bool => (int) $item->received_qty === (int) $item->ordered_qty,
            );

            $po->status = $allFullyReceived
                ? PurchaseOrderStatus::Received
                : PurchaseOrderStatus::PartiallyReceived;
            $po->save();

            // Canonical Lock Order step 5: StockLedgerService locks inventory_stocks (warehouse_id ASC, product_id ASC).
            // Posting is intentionally allowed even if the supplier or product was deactivated after PO approval.
            $this->stockLedgerService->recordMany($ledgerEntries);

            $lockedGr->update([
                'status' => GoodsReceiptStatus::Posted,
                'posted_by' => $actor->id,
                'posted_at' => $now,
            ]);

            AuditLogger::record(
                'GoodsReceipt',
                'posted',
                "Posted goods receipt {$lockedGr->receipt_number} for {$po->po_number}.",
                $lockedGr,
                [
                    'receipt_number' => $lockedGr->receipt_number,
                    'po_number' => $po->po_number,
                    'warehouse' => $this->warehouseCode((int) $lockedGr->warehouse_id),
                    'items_count' => $grItems->count(),
                ],
                $actor,
            );

            return $lockedGr;
        });
    }

    public function cancelPosted(User $actor, GoodsReceipt $gr, string $reason): GoodsReceipt
    {
        return DB::transaction(function () use ($actor, $gr, $reason): GoodsReceipt {
            $po = $this->lockPurchaseOrderById((int) $gr->purchase_order_id);
            $poItems = $this->lockPurchaseOrderItems($po);
            $lockedGr = $this->lockGoodsReceipt($gr);

            if (! $actor->canAccessWarehouse((int) $po->warehouse_id) || ! $actor->canAccessWarehouse((int) $lockedGr->warehouse_id)) {
                abort(403);
            }

            if ($lockedGr->status !== GoodsReceiptStatus::Posted) {
                throw ValidationException::withMessages([
                    'status' => ['Only posted goods receipts can be cancelled via cancel-posted.'],
                ]);
            }

            if ($po->status === PurchaseOrderStatus::Closed) {
                throw ValidationException::withMessages([
                    'status' => ['Cannot cancel a posted goods receipt on a closed short purchase order.'],
                ]);
            }

            $hasActiveClaim = DB::table('supplier_invoice_goods_receipts')
                ->where('goods_receipt_id', $lockedGr->id)
                ->where('is_active_claim', true)
                ->exists();

            if ($hasActiveClaim) {
                throw ValidationException::withMessages([
                    'status' => ['Cannot cancel a posted goods receipt that is currently claimed by an active supplier invoice.'],
                ]);
            }

            $normalizedReason = trim($reason);
            if ($normalizedReason === '') {
                throw ValidationException::withMessages([
                    'cancellation_reason' => ['The cancellation reason field is required.'],
                ]);
            }

            $grItems = $lockedGr->items()->orderBy('id')->get();
            if ($grItems->isEmpty()) {
                throw ValidationException::withMessages([
                    'items' => ['Goods receipt has no items to reverse.'],
                ]);
            }

            $ledgerEntries = [];
            $now = now();
            $note = "Cancelled posted GR {$lockedGr->receipt_number}: {$normalizedReason}";

            foreach ($grItems as $grItem) {
                $poItem = $poItems->get((int) $grItem->purchase_order_item_id);

                if ($poItem === null || (int) $poItem->received_qty < (int) $grItem->quantity) {
                    throw ValidationException::withMessages([
                        'items' => ['Cannot reverse goods receipt because parent purchase order received quantity is inconsistent.'],
                    ]);
                }

                $ledgerEntries[] = new StockLedgerEntryData(
                    warehouseId: (int) $lockedGr->warehouse_id,
                    productId: (int) $grItem->product_id,
                    movementType: StockMovementType::GoodsReceiptCancelOut,
                    quantityDelta: -((int) $grItem->quantity),
                    unitCost: bcadd((string) $grItem->unit_cost, '0', 2),
                    referenceType: 'goods_receipt',
                    referenceId: (int) $lockedGr->id,
                    referenceNumber: $lockedGr->receipt_number,
                    actorId: $actor->id,
                    notes: $note,
                    occurredAt: $now,
                );
            }

            // True Cost Reversal throws 422 and rolls back the entire transaction if qty < 0 or remaining value < 0.
            $this->stockLedgerService->recordMany($ledgerEntries);

            foreach ($grItems as $grItem) {
                /** @var PurchaseOrderItem $poItem */
                $poItem = $poItems->get((int) $grItem->purchase_order_item_id);
                $poItem->received_qty = (int) $poItem->received_qty - (int) $grItem->quantity;
                $poItem->save();
            }

            $totalReceivedQty = (int) $poItems->sum('received_qty');
            $po->status = $totalReceivedQty === 0
                ? PurchaseOrderStatus::Approved
                : PurchaseOrderStatus::PartiallyReceived;
            $po->save();

            $lockedGr->update([
                'status' => GoodsReceiptStatus::Cancelled,
                'cancelled_by' => $actor->id,
                'cancelled_at' => $now,
                'cancellation_reason' => $normalizedReason,
            ]);

            AuditLogger::record(
                'GoodsReceipt',
                'cancelled_posted',
                "Cancelled posted goods receipt {$lockedGr->receipt_number} for {$po->po_number}.",
                $lockedGr,
                [
                    'receipt_number' => $lockedGr->receipt_number,
                    'po_number' => $po->po_number,
                    'warehouse' => $this->warehouseCode((int) $lockedGr->warehouse_id),
                    'items_count' => $grItems->count(),
                    'cancellation_reason' => $normalizedReason,
                ],
                $actor,
            );

            return $lockedGr;
        });
    }

    private function lockPurchaseOrderById(int $purchaseOrderId): PurchaseOrder
    {
        return PurchaseOrder::query()
            ->whereKey($purchaseOrderId)
            ->lockForUpdate()
            ->firstOrFail();
    }

    /**
     * @return Collection<int, PurchaseOrderItem>
     */
    private function lockPurchaseOrderItems(PurchaseOrder $po): Collection
    {
        return PurchaseOrderItem::query()
            ->where('purchase_order_id', $po->id)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');
    }

    private function lockGoodsReceipt(GoodsReceipt $gr): GoodsReceipt
    {
        return GoodsReceipt::query()
            ->whereKey($gr->id)
            ->lockForUpdate()
            ->firstOrFail();
    }

    private function assertPurchaseOrderReceivable(PurchaseOrder $po): void
    {
        if (! in_array($po->status, [PurchaseOrderStatus::Approved, PurchaseOrderStatus::PartiallyReceived], true)) {
            throw ValidationException::withMessages([
                'purchase_order_id' => ['Goods receipts can only be created, edited, or posted for approved or partially received purchase orders.'],
            ]);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $itemsData
     * @param  Collection<int, PurchaseOrderItem>  $poItems
     * @return list<array{purchase_order_item_id: int, product_id: int, quantity: int, unit_cost: string, notes: ?string}>
     */
    private function validateAndResolveItems(array $itemsData, Collection $poItems): array
    {
        if ($itemsData === []) {
            throw ValidationException::withMessages([
                'items' => ['Goods receipt must contain at least one item.'],
            ]);
        }

        $seen = [];
        $resolved = [];
        $errors = [];

        foreach ($itemsData as $index => $row) {
            $poItemId = (int) ($row['purchase_order_item_id'] ?? 0);
            $quantity = (int) ($row['quantity'] ?? 0);

            if (isset($seen[$poItemId])) {
                $errors["items.{$index}.purchase_order_item_id"] = ['Duplicate purchase order line item in goods receipt.'];

                continue;
            }
            $seen[$poItemId] = true;

            $poItem = $poItems->get($poItemId);
            if ($poItem === null) {
                $errors["items.{$index}.purchase_order_item_id"] = ['Selected item does not belong to the parent purchase order.'];

                continue;
            }

            $remaining = (int) $poItem->ordered_qty - (int) $poItem->received_qty;

            if ($quantity < 1) {
                $errors["items.{$index}.quantity"] = ['Received quantity must be at least 1.'];

                continue;
            }

            if ($quantity > $remaining) {
                $errors["items.{$index}.quantity"] = ["Received quantity ({$quantity}) exceeds the remaining open quantity ({$remaining})."];

                continue;
            }

            // Lock unit_cost strictly to PO item unit_price (DPP pre-tax); ignore any client-supplied value.
            $resolved[] = [
                'purchase_order_item_id' => $poItem->id,
                'product_id' => (int) $poItem->product_id,
                'quantity' => $quantity,
                'unit_cost' => bcadd((string) $poItem->unit_price, '0', 2),
                'notes' => $this->nullableTrimmed($row['notes'] ?? null),
            ];
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $resolved;
    }

    /**
     * @param  list<array{purchase_order_item_id: int, product_id: int, quantity: int, unit_cost: string, notes: ?string}>  $resolvedItems
     */
    private function insertItems(GoodsReceipt $gr, array $resolvedItems): void
    {
        foreach ($resolvedItems as $item) {
            $gr->items()->create($item);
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
