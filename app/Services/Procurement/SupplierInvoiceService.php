<?php

namespace App\Services\Procurement;

use App\Enums\GoodsReceiptStatus;
use App\Enums\PaymentMethod;
use App\Enums\SupplierInvoiceStatus;
use App\Enums\SupplierPaymentStatus;
use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptItem;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\SupplierInvoice;
use App\Models\SupplierInvoicePayment;
use App\Models\User;
use App\Services\Inventory\DocumentNumberGenerator;
use App\Support\AuditLogger;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SupplierInvoiceService
{
    private const MAX_DECIMAL_15_2 = '9999999999999.99';

    public function __construct(
        private readonly DocumentNumberGenerator $numberGenerator,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function createDraft(User $actor, array $data): SupplierInvoice
    {
        try {
            return DB::transaction(function () use ($actor, $data): SupplierInvoice {
                $po = $this->lockPurchaseOrderById((int) $data['purchase_order_id']);
                abort_unless($actor->canAccessWarehouse((int) $po->warehouse_id), 403, 'You do not have access to this warehouse.');
                $poItems = $this->lockPurchaseOrderItems($po);

                $grIds = $this->normalizeGoodsReceiptIds($data['goods_receipt_ids'] ?? []);
                $this->assertGoodsReceiptsBelongToPurchaseOrderWithoutLock($actor, $po, $grIds);
                $lockedGrs = $this->lockGoodsReceiptsByIds((int) $po->id, $grIds);

                $this->assertGoodsReceiptsMatchable($po, $grIds, $lockedGrs, null);

                $supplierInvoiceNumber = $this->normalizeSupplierInvoiceNumber($data['supplier_invoice_number'] ?? null);
                $this->assertUniqueActiveSupplierInvoiceNumber((int) $po->supplier_id, $supplierInvoiceNumber, null);

                [$invoiceDate, $dueDate] = $this->resolveDates(
                    (string) $data['invoice_date'],
                    $data['due_date'] ?? null,
                    (int) $po->payment_terms_days,
                );

                [$aggregatedItems, $totals] = $this->aggregateAndCalculateTotals($grIds, $poItems, (string) $po->tax_rate);
                $invoiceNumber = $this->numberGenerator->generate('SINV');

                $invoice = SupplierInvoice::query()->create([
                    'invoice_number' => $invoiceNumber,
                    'supplier_invoice_number' => $supplierInvoiceNumber,
                    'purchase_order_id' => $po->id,
                    'supplier_id' => $po->supplier_id,
                    'invoice_date' => $invoiceDate,
                    'due_date' => $dueDate,
                    'tax_rate' => bcadd((string) $po->tax_rate, '0', 2),
                    'subtotal' => $totals['subtotal'],
                    'tax_amount' => $totals['tax_amount'],
                    'grand_total' => $totals['grand_total'],
                    'paid_amount' => '0.00',
                    'status' => SupplierInvoiceStatus::Draft,
                    'notes' => $this->nullableTrimmed($data['notes'] ?? null),
                    'created_by' => $actor->id,
                ]);

                $now = now();
                $pivotRows = array_map(static fn (int $grId): array => [
                    'supplier_invoice_id' => $invoice->id,
                    'goods_receipt_id' => $grId,
                    'is_active_claim' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ], $grIds);

                DB::table('supplier_invoice_goods_receipts')->insert($pivotRows);
                $this->insertItems($invoice, $aggregatedItems);

                $linkedGrNumbers = $this->extractReceiptNumbers($grIds, $lockedGrs);

                AuditLogger::record(
                    'SupplierInvoice',
                    'created',
                    "Created supplier invoice draft {$invoice->invoice_number} ({$invoice->supplier_invoice_number}) for {$po->po_number}.",
                    $invoice,
                    [
                        'invoice_number' => $invoice->invoice_number,
                        'supplier_invoice_number' => $invoice->supplier_invoice_number,
                        'po_number' => $po->po_number,
                        'linked_gr_numbers' => $linkedGrNumbers,
                        'grand_total' => (string) $invoice->grand_total,
                    ],
                    $actor,
                );

                return $invoice;
            });
        } catch (QueryException $e) {
            $this->rethrowUniqueViolationAsValidation($e);
            throw $e;
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function updateDraft(User $actor, SupplierInvoice $invoice, array $data): SupplierInvoice
    {
        try {
            return DB::transaction(function () use ($actor, $invoice, $data): SupplierInvoice {
                $po = $this->lockPurchaseOrderById((int) $invoice->purchase_order_id);
                abort_unless($actor->canAccessWarehouse((int) $po->warehouse_id), 403, 'You do not have access to this warehouse.');
                $poItems = $this->lockPurchaseOrderItems($po);

                $existingGrIds = $this->fetchAttachedGoodsReceiptIds((int) $invoice->id);
                $newGrIds = $this->normalizeGoodsReceiptIds($data['goods_receipt_ids'] ?? []);
                $this->assertGoodsReceiptsBelongToPurchaseOrderWithoutLock($actor, $po, $newGrIds);
                $unionGrIds = array_values(array_unique(array_merge($existingGrIds, $newGrIds)));
                sort($unionGrIds);

                $lockedGrs = $this->lockGoodsReceiptsByIds((int) $po->id, $unionGrIds);
                $lockedInvoice = $this->lockSupplierInvoice((int) $invoice->id);

                if ($lockedInvoice->status !== SupplierInvoiceStatus::Draft) {
                    throw ValidationException::withMessages([
                        'status' => ['Only draft supplier invoices can be edited.'],
                    ]);
                }

                $this->assertGoodsReceiptsMatchable($po, $newGrIds, $lockedGrs, (int) $lockedInvoice->id);

                $supplierInvoiceNumber = $this->normalizeSupplierInvoiceNumber($data['supplier_invoice_number'] ?? null);
                $this->assertUniqueActiveSupplierInvoiceNumber((int) $po->supplier_id, $supplierInvoiceNumber, (int) $lockedInvoice->id);

                [$invoiceDate, $dueDate] = $this->resolveDates(
                    (string) $data['invoice_date'],
                    $data['due_date'] ?? null,
                    (int) $po->payment_terms_days,
                );

                [$aggregatedItems, $totals] = $this->aggregateAndCalculateTotals($newGrIds, $poItems, (string) $po->tax_rate);

                $lockedInvoice->update([
                    'supplier_invoice_number' => $supplierInvoiceNumber,
                    'invoice_date' => $invoiceDate,
                    'due_date' => $dueDate,
                    'tax_rate' => bcadd((string) $po->tax_rate, '0', 2),
                    'subtotal' => $totals['subtotal'],
                    'tax_amount' => $totals['tax_amount'],
                    'grand_total' => $totals['grand_total'],
                    'notes' => $this->nullableTrimmed($data['notes'] ?? null),
                ]);

                $removedGrIds = array_values(array_diff($existingGrIds, $newGrIds));
                $addedGrIds = array_values(array_diff($newGrIds, $existingGrIds));
                $now = now();

                if ($removedGrIds !== []) {
                    DB::table('supplier_invoice_goods_receipts')
                        ->where('supplier_invoice_id', $lockedInvoice->id)
                        ->whereIn('goods_receipt_id', $removedGrIds)
                        ->delete();
                }

                if ($addedGrIds !== []) {
                    $insertRows = array_map(static fn (int $grId): array => [
                        'supplier_invoice_id' => $lockedInvoice->id,
                        'goods_receipt_id' => $grId,
                        'is_active_claim' => true,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ], $addedGrIds);

                    DB::table('supplier_invoice_goods_receipts')->insert($insertRows);
                }

                $keptGrIds = array_values(array_intersect($existingGrIds, $newGrIds));
                if ($keptGrIds !== []) {
                    DB::table('supplier_invoice_goods_receipts')
                        ->where('supplier_invoice_id', $lockedInvoice->id)
                        ->whereIn('goods_receipt_id', $keptGrIds)
                        ->update([
                            'is_active_claim' => true,
                            'updated_at' => $now,
                        ]);
                }

                $lockedInvoice->items()->delete();
                $this->insertItems($lockedInvoice, $aggregatedItems);

                $linkedGrNumbers = $this->extractReceiptNumbers($newGrIds, $lockedGrs);

                AuditLogger::record(
                    'SupplierInvoice',
                    'updated',
                    "Updated supplier invoice draft {$lockedInvoice->invoice_number} ({$lockedInvoice->supplier_invoice_number}) for {$po->po_number}.",
                    $lockedInvoice,
                    [
                        'invoice_number' => $lockedInvoice->invoice_number,
                        'supplier_invoice_number' => $lockedInvoice->supplier_invoice_number,
                        'po_number' => $po->po_number,
                        'linked_gr_numbers' => $linkedGrNumbers,
                        'grand_total' => (string) $lockedInvoice->grand_total,
                    ],
                    $actor,
                );

                return $lockedInvoice;
            });
        } catch (QueryException $e) {
            $this->rethrowUniqueViolationAsValidation($e);
            throw $e;
        }
    }

    public function cancelDraft(User $actor, SupplierInvoice $invoice, ?string $reason = null): SupplierInvoice
    {
        return DB::transaction(function () use ($actor, $invoice, $reason): SupplierInvoice {
            $po = $this->lockPurchaseOrderById((int) $invoice->purchase_order_id);
            abort_unless($actor->canAccessWarehouse((int) $po->warehouse_id), 403, 'You do not have access to this warehouse.');
            $this->lockPurchaseOrderItems($po);

            $attachedGrIds = $this->fetchAttachedGoodsReceiptIds((int) $invoice->id);
            $lockedGrs = $this->lockGoodsReceiptsByIds((int) $po->id, $attachedGrIds);
            $lockedInvoice = $this->lockSupplierInvoice((int) $invoice->id);

            if ($lockedInvoice->status !== SupplierInvoiceStatus::Draft) {
                throw ValidationException::withMessages([
                    'status' => ['Only draft supplier invoices can be cancelled.'],
                ]);
            }

            $normalizedReason = $this->nullableTrimmed($reason);
            $now = now();

            $lockedInvoice->update([
                'status' => SupplierInvoiceStatus::Cancelled,
                'cancelled_by' => $actor->id,
                'cancelled_at' => $now,
                'cancellation_reason' => $normalizedReason,
            ]);

            // Preserve pivot rows for historical audit trail; release the GR claim only.
            DB::table('supplier_invoice_goods_receipts')
                ->where('supplier_invoice_id', $lockedInvoice->id)
                ->update([
                    'is_active_claim' => false,
                    'updated_at' => $now,
                ]);

            AuditLogger::record(
                'SupplierInvoice',
                'cancelled_draft',
                "Cancelled supplier invoice draft {$lockedInvoice->invoice_number} ({$lockedInvoice->supplier_invoice_number}).",
                $lockedInvoice,
                [
                    'invoice_number' => $lockedInvoice->invoice_number,
                    'supplier_invoice_number' => $lockedInvoice->supplier_invoice_number,
                    'po_number' => $po->po_number,
                    'linked_gr_numbers' => $this->extractReceiptNumbers($attachedGrIds, $lockedGrs),
                    'grand_total' => (string) $lockedInvoice->grand_total,
                    'cancellation_reason' => $normalizedReason,
                ],
                $actor,
            );

            return $lockedInvoice;
        });
    }

    public function post(User $actor, SupplierInvoice $invoice): SupplierInvoice
    {
        try {
            return DB::transaction(function () use ($actor, $invoice): SupplierInvoice {
                $po = $this->lockPurchaseOrderById((int) $invoice->purchase_order_id);
                abort_unless($actor->canAccessWarehouse((int) $po->warehouse_id), 403, 'You do not have access to this warehouse.');
                $this->lockPurchaseOrderItems($po);

                $attachedGrIds = $this->fetchAttachedGoodsReceiptIds((int) $invoice->id);
                $lockedGrs = $this->lockGoodsReceiptsByIds((int) $po->id, $attachedGrIds);
                $lockedInvoice = $this->lockSupplierInvoice((int) $invoice->id);

                if ($lockedInvoice->status !== SupplierInvoiceStatus::Draft) {
                    throw ValidationException::withMessages([
                        'status' => ['Only draft supplier invoices can be posted.'],
                    ]);
                }

                $activeClaimGrIds = DB::table('supplier_invoice_goods_receipts')
                    ->where('supplier_invoice_id', $lockedInvoice->id)
                    ->where('is_active_claim', true)
                    ->orderBy('goods_receipt_id')
                    ->pluck('goods_receipt_id')
                    ->map(static fn (mixed $id): int => (int) $id)
                    ->all();

                if ($activeClaimGrIds === []) {
                    throw ValidationException::withMessages([
                        'goods_receipt_ids' => ['Supplier invoice must have at least one actively claimed goods receipt before posting.'],
                    ]);
                }

                foreach ($activeClaimGrIds as $grId) {
                    $gr = $lockedGrs->get($grId);

                    if ($gr === null || (int) $gr->purchase_order_id !== (int) $po->id || $gr->status !== GoodsReceiptStatus::Posted) {
                        throw ValidationException::withMessages([
                            'goods_receipt_ids' => ['All linked goods receipts must belong to the parent purchase order and remain posted.'],
                        ]);
                    }
                }

                $this->assertUniqueActiveSupplierInvoiceNumber(
                    (int) $lockedInvoice->supplier_id,
                    (string) $lockedInvoice->supplier_invoice_number,
                    (int) $lockedInvoice->id,
                );

                if ($lockedInvoice->items()->count() === 0 || bccomp((string) $lockedInvoice->grand_total, '0', 2) <= 0) {
                    throw ValidationException::withMessages([
                        'items' => ['Supplier invoice must contain valid items with a grand total greater than zero.'],
                    ]);
                }

                // Posting is intentionally allowed even if supplier or product was deactivated after PO approval.
                $lockedInvoice->update([
                    'status' => SupplierInvoiceStatus::Unpaid,
                    'posted_by' => $actor->id,
                    'posted_at' => now(),
                ]);

                AuditLogger::record(
                    'SupplierInvoice',
                    'posted',
                    "Posted supplier invoice {$lockedInvoice->invoice_number} ({$lockedInvoice->supplier_invoice_number}) for {$po->po_number}.",
                    $lockedInvoice,
                    [
                        'invoice_number' => $lockedInvoice->invoice_number,
                        'supplier_invoice_number' => $lockedInvoice->supplier_invoice_number,
                        'po_number' => $po->po_number,
                        'linked_gr_numbers' => $this->extractReceiptNumbers($activeClaimGrIds, $lockedGrs),
                        'grand_total' => (string) $lockedInvoice->grand_total,
                    ],
                    $actor,
                );

                return $lockedInvoice;
            });
        } catch (QueryException $e) {
            $this->rethrowUniqueViolationAsValidation($e);
            throw $e;
        }
    }

    public function void(User $actor, SupplierInvoice $invoice, string $reason): SupplierInvoice
    {
        return DB::transaction(function () use ($actor, $invoice, $reason): SupplierInvoice {
            $po = $this->lockPurchaseOrderById((int) $invoice->purchase_order_id);
            abort_unless($actor->canAccessWarehouse((int) $po->warehouse_id), 403, 'You do not have access to this warehouse.');
            $this->lockPurchaseOrderItems($po);

            $attachedGrIds = $this->fetchAttachedGoodsReceiptIds((int) $invoice->id);
            $lockedGrs = $this->lockGoodsReceiptsByIds((int) $po->id, $attachedGrIds);
            $lockedInvoice = $this->lockSupplierInvoice((int) $invoice->id);

            if ($lockedInvoice->status !== SupplierInvoiceStatus::Unpaid || bccomp((string) $lockedInvoice->paid_amount, '0', 2) !== 0) {
                throw ValidationException::withMessages([
                    'status' => ['Only unpaid supplier invoices with zero paid amount can be voided. Void active payments first.'],
                ]);
            }

            $normalizedReason = trim($reason);
            if ($normalizedReason === '') {
                throw ValidationException::withMessages([
                    'void_reason' => ['The void reason field is required.'],
                ]);
            }

            $now = now();

            $lockedInvoice->update([
                'status' => SupplierInvoiceStatus::Void,
                'voided_by' => $actor->id,
                'voided_at' => $now,
                'void_reason' => $normalizedReason,
            ]);

            // Preserve pivot rows for historical audit trail; release the GR claim only.
            DB::table('supplier_invoice_goods_receipts')
                ->where('supplier_invoice_id', $lockedInvoice->id)
                ->update([
                    'is_active_claim' => false,
                    'updated_at' => $now,
                ]);

            AuditLogger::record(
                'SupplierInvoice',
                'voided',
                "Voided supplier invoice {$lockedInvoice->invoice_number} ({$lockedInvoice->supplier_invoice_number}).",
                $lockedInvoice,
                [
                    'invoice_number' => $lockedInvoice->invoice_number,
                    'supplier_invoice_number' => $lockedInvoice->supplier_invoice_number,
                    'po_number' => $po->po_number,
                    'linked_gr_numbers' => $this->extractReceiptNumbers($attachedGrIds, $lockedGrs),
                    'grand_total' => (string) $lockedInvoice->grand_total,
                    'void_reason' => $normalizedReason,
                ],
                $actor,
            );

            return $lockedInvoice;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function recordPayment(User $actor, SupplierInvoice $invoice, array $data): SupplierInvoicePayment
    {
        return DB::transaction(function () use ($actor, $invoice, $data): SupplierInvoicePayment {
            $po = $this->lockPurchaseOrderById((int) $invoice->purchase_order_id);
            abort_unless($actor->canAccessWarehouse((int) $po->warehouse_id), 403, 'You do not have access to this warehouse.');

            $lockedInvoice = $this->lockSupplierInvoice((int) $invoice->id);

            if (! in_array($lockedInvoice->status, [SupplierInvoiceStatus::Unpaid, SupplierInvoiceStatus::PartiallyPaid], true)) {
                throw ValidationException::withMessages([
                    'status' => ['Payments can only be recorded for unpaid or partially paid supplier invoices.'],
                ]);
            }

            $rawAmount = $data['amount'] ?? null;
            if (! is_numeric($rawAmount)) {
                throw ValidationException::withMessages([
                    'amount' => ['The payment amount must be a valid positive number.'],
                ]);
            }

            $amountString = trim((string) $rawAmount);
            if (! preg_match('/^\d{1,13}(\.\d{1,2})?$/', $amountString)) {
                throw ValidationException::withMessages([
                    'amount' => ['The payment amount may have at most 2 decimal places and up to 13 integer digits.'],
                ]);
            }

            $amount = bcadd($amountString, '0', 2);
            if (bccomp($amount, '0', 2) <= 0) {
                throw ValidationException::withMessages([
                    'amount' => ['The payment amount must be greater than zero.'],
                ]);
            }

            $balanceDue = bcsub((string) $lockedInvoice->grand_total, (string) $lockedInvoice->paid_amount, 2);
            if (bccomp($amount, $balanceDue, 2) > 0) {
                throw ValidationException::withMessages([
                    'amount' => ["The payment amount ({$amount}) exceeds the remaining balance due ({$balanceDue})."],
                ]);
            }

            $paymentDate = trim((string) ($data['payment_date'] ?? ''));
            $parsedDate = CarbonImmutable::createFromFormat('!Y-m-d', $paymentDate);
            if ($parsedDate === false || $parsedDate->format('Y-m-d') !== $paymentDate) {
                throw ValidationException::withMessages([
                    'payment_date' => ['The payment date must be a valid YYYY-MM-DD date.'],
                ]);
            }

            $methodValue = $data['payment_method'] instanceof PaymentMethod
                ? $data['payment_method']->value
                : (string) ($data['payment_method'] ?? '');
            $paymentMethod = PaymentMethod::tryFrom($methodValue);
            if ($paymentMethod === null) {
                throw ValidationException::withMessages([
                    'payment_method' => ['The selected payment method is invalid.'],
                ]);
            }

            $paymentNumber = $this->numberGenerator->generate('PAY');

            $payment = SupplierInvoicePayment::query()->create([
                'payment_number' => $paymentNumber,
                'supplier_invoice_id' => $lockedInvoice->id,
                'payment_date' => $paymentDate,
                'amount' => $amount,
                'payment_method' => $paymentMethod,
                'reference_number' => $this->nullableTrimmed($data['reference_number'] ?? null),
                'notes' => $this->nullableTrimmed($data['notes'] ?? null),
                'status' => SupplierPaymentStatus::Posted,
                'created_by' => $actor->id,
            ]);

            $this->recomputeInvoicePaymentState($lockedInvoice);

            AuditLogger::record(
                'SupplierInvoicePayment',
                'created',
                "Recorded payment {$payment->payment_number} ({$amount}) for supplier invoice {$lockedInvoice->invoice_number}.",
                $payment,
                [
                    'payment_number' => $payment->payment_number,
                    'invoice_number' => $lockedInvoice->invoice_number,
                    'amount' => $amount,
                    'payment_method' => $paymentMethod->value,
                ],
                $actor,
            );

            return $payment;
        });
    }

    public function voidPayment(User $actor, SupplierInvoicePayment $payment, string $reason): SupplierInvoicePayment
    {
        return DB::transaction(function () use ($actor, $payment, $reason): SupplierInvoicePayment {
            $purchaseOrderId = SupplierInvoice::query()
                ->whereKey($payment->supplier_invoice_id)
                ->value('purchase_order_id');
            $po = $this->lockPurchaseOrderById((int) $purchaseOrderId);
            abort_unless($actor->canAccessWarehouse((int) $po->warehouse_id), 403, 'You do not have access to this warehouse.');

            // Canonical lock order: lock purchase_orders -> supplier_invoices -> supplier_invoice_payments.
            $lockedInvoice = $this->lockSupplierInvoice((int) $payment->supplier_invoice_id);

            $lockedPayment = SupplierInvoicePayment::query()
                ->whereKey($payment->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedPayment->status !== SupplierPaymentStatus::Posted) {
                throw ValidationException::withMessages([
                    'status' => ['Only posted payments can be voided.'],
                ]);
            }

            $normalizedReason = trim($reason);
            if ($normalizedReason === '') {
                throw ValidationException::withMessages([
                    'void_reason' => ['The void reason field is required.'],
                ]);
            }

            $lockedPayment->update([
                'status' => SupplierPaymentStatus::Void,
                'voided_by' => $actor->id,
                'voided_at' => now(),
                'void_reason' => $normalizedReason,
            ]);

            $this->recomputeInvoicePaymentState($lockedInvoice);

            AuditLogger::record(
                'SupplierInvoicePayment',
                'voided',
                "Voided payment {$lockedPayment->payment_number} for supplier invoice {$lockedInvoice->invoice_number}.",
                $lockedPayment,
                [
                    'payment_number' => $lockedPayment->payment_number,
                    'invoice_number' => $lockedInvoice->invoice_number,
                    'amount' => bcadd((string) $lockedPayment->amount, '0', 2),
                    'payment_method' => $lockedPayment->payment_method->value,
                    'void_reason' => $normalizedReason,
                ],
                $actor,
            );

            return $lockedPayment;
        });
    }

    private function recomputeInvoicePaymentState(SupplierInvoice $lockedInvoice): void
    {
        $rawSum = SupplierInvoicePayment::query()
            ->where('supplier_invoice_id', $lockedInvoice->id)
            ->where('status', SupplierPaymentStatus::Posted->value)
            ->sum('amount');

        $paidAmount = bcadd((string) ($rawSum ?? '0'), '0', 2);
        $grandTotal = bcadd((string) $lockedInvoice->grand_total, '0', 2);

        if (bccomp($paidAmount, $grandTotal, 2) === 0) {
            $nextStatus = SupplierInvoiceStatus::Paid;
        } elseif (bccomp($paidAmount, '0', 2) > 0) {
            $nextStatus = SupplierInvoiceStatus::PartiallyPaid;
        } else {
            $nextStatus = SupplierInvoiceStatus::Unpaid;
        }

        $lockedInvoice->update([
            'paid_amount' => $paidAmount,
            'status' => $nextStatus,
        ]);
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

    /**
     * Reject non-existent or cross-PO goods receipt IDs without row locks to prevent lock-order inversion.
     *
     * @param  list<int>  $grIds
     */
    private function assertGoodsReceiptsBelongToPurchaseOrderWithoutLock(User $actor, PurchaseOrder $po, array $grIds): void
    {
        if ($grIds === []) {
            throw ValidationException::withMessages([
                'goods_receipt_ids' => ['Select at least one posted goods receipt.'],
            ]);
        }

        $rows = GoodsReceipt::query()
            ->whereIn('id', $grIds)
            ->get(['id', 'purchase_order_id', 'warehouse_id', 'receipt_number'])
            ->keyBy('id');

        if (! $actor->hasAllWarehouseAccess()) {
            $accessibleIds = $actor->accessibleWarehouseIds() ?? [];
            $hasOutOfScope = $rows->contains(
                static fn (GoodsReceipt $row): bool => ! in_array((int) $row->warehouse_id, $accessibleIds, true),
            );

            abort_if($hasOutOfScope, 403, 'You do not have access to one or more selected goods receipts.');
        }

        foreach ($grIds as $grId) {
            $row = $rows->get($grId);

            if ($row === null) {
                throw ValidationException::withMessages([
                    'goods_receipt_ids' => ["Goods receipt #{$grId} does not exist."],
                ]);
            }

            if ((int) $row->purchase_order_id !== (int) $po->id) {
                throw ValidationException::withMessages([
                    'goods_receipt_ids' => ["Goods receipt {$row->receipt_number} does not belong to purchase order {$po->po_number}."],
                ]);
            }
        }
    }

    /**
     * Lock goods receipts belonging strictly to the given purchase order in ascending ID order.
     *
     * @param  list<int>  $grIds
     * @return Collection<int, GoodsReceipt>
     */
    private function lockGoodsReceiptsByIds(int $purchaseOrderId, array $grIds): Collection
    {
        if ($grIds === []) {
            return new Collection;
        }

        return GoodsReceipt::query()
            ->where('purchase_order_id', $purchaseOrderId)
            ->whereIn('id', $grIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');
    }

    private function lockSupplierInvoice(int $invoiceId): SupplierInvoice
    {
        return SupplierInvoice::query()
            ->whereKey($invoiceId)
            ->lockForUpdate()
            ->firstOrFail();
    }

    /**
     * @return list<int>
     */
    private function fetchAttachedGoodsReceiptIds(int $invoiceId): array
    {
        $ids = DB::table('supplier_invoice_goods_receipts')
            ->where('supplier_invoice_id', $invoiceId)
            ->orderBy('goods_receipt_id')
            ->pluck('goods_receipt_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();

        sort($ids);

        return array_values(array_unique($ids));
    }

    /**
     * @return list<int>
     */
    private function normalizeGoodsReceiptIds(mixed $rawIds): array
    {
        if (! is_array($rawIds) || $rawIds === []) {
            throw ValidationException::withMessages([
                'goods_receipt_ids' => ['Select at least one posted goods receipt.'],
            ]);
        }

        $ids = [];
        foreach ($rawIds as $rawId) {
            $id = (int) $rawId;
            if ($id <= 0) {
                throw ValidationException::withMessages([
                    'goods_receipt_ids' => ['Invalid goods receipt selection.'],
                ]);
            }
            $ids[] = $id;
        }

        $unique = array_values(array_unique($ids));
        sort($unique);

        return $unique;
    }

    /**
     * @param  list<int>  $grIds
     * @param  Collection<int, GoodsReceipt>  $lockedGrs
     */
    private function assertGoodsReceiptsMatchable(
        PurchaseOrder $po,
        array $grIds,
        Collection $lockedGrs,
        ?int $excludeInvoiceId,
    ): void {
        if ($grIds === []) {
            throw ValidationException::withMessages([
                'goods_receipt_ids' => ['Select at least one posted goods receipt.'],
            ]);
        }

        foreach ($grIds as $grId) {
            $gr = $lockedGrs->get($grId);

            if ($gr === null) {
                throw ValidationException::withMessages([
                    'goods_receipt_ids' => ["Goods receipt #{$grId} does not exist."],
                ]);
            }

            if ((int) $gr->purchase_order_id !== (int) $po->id) {
                throw ValidationException::withMessages([
                    'goods_receipt_ids' => ["Goods receipt {$gr->receipt_number} does not belong to purchase order {$po->po_number}."],
                ]);
            }

            if ($gr->status !== GoodsReceiptStatus::Posted) {
                throw ValidationException::withMessages([
                    'goods_receipt_ids' => ["Goods receipt {$gr->receipt_number} must be posted before invoicing."],
                ]);
            }
        }

        $claimQuery = DB::table('supplier_invoice_goods_receipts')
            ->whereIn('goods_receipt_id', $grIds)
            ->where('is_active_claim', true);

        if ($excludeInvoiceId !== null) {
            $claimQuery->where('supplier_invoice_id', '!=', $excludeInvoiceId);
        }

        $claimedGrIds = $claimQuery
            ->pluck('goods_receipt_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();

        if ($claimedGrIds !== []) {
            $numbers = array_map(
                static fn (int $grId): string => $lockedGrs->get($grId)?->receipt_number ?? "#{$grId}",
                $claimedGrIds,
            );

            throw ValidationException::withMessages([
                'goods_receipt_ids' => [
                    'One or more goods receipts are already claimed by an active supplier invoice: '.implode(', ', $numbers).'.',
                ],
            ]);
        }
    }

    private function normalizeSupplierInvoiceNumber(mixed $raw): string
    {
        if (! is_string($raw)) {
            throw ValidationException::withMessages([
                'supplier_invoice_number' => ['The supplier invoice number field is required.'],
            ]);
        }

        $trimmed = trim($raw);
        if ($trimmed === '') {
            throw ValidationException::withMessages([
                'supplier_invoice_number' => ['The supplier invoice number field is required.'],
            ]);
        }

        return $trimmed;
    }

    private function assertUniqueActiveSupplierInvoiceNumber(int $supplierId, string $supplierInvoiceNumber, ?int $excludeInvoiceId): void
    {
        $query = SupplierInvoice::query()
            ->where('supplier_id', $supplierId)
            ->whereRaw('LOWER(supplier_invoice_number) = ?', [mb_strtolower($supplierInvoiceNumber)])
            ->whereNotIn('status', [SupplierInvoiceStatus::Cancelled->value, SupplierInvoiceStatus::Void->value]);

        if ($excludeInvoiceId !== null) {
            $query->where('id', '!=', $excludeInvoiceId);
        }

        if ($query->exists()) {
            throw ValidationException::withMessages([
                'supplier_invoice_number' => ['This supplier invoice number is already recorded for the selected supplier.'],
            ]);
        }
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function resolveDates(string $rawInvoiceDate, mixed $rawDueDate, int $paymentTermsDays): array
    {
        $invoiceDate = trim($rawInvoiceDate);
        $parsedInvoice = CarbonImmutable::createFromFormat('!Y-m-d', $invoiceDate);

        if ($parsedInvoice === false || $parsedInvoice->format('Y-m-d') !== $invoiceDate) {
            throw ValidationException::withMessages([
                'invoice_date' => ['The invoice date must be a valid YYYY-MM-DD date.'],
            ]);
        }

        $trimmedDue = is_string($rawDueDate) ? trim($rawDueDate) : '';

        if ($trimmedDue === '') {
            $dueDate = $parsedInvoice->addDays(max(0, $paymentTermsDays))->toDateString();
        } else {
            $parsedDue = CarbonImmutable::createFromFormat('!Y-m-d', $trimmedDue);
            if ($parsedDue === false || $parsedDue->format('Y-m-d') !== $trimmedDue) {
                throw ValidationException::withMessages([
                    'due_date' => ['The due date must be a valid YYYY-MM-DD date.'],
                ]);
            }

            if ($parsedDue->lessThan($parsedInvoice)) {
                throw ValidationException::withMessages([
                    'due_date' => ['The due date must be on or after the invoice date.'],
                ]);
            }

            $dueDate = $trimmedDue;
        }

        return [$invoiceDate, $dueDate];
    }

    /**
     * Aggregate linked goods_receipt_items per purchase_order_item_id and compute strict PO-priced totals.
     *
     * @param  list<int>  $grIds
     * @param  Collection<int, PurchaseOrderItem>  $poItems
     * @return array{
     *     0: list<array{purchase_order_item_id: int, product_id: int, quantity: int, unit_price: string, line_total: string}>,
     *     1: array{subtotal: string, tax_amount: string, grand_total: string, lines: list<array{line_total: string}>}
     * }
     */
    private function aggregateAndCalculateTotals(array $grIds, Collection $poItems, string $taxRate): array
    {
        $grItems = GoodsReceiptItem::query()
            ->whereIn('goods_receipt_id', $grIds)
            ->orderBy('purchase_order_item_id')
            ->orderBy('id')
            ->get();

        if ($grItems->isEmpty()) {
            throw ValidationException::withMessages([
                'goods_receipt_ids' => ['Selected goods receipts do not contain any line items to invoice.'],
            ]);
        }

        $grouped = [];
        foreach ($grItems as $grItem) {
            $poItemId = (int) $grItem->purchase_order_item_id;
            $grouped[$poItemId] = ($grouped[$poItemId] ?? 0) + (int) $grItem->quantity;
        }
        ksort($grouped);

        $calcLines = [];
        $meta = [];

        foreach ($grouped as $poItemId => $quantity) {
            $poItem = $poItems->get($poItemId);

            if ($poItem === null) {
                throw ValidationException::withMessages([
                    'goods_receipt_ids' => ["Goods receipt item references invalid purchase order item #{$poItemId}."],
                ]);
            }

            if ($quantity <= 0) {
                throw ValidationException::withMessages([
                    'goods_receipt_ids' => ['Aggregated quantity for each line item must be greater than zero.'],
                ]);
            }

            // Strict 3-way matching: lock unit_price strictly to purchase_order_items.unit_price (DPP).
            $unitPrice = bcadd((string) $poItem->unit_price, '0', 2);

            if (bccomp($unitPrice, '0', 2) <= 0) {
                throw ValidationException::withMessages([
                    'goods_receipt_ids' => ['Purchase order item unit price must be greater than zero.'],
                ]);
            }

            $calcLines[] = [
                'ordered_qty' => $quantity,
                'unit_price' => $unitPrice,
            ];

            $meta[] = [
                'purchase_order_item_id' => $poItem->id,
                'product_id' => (int) $poItem->product_id,
                'quantity' => $quantity,
                'unit_price' => $unitPrice,
            ];
        }

        $totals = PurchaseOrderService::calculateTotals($calcLines, $taxRate);
        $this->assertTotalsWithinDecimalRange($totals);

        if (bccomp($totals['grand_total'], '0', 2) <= 0) {
            throw ValidationException::withMessages([
                'goods_receipt_ids' => ['Computed invoice grand total must be greater than zero.'],
            ]);
        }

        $aggregatedItems = [];
        foreach ($meta as $index => $row) {
            $aggregatedItems[] = [
                ...$row,
                'line_total' => $totals['lines'][$index]['line_total'],
            ];
        }

        return [$aggregatedItems, $totals];
    }

    /**
     * @param  array{subtotal: string, tax_amount: string, grand_total: string, lines: list<array{line_total: string}>}  $totals
     */
    private function assertTotalsWithinDecimalRange(array $totals): void
    {
        $errors = [];

        foreach ($totals['lines'] as $line) {
            if (bccomp($line['line_total'], self::MAX_DECIMAL_15_2, 2) > 0) {
                $errors['goods_receipt_ids'][] = 'Invoice line total exceeds the maximum supported amount of '.self::MAX_DECIMAL_15_2.'.';
                break;
            }
        }

        if (bccomp($totals['subtotal'], self::MAX_DECIMAL_15_2, 2) > 0) {
            $errors['goods_receipt_ids'][] = 'Invoice subtotal exceeds the maximum supported amount of '.self::MAX_DECIMAL_15_2.'.';
        }

        if (bccomp($totals['tax_amount'], self::MAX_DECIMAL_15_2, 2) > 0) {
            $errors['goods_receipt_ids'][] = 'Calculated tax amount exceeds the maximum supported amount of '.self::MAX_DECIMAL_15_2.'.';
        }

        if (bccomp($totals['grand_total'], self::MAX_DECIMAL_15_2, 2) > 0) {
            $errors['goods_receipt_ids'][] = 'Invoice grand total exceeds the maximum supported amount of '.self::MAX_DECIMAL_15_2.'.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * @param  list<array{purchase_order_item_id: int, product_id: int, quantity: int, unit_price: string, line_total: string}>  $items
     */
    private function insertItems(SupplierInvoice $invoice, array $items): void
    {
        foreach ($items as $item) {
            $invoice->items()->create($item);
        }
    }

    /**
     * @param  list<int>  $grIds
     * @param  Collection<int, GoodsReceipt>  $lockedGrs
     * @return list<string>
     */
    private function extractReceiptNumbers(array $grIds, Collection $lockedGrs): array
    {
        return array_values(array_map(
            static fn (int $grId): string => $lockedGrs->get($grId)?->receipt_number ?? "#{$grId}",
            $grIds,
        ));
    }

    private function rethrowUniqueViolationAsValidation(QueryException $e): void
    {
        $sqlState = $e->errorInfo[0] ?? $e->getCode();

        if ($sqlState !== '23505') {
            return;
        }

        $message = $e->getMessage();

        if (str_contains($message, 'supplier_invoices_active_supplier_number_unique')) {
            throw ValidationException::withMessages([
                'supplier_invoice_number' => ['This supplier invoice number is already recorded for the selected supplier.'],
            ]);
        }

        if (str_contains($message, 'supplier_invoice_goods_receipts_active_gr_unique')) {
            throw ValidationException::withMessages([
                'goods_receipt_ids' => ['One or more selected goods receipts are already claimed by an active supplier invoice.'],
            ]);
        }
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
