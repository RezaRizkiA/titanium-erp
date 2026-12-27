<?php

namespace App\Services\Procurement;

use App\Enums\GoodsReceiptStatus;
use App\Enums\PurchaseOrderStatus;
use App\Models\GoodsReceipt;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\Supplier;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Inventory\DocumentNumberGenerator;
use App\Support\AuditLogger;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PurchaseOrderService
{
    private const MAX_DECIMAL_15_2 = '9999999999999.99';

    public function __construct(
        private readonly DocumentNumberGenerator $numberGenerator,
    ) {}

    /**
     * Calculate exact line totals, subtotal (DPP), tax amount (PPN), and grand total using bcmath half-up rounding.
     *
     * @param  list<array{ordered_qty: int|string, unit_price: int|float|string}>  $lines
     * @return array{subtotal: string, tax_amount: string, grand_total: string, lines: list<array{line_total: string}>}
     */
    public static function calculateTotals(array $lines, string $taxRate): array
    {
        $subtotal = '0.00';
        $calculatedLines = [];

        foreach ($lines as $line) {
            $orderedQty = (string) (int) $line['ordered_qty'];
            $unitPrice = self::roundHalfUp(trim((string) $line['unit_price']), 2);
            $lineTotal = self::roundHalfUp(bcmul($orderedQty, $unitPrice, 6), 2);
            $subtotal = bcadd($subtotal, $lineTotal, 2);
            $calculatedLines[] = ['line_total' => $lineTotal];
        }

        $normalizedTaxRate = self::roundHalfUp(trim($taxRate), 2);
        $subtotalCents = bcmul($subtotal, '100', 0);
        $taxRateBasisPoints = bcmul($normalizedTaxRate, '100', 0);
        $numerator = bcmul($subtotalCents, $taxRateBasisPoints, 0);
        $quotient = bcdiv($numerator, '10000', 0);
        $remainder = bcmod($numerator, '10000', 0);

        if (bccomp(bcmul($remainder, '2', 0), '10000', 0) >= 0) {
            $quotient = bcadd($quotient, '1', 0);
        }

        $taxAmount = bcdiv($quotient, '100', 2);
        $grandTotal = bcadd($subtotal, $taxAmount, 2);

        return [
            'subtotal' => $subtotal,
            'tax_amount' => $taxAmount,
            'grand_total' => $grandTotal,
            'lines' => $calculatedLines,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function createDraft(User $actor, array $data): PurchaseOrder
    {
        $warehouseId = (int) $data['warehouse_id'];

        if (! $actor->canAccessWarehouse($warehouseId)) {
            abort(403);
        }

        return DB::transaction(function () use ($actor, $data, $warehouseId): PurchaseOrder {
            $supplierId = (int) $data['supplier_id'];
            $itemsData = array_values($data['items'] ?? []);

            $supplier = $this->requireActiveSupplier($supplierId);
            $this->requireActiveWarehouse($warehouseId);
            $this->requireActiveProducts($this->extractProductIds($itemsData));

            $taxRate = self::roundHalfUp(trim((string) $data['tax_rate']), 2);
            $totals = self::calculateTotals($itemsData, $taxRate);
            $this->assertTotalsWithinDecimalRange($totals);
            $poNumber = $this->numberGenerator->generate('PO');

            $po = PurchaseOrder::query()->create([
                'po_number' => $poNumber,
                'supplier_id' => $supplier->id,
                'warehouse_id' => $warehouseId,
                'order_date' => (string) $data['order_date'],
                'expected_delivery_date' => $this->nullableTrimmed($data['expected_delivery_date'] ?? null),
                'payment_terms_days' => (int) $supplier->payment_terms_days,
                'tax_rate' => $taxRate,
                'subtotal' => $totals['subtotal'],
                'tax_amount' => $totals['tax_amount'],
                'grand_total' => $totals['grand_total'],
                'status' => PurchaseOrderStatus::Draft,
                'notes' => $this->nullableTrimmed($data['notes'] ?? null),
                'created_by' => $actor->id,
            ]);

            $this->insertItems($po, $itemsData, $totals['lines']);

            AuditLogger::record(
                'PurchaseOrder',
                'created',
                "Created purchase order draft {$po->po_number}.",
                $po,
                [
                    'po_number' => $po->po_number,
                    'supplier_id' => $po->supplier_id,
                    'warehouse_id' => $po->warehouse_id,
                    'payment_terms_days' => $po->payment_terms_days,
                    'tax_rate' => (string) $po->tax_rate,
                    'grand_total' => (string) $po->grand_total,
                    'items_count' => count($itemsData),
                ],
                $actor,
            );

            return $po;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function updateDraft(User $actor, PurchaseOrder $po, array $data): PurchaseOrder
    {
        return DB::transaction(function () use ($actor, $po, $data): PurchaseOrder {
            $locked = $this->lockPurchaseOrder($po);
            $this->lockItems($locked);

            $newWarehouseId = (int) $data['warehouse_id'];

            if (! $actor->canAccessWarehouse((int) $locked->warehouse_id) || ! $actor->canAccessWarehouse($newWarehouseId)) {
                abort(403);
            }

            if ($locked->status !== PurchaseOrderStatus::Draft) {
                throw ValidationException::withMessages([
                    'status' => ['Only draft purchase orders can be edited.'],
                ]);
            }

            $newSupplierId = (int) $data['supplier_id'];
            $itemsData = array_values($data['items'] ?? []);

            $supplier = $this->requireActiveSupplier($newSupplierId);
            $this->requireActiveWarehouse($newWarehouseId);
            $this->requireActiveProducts($this->extractProductIds($itemsData));

            $paymentTermsDays = (int) $locked->supplier_id !== $newSupplierId
                ? (int) $supplier->payment_terms_days
                : (int) $locked->payment_terms_days;

            $taxRate = self::roundHalfUp(trim((string) $data['tax_rate']), 2);
            $totals = self::calculateTotals($itemsData, $taxRate);
            $this->assertTotalsWithinDecimalRange($totals);

            $locked->update([
                'supplier_id' => $supplier->id,
                'warehouse_id' => $newWarehouseId,
                'order_date' => (string) $data['order_date'],
                'expected_delivery_date' => $this->nullableTrimmed($data['expected_delivery_date'] ?? null),
                'payment_terms_days' => $paymentTermsDays,
                'tax_rate' => $taxRate,
                'subtotal' => $totals['subtotal'],
                'tax_amount' => $totals['tax_amount'],
                'grand_total' => $totals['grand_total'],
                'notes' => $this->nullableTrimmed($data['notes'] ?? null),
            ]);

            $locked->items()->delete();
            $this->insertItems($locked, $itemsData, $totals['lines']);

            AuditLogger::record(
                'PurchaseOrder',
                'updated',
                "Updated purchase order draft {$locked->po_number}.",
                $locked,
                [
                    'po_number' => $locked->po_number,
                    'supplier_id' => $locked->supplier_id,
                    'warehouse_id' => $locked->warehouse_id,
                    'payment_terms_days' => $locked->payment_terms_days,
                    'tax_rate' => (string) $locked->tax_rate,
                    'grand_total' => (string) $locked->grand_total,
                    'items_count' => count($itemsData),
                ],
                $actor,
            );

            return $locked;
        });
    }

    public function submit(User $actor, PurchaseOrder $po): PurchaseOrder
    {
        return DB::transaction(function () use ($actor, $po): PurchaseOrder {
            $locked = $this->lockPurchaseOrder($po);
            $items = $this->lockItems($locked);

            if (! $actor->canAccessWarehouse((int) $locked->warehouse_id)) {
                abort(403);
            }

            if ($locked->status !== PurchaseOrderStatus::Draft) {
                throw ValidationException::withMessages([
                    'status' => ['Only draft purchase orders can be submitted for approval.'],
                ]);
            }

            $this->requireActiveSupplier((int) $locked->supplier_id, 'submit');
            $this->requireActiveWarehouse((int) $locked->warehouse_id, 'submit');
            $this->requireActiveItems($items, 'submit');

            $locked->update([
                'status' => PurchaseOrderStatus::PendingApproval,
                'submitted_by' => $actor->id,
                'submitted_at' => now(),
            ]);

            AuditLogger::record(
                'PurchaseOrder',
                'submitted',
                "Submitted purchase order {$locked->po_number} for approval.",
                $locked,
                [
                    'po_number' => $locked->po_number,
                    'items_count' => $items->count(),
                    'grand_total' => (string) $locked->grand_total,
                ],
                $actor,
            );

            return $locked;
        });
    }

    public function cancelDraft(User $actor, PurchaseOrder $po, ?string $reason = null): PurchaseOrder
    {
        return DB::transaction(function () use ($actor, $po, $reason): PurchaseOrder {
            $locked = $this->lockPurchaseOrder($po);

            if (! $actor->canAccessWarehouse((int) $locked->warehouse_id)) {
                abort(403);
            }

            if ($locked->status !== PurchaseOrderStatus::Draft) {
                throw ValidationException::withMessages([
                    'status' => ['Only draft purchase orders can be cancelled via cancel-draft.'],
                ]);
            }

            $normalizedReason = $this->nullableTrimmed($reason);

            $locked->update([
                'status' => PurchaseOrderStatus::Cancelled,
                'cancelled_by' => $actor->id,
                'cancelled_at' => now(),
                'cancellation_reason' => $normalizedReason,
            ]);

            AuditLogger::record(
                'PurchaseOrder',
                'cancelled_draft',
                "Cancelled purchase order draft {$locked->po_number}.",
                $locked,
                [
                    'po_number' => $locked->po_number,
                    'cancellation_reason' => $normalizedReason,
                ],
                $actor,
            );

            return $locked;
        });
    }

    public function approve(User $actor, PurchaseOrder $po): PurchaseOrder
    {
        return DB::transaction(function () use ($actor, $po): PurchaseOrder {
            $locked = $this->lockPurchaseOrder($po);
            $items = $this->lockItems($locked);

            if (! $actor->canAccessWarehouse((int) $locked->warehouse_id)) {
                abort(403);
            }

            if ($locked->status !== PurchaseOrderStatus::PendingApproval) {
                throw ValidationException::withMessages([
                    'status' => ['Only purchase orders pending approval can be approved.'],
                ]);
            }

            $this->requireActiveSupplier((int) $locked->supplier_id, 'approve');
            $this->requireActiveWarehouse((int) $locked->warehouse_id, 'approve');
            $this->requireActiveItems($items, 'approve');

            $locked->update([
                'status' => PurchaseOrderStatus::Approved,
                'approved_by' => $actor->id,
                'approved_at' => now(),
            ]);

            AuditLogger::record(
                'PurchaseOrder',
                'approved',
                "Approved purchase order {$locked->po_number}.",
                $locked,
                [
                    'po_number' => $locked->po_number,
                    'grand_total' => (string) $locked->grand_total,
                ],
                $actor,
            );

            return $locked;
        });
    }

    public function reject(User $actor, PurchaseOrder $po, string $reason): PurchaseOrder
    {
        return DB::transaction(function () use ($actor, $po, $reason): PurchaseOrder {
            $locked = $this->lockPurchaseOrder($po);

            if (! $actor->canAccessWarehouse((int) $locked->warehouse_id)) {
                abort(403);
            }

            if ($locked->status !== PurchaseOrderStatus::PendingApproval) {
                throw ValidationException::withMessages([
                    'status' => ['Only purchase orders pending approval can be rejected.'],
                ]);
            }

            $normalizedReason = trim($reason);
            if ($normalizedReason === '') {
                throw ValidationException::withMessages([
                    'rejection_reason' => ['The rejection reason field is required.'],
                ]);
            }

            $locked->update([
                'status' => PurchaseOrderStatus::Rejected,
                'rejected_by' => $actor->id,
                'rejected_at' => now(),
                'rejection_reason' => $normalizedReason,
            ]);

            AuditLogger::record(
                'PurchaseOrder',
                'rejected',
                "Rejected purchase order {$locked->po_number}.",
                $locked,
                [
                    'po_number' => $locked->po_number,
                    'rejection_reason' => $normalizedReason,
                ],
                $actor,
            );

            return $locked;
        });
    }

    public function cancel(User $actor, PurchaseOrder $po, string $reason): PurchaseOrder
    {
        return DB::transaction(function () use ($actor, $po, $reason): PurchaseOrder {
            $locked = $this->lockPurchaseOrder($po);
            $items = $this->lockItems($locked);
            $hasDraftGoodsReceipt = $this->hasDraftGoodsReceiptLocked($locked);

            if (! $actor->canAccessWarehouse((int) $locked->warehouse_id)) {
                abort(403);
            }

            if ($locked->status !== PurchaseOrderStatus::Approved) {
                throw ValidationException::withMessages([
                    'status' => ['Only approved purchase orders can be cancelled.'],
                ]);
            }

            $normalizedReason = trim($reason);
            if ($normalizedReason === '') {
                throw ValidationException::withMessages([
                    'cancellation_reason' => ['The cancellation reason field is required.'],
                ]);
            }

            $totalReceivedQty = (int) $items->sum('received_qty');
            if ($totalReceivedQty > 0) {
                throw ValidationException::withMessages([
                    'status' => ['Cannot cancel a purchase order that already has received quantities.'],
                ]);
            }

            if ($hasDraftGoodsReceipt) {
                throw ValidationException::withMessages([
                    'status' => ['Cannot cancel a purchase order while a draft goods receipt exists. Cancel the draft goods receipt first.'],
                ]);
            }

            $locked->update([
                'status' => PurchaseOrderStatus::Cancelled,
                'cancelled_by' => $actor->id,
                'cancelled_at' => now(),
                'cancellation_reason' => $normalizedReason,
            ]);

            AuditLogger::record(
                'PurchaseOrder',
                'cancelled',
                "Cancelled approved purchase order {$locked->po_number}.",
                $locked,
                [
                    'po_number' => $locked->po_number,
                    'cancellation_reason' => $normalizedReason,
                ],
                $actor,
            );

            return $locked;
        });
    }

    public function closeShort(User $actor, PurchaseOrder $po, string $reason): PurchaseOrder
    {
        return DB::transaction(function () use ($actor, $po, $reason): PurchaseOrder {
            $locked = $this->lockPurchaseOrder($po);
            $items = $this->lockItems($locked);
            $hasDraftGoodsReceipt = $this->hasDraftGoodsReceiptLocked($locked);

            if (! $actor->canAccessWarehouse((int) $locked->warehouse_id)) {
                abort(403);
            }

            if ($locked->status !== PurchaseOrderStatus::PartiallyReceived) {
                throw ValidationException::withMessages([
                    'status' => ['Only partially received purchase orders can be closed short.'],
                ]);
            }

            $normalizedReason = trim($reason);
            if ($normalizedReason === '') {
                throw ValidationException::withMessages([
                    'close_reason' => ['The close reason field is required.'],
                ]);
            }

            if ($hasDraftGoodsReceipt) {
                throw ValidationException::withMessages([
                    'status' => ['Cannot close short a purchase order while a draft goods receipt exists. Cancel the draft goods receipt first.'],
                ]);
            }

            $locked->update([
                'status' => PurchaseOrderStatus::Closed,
                'closed_by' => $actor->id,
                'closed_at' => now(),
                'close_reason' => $normalizedReason,
            ]);

            AuditLogger::record(
                'PurchaseOrder',
                'closed',
                "Closed short purchase order {$locked->po_number}.",
                $locked,
                [
                    'po_number' => $locked->po_number,
                    'close_reason' => $normalizedReason,
                    'total_ordered_qty' => (int) $items->sum('ordered_qty'),
                    'total_received_qty' => (int) $items->sum('received_qty'),
                ],
                $actor,
            );

            return $locked;
        });
    }

    private function lockPurchaseOrder(PurchaseOrder $po): PurchaseOrder
    {
        return PurchaseOrder::query()
            ->whereKey($po->id)
            ->lockForUpdate()
            ->firstOrFail();
    }

    /**
     * @return Collection<int, PurchaseOrderItem>
     */
    private function lockItems(PurchaseOrder $po): Collection
    {
        return PurchaseOrderItem::query()
            ->where('purchase_order_id', $po->id)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }

    private function hasDraftGoodsReceiptLocked(PurchaseOrder $po): bool
    {
        return GoodsReceipt::query()
            ->where('purchase_order_id', $po->id)
            ->where('status', GoodsReceiptStatus::Draft->value)
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id'])
            ->isNotEmpty();
    }

    private function requireActiveSupplier(int $supplierId, string $action = 'save'): Supplier
    {
        $supplier = Supplier::query()->whereKey($supplierId)->first();

        if ($supplier === null || ! $supplier->is_active) {
            throw ValidationException::withMessages([
                'supplier_id' => ["Cannot {$action} purchase order because the selected supplier is inactive."],
            ]);
        }

        return $supplier;
    }

    private function requireActiveWarehouse(int $warehouseId, string $action = 'save'): Warehouse
    {
        $warehouse = Warehouse::query()->whereKey($warehouseId)->first();

        if ($warehouse === null || ! $warehouse->is_active) {
            throw ValidationException::withMessages([
                'warehouse_id' => ["Cannot {$action} purchase order because the selected warehouse is inactive."],
            ]);
        }

        return $warehouse;
    }

    /**
     * @param  list<int>  $productIds
     */
    private function requireActiveProducts(array $productIds): void
    {
        if ($productIds === []) {
            throw ValidationException::withMessages([
                'items' => ['Purchase order must contain at least one item.'],
            ]);
        }

        $activeCount = Product::query()
            ->whereIn('id', $productIds)
            ->where('is_active', true)
            ->count();

        if ($activeCount !== count(array_unique($productIds))) {
            throw ValidationException::withMessages([
                'items' => ['All selected products must be active.'],
            ]);
        }
    }

    /**
     * @param  Collection<int, PurchaseOrderItem>  $items
     */
    private function requireActiveItems(Collection $items, string $action): void
    {
        if ($items->isEmpty()) {
            throw ValidationException::withMessages([
                'items' => ['Purchase order must contain at least one item.'],
            ]);
        }

        $items->load('product:id,sku,is_active');

        $inactiveSkus = $items
            ->filter(static fn (PurchaseOrderItem $item): bool => $item->product === null || ! $item->product->is_active)
            ->map(static fn (PurchaseOrderItem $item): string => $item->product?->sku ?? "#{$item->product_id}")
            ->values()
            ->all();

        if ($inactiveSkus !== []) {
            throw ValidationException::withMessages([
                'items' => ["Cannot {$action} purchase order containing inactive product(s): ".implode(', ', $inactiveSkus).'.'],
            ]);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $itemsData
     * @param  list<array{line_total: string}>  $calculatedLines
     */
    private function insertItems(PurchaseOrder $po, array $itemsData, array $calculatedLines): void
    {
        foreach ($itemsData as $index => $item) {
            $unitPrice = self::roundHalfUp(trim((string) $item['unit_price']), 2);

            if (bccomp($unitPrice, '0', 2) <= 0) {
                throw ValidationException::withMessages([
                    "items.{$index}.unit_price" => ['Unit price must be greater than zero.'],
                ]);
            }

            $po->items()->create([
                'product_id' => (int) $item['product_id'],
                'ordered_qty' => (int) $item['ordered_qty'],
                'received_qty' => 0,
                'unit_price' => $unitPrice,
                'line_total' => $calculatedLines[$index]['line_total'],
                'notes' => $this->nullableTrimmed($item['notes'] ?? null),
            ]);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $itemsData
     * @return list<int>
     */
    private function extractProductIds(array $itemsData): array
    {
        return array_values(array_unique(array_map(
            static fn (array $item): int => (int) $item['product_id'],
            $itemsData,
        )));
    }

    private function nullableTrimmed(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }

    /**
     * @param  array{subtotal: string, tax_amount: string, grand_total: string, lines: list<array{line_total: string}>}  $totals
     */
    private function assertTotalsWithinDecimalRange(array $totals): void
    {
        $errors = [];

        foreach ($totals['lines'] as $index => $line) {
            if (bccomp($line['line_total'], self::MAX_DECIMAL_15_2, 2) > 0) {
                $errors["items.{$index}.unit_price"] = [
                    'Line total exceeds the maximum supported amount of '.self::MAX_DECIMAL_15_2.'.',
                ];
            }
        }

        if (bccomp($totals['subtotal'], self::MAX_DECIMAL_15_2, 2) > 0) {
            $errors['items'] = [
                'Order subtotal exceeds the maximum supported amount of '.self::MAX_DECIMAL_15_2.'.',
            ];
        }

        if (bccomp($totals['tax_amount'], self::MAX_DECIMAL_15_2, 2) > 0) {
            $errors['tax_rate'] = [
                'Calculated tax amount exceeds the maximum supported amount of '.self::MAX_DECIMAL_15_2.'.',
            ];
        }

        if (bccomp($totals['grand_total'], self::MAX_DECIMAL_15_2, 2) > 0) {
            $errors['items'][] = 'Order grand total exceeds the maximum supported amount of '.self::MAX_DECIMAL_15_2.'.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    private static function roundHalfUp(string $value, int $scale = 2): string
    {
        $negative = str_starts_with($value, '-');
        $abs = $negative ? substr($value, 1) : $value;

        $dotPos = strpos($abs, '.');
        if ($dotPos === false) {
            return ($negative ? '-' : '').bcadd($abs, '0', $scale);
        }

        $fracLen = strlen($abs) - $dotPos - 1;
        if ($fracLen <= $scale) {
            return ($negative ? '-' : '').bcadd($abs, '0', $scale);
        }

        $truncated = bcadd($abs, '0', $scale);
        $firstExtra = (int) $abs[$dotPos + 1 + $scale];

        if ($firstExtra >= 5) {
            $increment = $scale === 0 ? '1' : '0.'.str_repeat('0', $scale - 1).'1';
            $rounded = bcadd($truncated, $increment, $scale);
        } else {
            $rounded = $truncated;
        }

        if ($negative && bccomp($rounded, '0', $scale) !== 0) {
            return '-'.$rounded;
        }

        return $rounded;
    }
}
