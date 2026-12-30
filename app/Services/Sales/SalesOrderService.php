<?php

namespace App\Services\Sales;

use App\Enums\DeliveryOrderStatus;
use App\Enums\SalesOrderStatus;
use App\Models\Customer;
use App\Models\DeliveryOrder;
use App\Models\Product;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Inventory\DocumentNumberGenerator;
use App\Support\AuditLogger;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SalesOrderService
{
    private const MAX_DECIMAL_15_2 = '9999999999999.99';

    public function __construct(
        private readonly DocumentNumberGenerator $numberGenerator,
        private readonly CustomerCreditService $creditService,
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

        $taxAmount = self::calculateTaxAmount($subtotal, $taxRate);
        $grandTotal = bcadd($subtotal, $taxAmount, 2);

        return [
            'subtotal' => $subtotal,
            'tax_amount' => $taxAmount,
            'grand_total' => $grandTotal,
            'lines' => $calculatedLines,
        ];
    }

    /**
     * Calculate tax amount (PPN) from a DPP subtotal and percentage tax rate using bcmath half-up rounding.
     */
    public static function calculateTaxAmount(string $subtotal, string $taxRate): string
    {
        $normalizedSubtotal = self::roundHalfUp(trim($subtotal), 2);
        $normalizedTaxRate = self::roundHalfUp(trim($taxRate), 2);
        $subtotalCents = bcmul($normalizedSubtotal, '100', 0);
        $taxRateBasisPoints = bcmul($normalizedTaxRate, '100', 0);
        $numerator = bcmul($subtotalCents, $taxRateBasisPoints, 0);
        $quotient = bcdiv($numerator, '10000', 0);
        $remainder = bcmod($numerator, '10000', 0);

        if (bccomp(bcmul($remainder, '2', 0), '10000', 0) >= 0) {
            $quotient = bcadd($quotient, '1', 0);
        }

        return bcdiv($quotient, '100', 2);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function createDraft(User $actor, array $data): SalesOrder
    {
        $warehouseId = (int) $data['warehouse_id'];

        if (! $actor->canAccessWarehouse($warehouseId)) {
            abort(403);
        }

        return DB::transaction(function () use ($actor, $data, $warehouseId): SalesOrder {
            $customerId = (int) $data['customer_id'];
            $itemsData = array_values($data['items'] ?? []);

            $customer = $this->requireActiveCustomer($customerId);
            $this->requireActiveWarehouse($warehouseId);
            $this->requireActiveProducts($this->extractProductIds($itemsData));

            $taxRate = self::roundHalfUp(trim((string) $data['tax_rate']), 2);
            $totals = self::calculateTotals($itemsData, $taxRate);
            $this->assertTotalsWithinDecimalRange($totals);
            $soNumber = $this->numberGenerator->generate('SO');

            $so = SalesOrder::query()->create([
                'so_number' => $soNumber,
                'customer_id' => $customer->id,
                'warehouse_id' => $warehouseId,
                'customer_po_number' => $this->nullableTrimmed($data['customer_po_number'] ?? null),
                'order_date' => (string) $data['order_date'],
                'expected_delivery_date' => $this->nullableTrimmed($data['expected_delivery_date'] ?? null),
                'payment_terms_days' => (int) $customer->payment_terms_days,
                'tax_rate' => $taxRate,
                'subtotal' => $totals['subtotal'],
                'tax_amount' => $totals['tax_amount'],
                'grand_total' => $totals['grand_total'],
                'status' => SalesOrderStatus::Draft,
                'notes' => $this->nullableTrimmed($data['notes'] ?? null),
                'created_by' => $actor->id,
            ]);

            $this->insertItems($so, $itemsData, $totals['lines']);

            AuditLogger::record(
                'SalesOrder',
                'created',
                "Created sales order draft {$so->so_number}.",
                $so,
                [
                    'so_number' => $so->so_number,
                    'customer_id' => $so->customer_id,
                    'warehouse_id' => $so->warehouse_id,
                    'customer_po_number' => $so->customer_po_number,
                    'payment_terms_days' => $so->payment_terms_days,
                    'tax_rate' => (string) $so->tax_rate,
                    'grand_total' => (string) $so->grand_total,
                    'items_count' => count($itemsData),
                ],
                $actor,
            );

            return $so;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function updateDraft(User $actor, SalesOrder $so, array $data): SalesOrder
    {
        return DB::transaction(function () use ($actor, $so, $data): SalesOrder {
            $locked = $this->lockSalesOrder($so);
            $this->lockItems($locked);

            $newWarehouseId = (int) $data['warehouse_id'];

            if (! $actor->canAccessWarehouse((int) $locked->warehouse_id) || ! $actor->canAccessWarehouse($newWarehouseId)) {
                abort(403);
            }

            if ($locked->status !== SalesOrderStatus::Draft) {
                throw ValidationException::withMessages([
                    'status' => ['Only draft sales orders can be edited.'],
                ]);
            }

            $newCustomerId = (int) $data['customer_id'];
            $itemsData = array_values($data['items'] ?? []);

            $customer = $this->requireActiveCustomer($newCustomerId);
            $this->requireActiveWarehouse($newWarehouseId);
            $this->requireActiveProducts($this->extractProductIds($itemsData));

            $paymentTermsDays = (int) $locked->customer_id !== $newCustomerId
                ? (int) $customer->payment_terms_days
                : (int) $locked->payment_terms_days;

            $taxRate = self::roundHalfUp(trim((string) $data['tax_rate']), 2);
            $totals = self::calculateTotals($itemsData, $taxRate);
            $this->assertTotalsWithinDecimalRange($totals);

            $locked->update([
                'customer_id' => $customer->id,
                'warehouse_id' => $newWarehouseId,
                'customer_po_number' => $this->nullableTrimmed($data['customer_po_number'] ?? null),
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
                'SalesOrder',
                'updated',
                "Updated sales order draft {$locked->so_number}.",
                $locked,
                [
                    'so_number' => $locked->so_number,
                    'customer_id' => $locked->customer_id,
                    'warehouse_id' => $locked->warehouse_id,
                    'customer_po_number' => $locked->customer_po_number,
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

    public function confirm(User $actor, SalesOrder $so): SalesOrder
    {
        return DB::transaction(function () use ($actor, $so): SalesOrder {
            // Canonical lock order: customers -> sales_orders -> sales_order_items (id ASC)
            $customerId = (int) (SalesOrder::query()->whereKey($so->id)->value('customer_id') ?? abort(404));
            $customer = Customer::query()->whereKey($customerId)->lockForUpdate()->firstOrFail();
            $locked = $this->lockSalesOrder($so);

            if ((int) $locked->customer_id !== (int) $customer->id) {
                throw ValidationException::withMessages([
                    'customer_id' => ['The sales order customer was modified concurrently. Please retry confirming this sales order.'],
                ]);
            }

            $items = $this->lockItems($locked);

            if (! $actor->canAccessWarehouse((int) $locked->warehouse_id)) {
                abort(403);
            }

            if ($locked->status !== SalesOrderStatus::Draft) {
                throw ValidationException::withMessages([
                    'status' => ['Only draft sales orders can be confirmed.'],
                ]);
            }

            if (! $customer->is_active) {
                throw ValidationException::withMessages([
                    'customer_id' => ['Cannot confirm sales order because the selected customer is inactive.'],
                ]);
            }

            $this->requireActiveWarehouse((int) $locked->warehouse_id, 'confirm');
            $this->requireActiveItems($items, 'confirm');

            $evaluation = $this->creditService->evaluate($customer, (string) $locked->grand_total, $locked->id);
            $now = now();

            $payload = [
                'submitted_by' => $actor->id,
                'submitted_at' => $now,
                'credit_limit_snapshot' => $evaluation['credit_limit'],
                'credit_exposure_snapshot' => $evaluation['projected_exposure'],
                'credit_check_triggers' => $evaluation['triggers'],
            ];

            if ($evaluation['can_auto_confirm']) {
                $locked->update([
                    ...$payload,
                    'status' => SalesOrderStatus::Confirmed,
                    'confirmed_by' => $actor->id,
                    'confirmed_at' => $now,
                ]);

                AuditLogger::record(
                    'SalesOrder',
                    'confirmed',
                    "Confirmed sales order {$locked->so_number}.",
                    $locked,
                    [
                        'so_number' => $locked->so_number,
                        'customer_id' => $locked->customer_id,
                        'grand_total' => (string) $locked->grand_total,
                        'credit_limit_snapshot' => $evaluation['credit_limit'],
                        'credit_exposure_snapshot' => $evaluation['projected_exposure'],
                        'credit_check_triggers' => [],
                        'items_count' => $items->count(),
                    ],
                    $actor,
                );
            } else {
                $locked->update([
                    ...$payload,
                    'status' => SalesOrderStatus::PendingCreditApproval,
                ]);

                AuditLogger::record(
                    'SalesOrder',
                    'pending_credit_approval',
                    "Escalated sales order {$locked->so_number} for credit approval.",
                    $locked,
                    [
                        'so_number' => $locked->so_number,
                        'customer_id' => $locked->customer_id,
                        'grand_total' => (string) $locked->grand_total,
                        'credit_limit_snapshot' => $evaluation['credit_limit'],
                        'credit_exposure_snapshot' => $evaluation['projected_exposure'],
                        'credit_check_triggers' => $evaluation['triggers'],
                        'items_count' => $items->count(),
                    ],
                    $actor,
                );
            }

            return $locked;
        });
    }

    public function approveCreditOverride(User $actor, SalesOrder $so, string $reason): SalesOrder
    {
        return DB::transaction(function () use ($actor, $so, $reason): SalesOrder {
            // Canonical lock order: customers -> sales_orders -> sales_order_items (id ASC)
            $customerId = (int) (SalesOrder::query()->whereKey($so->id)->value('customer_id') ?? abort(404));
            $customer = Customer::query()->whereKey($customerId)->lockForUpdate()->firstOrFail();
            $locked = $this->lockSalesOrder($so);

            if ((int) $locked->customer_id !== (int) $customer->id) {
                throw ValidationException::withMessages([
                    'customer_id' => ['The sales order customer was modified concurrently. Please retry credit approval.'],
                ]);
            }

            $items = $this->lockItems($locked);

            if (! $actor->canAccessWarehouse((int) $locked->warehouse_id)) {
                abort(403);
            }

            if ($locked->status !== SalesOrderStatus::PendingCreditApproval) {
                throw ValidationException::withMessages([
                    'status' => ['Only sales orders pending credit approval can receive a credit override.'],
                ]);
            }

            $normalizedReason = trim($reason);
            if ($normalizedReason === '') {
                throw ValidationException::withMessages([
                    'credit_override_reason' => ['The credit override reason field is required.'],
                ]);
            }

            if (! $customer->is_active) {
                throw ValidationException::withMessages([
                    'customer_id' => ['Cannot approve credit override because the selected customer is inactive.'],
                ]);
            }

            $this->requireActiveWarehouse((int) $locked->warehouse_id, 'approve credit override for');
            $this->requireActiveItems($items, 'approve credit override for');

            $evaluation = $this->creditService->evaluate($customer, (string) $locked->grand_total, $locked->id);
            $now = now();

            $locked->update([
                'status' => SalesOrderStatus::Confirmed,
                'credit_limit_snapshot' => $evaluation['credit_limit'],
                'credit_exposure_snapshot' => $evaluation['projected_exposure'],
                'credit_check_triggers' => $evaluation['triggers'],
                'credit_approved_by' => $actor->id,
                'credit_approved_at' => $now,
                'credit_override_reason' => $normalizedReason,
                'confirmed_by' => $actor->id,
                'confirmed_at' => $now,
            ]);

            AuditLogger::record(
                'SalesOrder',
                'credit_approved',
                "Approved credit override for sales order {$locked->so_number}.",
                $locked,
                [
                    'so_number' => $locked->so_number,
                    'customer_id' => $locked->customer_id,
                    'grand_total' => (string) $locked->grand_total,
                    'credit_limit_snapshot' => $evaluation['credit_limit'],
                    'credit_exposure_snapshot' => $evaluation['projected_exposure'],
                    'credit_check_triggers' => $evaluation['triggers'],
                    'credit_override_reason' => $normalizedReason,
                ],
                $actor,
            );

            return $locked;
        });
    }

    public function rejectCredit(User $actor, SalesOrder $so, string $reason): SalesOrder
    {
        return DB::transaction(function () use ($actor, $so, $reason): SalesOrder {
            $locked = $this->lockSalesOrder($so);

            if (! $actor->canAccessWarehouse((int) $locked->warehouse_id)) {
                abort(403);
            }

            if ($locked->status !== SalesOrderStatus::PendingCreditApproval) {
                throw ValidationException::withMessages([
                    'status' => ['Only sales orders pending credit approval can be rejected.'],
                ]);
            }

            $normalizedReason = trim($reason);
            if ($normalizedReason === '') {
                throw ValidationException::withMessages([
                    'rejection_reason' => ['The rejection reason field is required.'],
                ]);
            }

            $locked->update([
                'status' => SalesOrderStatus::Rejected,
                'rejected_by' => $actor->id,
                'rejected_at' => now(),
                'rejection_reason' => $normalizedReason,
            ]);

            AuditLogger::record(
                'SalesOrder',
                'credit_rejected',
                "Rejected credit approval for sales order {$locked->so_number}.",
                $locked,
                [
                    'so_number' => $locked->so_number,
                    'rejection_reason' => $normalizedReason,
                ],
                $actor,
            );

            return $locked;
        });
    }

    public function cancelDraft(User $actor, SalesOrder $so, ?string $reason = null): SalesOrder
    {
        return DB::transaction(function () use ($actor, $so, $reason): SalesOrder {
            $locked = $this->lockSalesOrder($so);

            if (! $actor->canAccessWarehouse((int) $locked->warehouse_id)) {
                abort(403);
            }

            if ($locked->status !== SalesOrderStatus::Draft) {
                throw ValidationException::withMessages([
                    'status' => ['Only draft sales orders can be cancelled via cancel-draft.'],
                ]);
            }

            $normalizedReason = $this->nullableTrimmed($reason);

            $locked->update([
                'status' => SalesOrderStatus::Cancelled,
                'cancelled_by' => $actor->id,
                'cancelled_at' => now(),
                'cancellation_reason' => $normalizedReason,
            ]);

            AuditLogger::record(
                'SalesOrder',
                'cancelled_draft',
                "Cancelled sales order draft {$locked->so_number}.",
                $locked,
                [
                    'so_number' => $locked->so_number,
                    'cancellation_reason' => $normalizedReason,
                ],
                $actor,
            );

            return $locked;
        });
    }

    public function cancel(User $actor, SalesOrder $so, string $reason): SalesOrder
    {
        return DB::transaction(function () use ($actor, $so, $reason): SalesOrder {
            // Canonical lock order: customers -> sales_orders -> sales_order_items (id ASC)
            $customerId = (int) (SalesOrder::query()->whereKey($so->id)->value('customer_id') ?? abort(404));
            $customer = Customer::query()->whereKey($customerId)->lockForUpdate()->firstOrFail();
            $locked = $this->lockSalesOrder($so);

            if ((int) $locked->customer_id !== (int) $customer->id) {
                throw ValidationException::withMessages([
                    'customer_id' => ['The sales order customer was modified concurrently. Please retry cancelling this sales order.'],
                ]);
            }

            $items = $this->lockItems($locked);

            if (! $actor->canAccessWarehouse((int) $locked->warehouse_id)) {
                abort(403);
            }

            if ($locked->status !== SalesOrderStatus::Confirmed) {
                throw ValidationException::withMessages([
                    'status' => ['Only confirmed sales orders can be cancelled.'],
                ]);
            }

            $normalizedReason = trim($reason);
            if ($normalizedReason === '') {
                throw ValidationException::withMessages([
                    'cancellation_reason' => ['The cancellation reason field is required.'],
                ]);
            }

            $hasDraftDo = DeliveryOrder::query()
                ->where('sales_order_id', $locked->id)
                ->where('status', DeliveryOrderStatus::Draft->value)
                ->exists();

            if ($hasDraftDo) {
                throw ValidationException::withMessages([
                    'status' => ['Cannot cancel a sales order that still has draft delivery orders. Cancel the draft delivery order(s) first.'],
                ]);
            }

            if ((int) $items->sum('delivered_qty') > 0) {
                throw ValidationException::withMessages([
                    'status' => ['Cannot cancel a sales order that already has delivered quantities.'],
                ]);
            }

            $locked->update([
                'status' => SalesOrderStatus::Cancelled,
                'cancelled_by' => $actor->id,
                'cancelled_at' => now(),
                'cancellation_reason' => $normalizedReason,
            ]);

            AuditLogger::record(
                'SalesOrder',
                'cancelled',
                "Cancelled confirmed sales order {$locked->so_number}.",
                $locked,
                [
                    'so_number' => $locked->so_number,
                    'cancellation_reason' => $normalizedReason,
                ],
                $actor,
            );

            return $locked;
        });
    }

    public function closeShort(User $actor, SalesOrder $so, string $reason): SalesOrder
    {
        return DB::transaction(function () use ($actor, $so, $reason): SalesOrder {
            // Canonical lock order: customers -> sales_orders -> sales_order_items (id ASC)
            $customerId = (int) (SalesOrder::query()->whereKey($so->id)->value('customer_id') ?? abort(404));
            $customer = Customer::query()->whereKey($customerId)->lockForUpdate()->firstOrFail();
            $locked = $this->lockSalesOrder($so);

            if ((int) $locked->customer_id !== (int) $customer->id) {
                throw ValidationException::withMessages([
                    'customer_id' => ['The sales order customer was modified concurrently. Please retry closing this sales order.'],
                ]);
            }

            $items = $this->lockItems($locked);

            if (! $actor->canAccessWarehouse((int) $locked->warehouse_id)) {
                abort(403);
            }

            if ($locked->status !== SalesOrderStatus::PartiallyDelivered) {
                throw ValidationException::withMessages([
                    'status' => ['Only partially delivered sales orders can be closed short.'],
                ]);
            }

            $normalizedReason = trim($reason);
            if ($normalizedReason === '') {
                throw ValidationException::withMessages([
                    'close_reason' => ['The close reason field is required.'],
                ]);
            }

            $hasDraftDo = DeliveryOrder::query()
                ->where('sales_order_id', $locked->id)
                ->where('status', DeliveryOrderStatus::Draft->value)
                ->exists();

            if ($hasDraftDo) {
                throw ValidationException::withMessages([
                    'status' => ['Cannot close short a sales order that still has draft delivery orders. Cancel or post the draft delivery order(s) first.'],
                ]);
            }

            $locked->update([
                'status' => SalesOrderStatus::Closed,
                'closed_by' => $actor->id,
                'closed_at' => now(),
                'close_reason' => $normalizedReason,
            ]);

            AuditLogger::record(
                'SalesOrder',
                'closed',
                "Closed short sales order {$locked->so_number}.",
                $locked,
                [
                    'so_number' => $locked->so_number,
                    'close_reason' => $normalizedReason,
                    'total_ordered_qty' => (int) $items->sum('ordered_qty'),
                    'total_delivered_qty' => (int) $items->sum('delivered_qty'),
                ],
                $actor,
            );

            return $locked;
        });
    }

    private function lockSalesOrder(SalesOrder $so): SalesOrder
    {
        return SalesOrder::query()
            ->whereKey($so->id)
            ->lockForUpdate()
            ->firstOrFail();
    }

    /**
     * @return Collection<int, SalesOrderItem>
     */
    private function lockItems(SalesOrder $so): Collection
    {
        return SalesOrderItem::query()
            ->where('sales_order_id', $so->id)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }

    private function requireActiveCustomer(int $customerId, string $action = 'save'): Customer
    {
        $customer = Customer::query()->whereKey($customerId)->first();

        if ($customer === null || ! $customer->is_active) {
            throw ValidationException::withMessages([
                'customer_id' => ["Cannot {$action} sales order because the selected customer is inactive."],
            ]);
        }

        return $customer;
    }

    private function requireActiveWarehouse(int $warehouseId, string $action = 'save'): Warehouse
    {
        $warehouse = Warehouse::query()->whereKey($warehouseId)->first();

        if ($warehouse === null || ! $warehouse->is_active) {
            throw ValidationException::withMessages([
                'warehouse_id' => ["Cannot {$action} sales order because the selected warehouse is inactive."],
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
                'items' => ['Sales order must contain at least one item.'],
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
     * @param  Collection<int, SalesOrderItem>  $items
     */
    private function requireActiveItems(Collection $items, string $action): void
    {
        if ($items->isEmpty()) {
            throw ValidationException::withMessages([
                'items' => ['Sales order must contain at least one item.'],
            ]);
        }

        $items->load('product:id,sku,is_active');

        $inactiveSkus = $items
            ->filter(static fn (SalesOrderItem $item): bool => $item->product === null || ! $item->product->is_active)
            ->map(static fn (SalesOrderItem $item): string => $item->product?->sku ?? "#{$item->product_id}")
            ->values()
            ->all();

        if ($inactiveSkus !== []) {
            throw ValidationException::withMessages([
                'items' => ["Cannot {$action} sales order containing inactive product(s): ".implode(', ', $inactiveSkus).'.'],
            ]);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $itemsData
     * @param  list<array{line_total: string}>  $calculatedLines
     */
    private function insertItems(SalesOrder $so, array $itemsData, array $calculatedLines): void
    {
        foreach ($itemsData as $index => $item) {
            $unitPrice = self::roundHalfUp(trim((string) $item['unit_price']), 2);

            if (bccomp($unitPrice, '0', 2) <= 0) {
                throw ValidationException::withMessages([
                    "items.{$index}.unit_price" => ['Unit price must be greater than zero.'],
                ]);
            }

            $so->items()->create([
                'product_id' => (int) $item['product_id'],
                'ordered_qty' => (int) $item['ordered_qty'],
                'delivered_qty' => 0,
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
