<?php

namespace App\Services\Sales;

use App\Enums\CustomerPaymentStatus;
use App\Enums\DeliveryOrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\SalesInvoiceStatus;
use App\Enums\SalesOrderStatus;
use App\Models\Customer;
use App\Models\CustomerPayment;
use App\Models\DeliveryOrder;
use App\Models\SalesInvoice;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Models\User;
use App\Services\Inventory\DocumentNumberGenerator;
use App\Support\AuditLogger;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

class SalesInvoiceService
{
    private const MAX_DECIMAL_15_2 = '9999999999999.99';

    public function __construct(
        private readonly DocumentNumberGenerator $numberGenerator,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function createDraft(User $actor, array $data): SalesInvoice
    {
        try {
            return DB::transaction(function () use ($actor, $data): SalesInvoice {
                // Canonical lock order: sales_orders -> sales_order_items (id ASC) -> delivery_orders (id ASC)
                $so = $this->lockSalesOrderById((int) $data['sales_order_id']);
                abort_unless($actor->canAccessWarehouse((int) $so->warehouse_id), 403, 'You do not have access to this warehouse.');
                $soItems = $this->lockSalesOrderItems($so);

                $this->assertSalesOrderInvoicable($so);

                $doIds = $this->normalizeDeliveryOrderIds($data['delivery_order_ids'] ?? []);
                $this->assertDeliveryOrdersBelongToSalesOrderWithoutLock($actor, $so, $doIds);
                $lockedDos = $this->lockDeliveryOrdersByIds((int) $so->id, $doIds);

                $this->assertDeliveryOrdersClaimable($so, $doIds, $lockedDos, null);

                [$invoiceDate, $dueDate] = $this->resolveDates(
                    (string) $data['invoice_date'],
                    $data['due_date'] ?? null,
                    (int) $so->payment_terms_days,
                );

                [$aggregatedItems, $totals, $totalCogs] = $this->aggregateAndCalculateTotals(
                    $doIds,
                    $soItems,
                    (string) $so->tax_rate,
                );

                $invoiceNumber = $this->numberGenerator->generate('INV');

                // Intentionally allowed even if customer or product was deactivated post-SO-confirm (Spec §5.2 #5).
                $invoice = SalesInvoice::query()->create([
                    'invoice_number' => $invoiceNumber,
                    'sales_order_id' => $so->id,
                    'customer_id' => $so->customer_id,
                    'invoice_date' => $invoiceDate,
                    'due_date' => $dueDate,
                    'tax_rate' => bcadd((string) $so->tax_rate, '0', 2),
                    'subtotal' => $totals['subtotal'],
                    'tax_amount' => $totals['tax_amount'],
                    'grand_total' => $totals['grand_total'],
                    'total_cogs' => $totalCogs,
                    'paid_amount' => '0.00',
                    'status' => SalesInvoiceStatus::Draft,
                    'notes' => $this->nullableTrimmed($data['notes'] ?? null),
                    'created_by' => $actor->id,
                ]);

                $now = now();
                $pivotRows = array_map(static fn (int $doId): array => [
                    'sales_invoice_id' => $invoice->id,
                    'delivery_order_id' => $doId,
                    'is_active_claim' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ], $doIds);
                DB::table('sales_invoice_delivery_orders')->insert($pivotRows);

                $this->insertItems($invoice, $aggregatedItems);

                AuditLogger::record(
                    'SalesInvoice',
                    'created',
                    "Created sales invoice draft {$invoice->invoice_number} for {$so->so_number}.",
                    $invoice,
                    [
                        'invoice_number' => $invoice->invoice_number,
                        'so_number' => $so->so_number,
                        'linked_do_numbers' => $this->extractDeliveryNumbers($doIds, $lockedDos),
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
    public function updateDraft(User $actor, SalesInvoice $invoice, array $data): SalesInvoice
    {
        try {
            return DB::transaction(function () use ($actor, $invoice, $data): SalesInvoice {
                // Canonical lock order: sales_orders -> sales_order_items (id ASC) -> union(old, new) delivery_orders (id ASC) -> sales_invoices
                $so = $this->lockSalesOrderById((int) $invoice->sales_order_id);
                abort_unless($actor->canAccessWarehouse((int) $so->warehouse_id), 403, 'You do not have access to this warehouse.');
                $soItems = $this->lockSalesOrderItems($so);

                $existingDoIds = $this->fetchAttachedDeliveryOrderIds((int) $invoice->id);
                $newDoIds = $this->normalizeDeliveryOrderIds($data['delivery_order_ids'] ?? []);
                $this->assertDeliveryOrdersBelongToSalesOrderWithoutLock($actor, $so, $newDoIds);
                $unionDoIds = array_values(array_unique(array_merge($existingDoIds, $newDoIds)));
                sort($unionDoIds);

                $lockedDos = $this->lockDeliveryOrdersByIds((int) $so->id, $unionDoIds);
                $lockedInvoice = $this->lockSalesInvoice((int) $invoice->id);

                if ($lockedInvoice->status !== SalesInvoiceStatus::Draft) {
                    throw ValidationException::withMessages([
                        'status' => ['Only draft sales invoices can be edited.'],
                    ]);
                }

                $this->assertSalesOrderInvoicable($so);
                $this->assertDeliveryOrdersClaimable($so, $newDoIds, $lockedDos, (int) $lockedInvoice->id);

                [$invoiceDate, $dueDate] = $this->resolveDates(
                    (string) $data['invoice_date'],
                    $data['due_date'] ?? null,
                    (int) $so->payment_terms_days,
                );

                [$aggregatedItems, $totals, $totalCogs] = $this->aggregateAndCalculateTotals(
                    $newDoIds,
                    $soItems,
                    (string) $so->tax_rate,
                );

                $lockedInvoice->update([
                    'invoice_date' => $invoiceDate,
                    'due_date' => $dueDate,
                    'tax_rate' => bcadd((string) $so->tax_rate, '0', 2),
                    'subtotal' => $totals['subtotal'],
                    'tax_amount' => $totals['tax_amount'],
                    'grand_total' => $totals['grand_total'],
                    'total_cogs' => $totalCogs,
                    'notes' => $this->nullableTrimmed($data['notes'] ?? null),
                ]);

                // Remove deselected draft pivot rows cleanly so re-selecting a DO before posting never trips UNIQUE (sales_invoice_id, delivery_order_id).
                $removedDoIds = array_values(array_diff($existingDoIds, $newDoIds));
                $addedDoIds = array_values(array_diff($newDoIds, $existingDoIds));
                $keptDoIds = array_values(array_intersect($existingDoIds, $newDoIds));
                $now = now();

                if ($removedDoIds !== []) {
                    DB::table('sales_invoice_delivery_orders')
                        ->where('sales_invoice_id', $lockedInvoice->id)
                        ->whereIn('delivery_order_id', $removedDoIds)
                        ->delete();
                }

                if ($addedDoIds !== []) {
                    $insertRows = array_map(static fn (int $doId): array => [
                        'sales_invoice_id' => $lockedInvoice->id,
                        'delivery_order_id' => $doId,
                        'is_active_claim' => true,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ], $addedDoIds);
                    DB::table('sales_invoice_delivery_orders')->insert($insertRows);
                }

                if ($keptDoIds !== []) {
                    DB::table('sales_invoice_delivery_orders')
                        ->where('sales_invoice_id', $lockedInvoice->id)
                        ->whereIn('delivery_order_id', $keptDoIds)
                        ->update([
                            'is_active_claim' => true,
                            'updated_at' => $now,
                        ]);
                }

                $lockedInvoice->items()->delete();
                $this->insertItems($lockedInvoice, $aggregatedItems);

                AuditLogger::record(
                    'SalesInvoice',
                    'updated',
                    "Updated sales invoice draft {$lockedInvoice->invoice_number} for {$so->so_number}.",
                    $lockedInvoice,
                    [
                        'invoice_number' => $lockedInvoice->invoice_number,
                        'so_number' => $so->so_number,
                        'linked_do_numbers' => $this->extractDeliveryNumbers($newDoIds, $lockedDos),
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

    public function cancelDraft(User $actor, SalesInvoice $invoice, ?string $reason = null): SalesInvoice
    {
        return DB::transaction(function () use ($actor, $invoice, $reason): SalesInvoice {
            // Canonical lock order: sales_orders -> delivery_orders (id ASC) -> sales_invoices
            $so = $this->lockSalesOrderById((int) $invoice->sales_order_id);
            abort_unless($actor->canAccessWarehouse((int) $so->warehouse_id), 403, 'You do not have access to this warehouse.');
            $attachedDoIds = $this->fetchAttachedDeliveryOrderIds((int) $invoice->id);
            $lockedDos = $this->lockDeliveryOrdersByIds((int) $so->id, $attachedDoIds);
            $lockedInvoice = $this->lockSalesInvoice((int) $invoice->id);

            if ($lockedInvoice->status !== SalesInvoiceStatus::Draft) {
                throw ValidationException::withMessages([
                    'status' => ['Only draft sales invoices can be cancelled.'],
                ]);
            }

            $normalizedReason = $this->nullableTrimmed($reason);
            $now = now();

            $lockedInvoice->update([
                'status' => SalesInvoiceStatus::Cancelled,
                'cancelled_by' => $actor->id,
                'cancelled_at' => $now,
                'cancellation_reason' => $normalizedReason,
            ]);

            // Preserve pivot rows for historical audit trail; release DO claim only.
            DB::table('sales_invoice_delivery_orders')
                ->where('sales_invoice_id', $lockedInvoice->id)
                ->update([
                    'is_active_claim' => false,
                    'updated_at' => $now,
                ]);

            AuditLogger::record(
                'SalesInvoice',
                'cancelled_draft',
                "Cancelled sales invoice draft {$lockedInvoice->invoice_number} for {$so->so_number}.",
                $lockedInvoice,
                [
                    'invoice_number' => $lockedInvoice->invoice_number,
                    'so_number' => $so->so_number,
                    'linked_do_numbers' => $this->extractDeliveryNumbers($attachedDoIds, $lockedDos),
                    'grand_total' => (string) $lockedInvoice->grand_total,
                    'cancellation_reason' => $normalizedReason,
                ],
                $actor,
            );

            return $lockedInvoice;
        });
    }

    public function post(User $actor, SalesInvoice $invoice): SalesInvoice
    {
        try {
            return DB::transaction(function () use ($actor, $invoice): SalesInvoice {
                // Canonical lock order: customers -> sales_orders -> delivery_orders (id ASC) -> sales_invoices
                $salesOrderId = (int) (SalesInvoice::query()->whereKey($invoice->id)->value('sales_order_id') ?? abort(404));
                [, $so] = $this->lockCustomerAndSalesOrder($salesOrderId, 'posting this sales invoice');
                abort_unless($actor->canAccessWarehouse((int) $so->warehouse_id), 403, 'You do not have access to this warehouse.');
                $attachedDoIds = $this->fetchAttachedDeliveryOrderIds((int) $invoice->id);
                $lockedDos = $this->lockDeliveryOrdersByIds((int) $so->id, $attachedDoIds);
                $lockedInvoice = $this->lockSalesInvoice((int) $invoice->id);

                if ((int) $lockedInvoice->sales_order_id !== (int) $so->id) {
                    throw ValidationException::withMessages([
                        'sales_order_id' => ['The sales invoice sales order was modified concurrently. Please retry posting this sales invoice.'],
                    ]);
                }

                if ($lockedInvoice->status !== SalesInvoiceStatus::Draft) {
                    throw ValidationException::withMessages([
                        'status' => ['Only draft sales invoices can be posted.'],
                    ]);
                }

                $activeClaimDoIds = DB::table('sales_invoice_delivery_orders')
                    ->where('sales_invoice_id', $lockedInvoice->id)
                    ->where('is_active_claim', true)
                    ->orderBy('delivery_order_id')
                    ->pluck('delivery_order_id')
                    ->map(static fn (mixed $id): int => (int) $id)
                    ->all();

                if ($activeClaimDoIds === []) {
                    throw ValidationException::withMessages([
                        'delivery_order_ids' => ['Sales invoice must have at least one actively claimed delivery order before posting.'],
                    ]);
                }

                foreach ($activeClaimDoIds as $doId) {
                    $do = $lockedDos->get($doId);

                    if ($do === null || (int) $do->sales_order_id !== (int) $so->id || $do->status !== DeliveryOrderStatus::Posted) {
                        throw ValidationException::withMessages([
                            'delivery_order_ids' => ['All linked delivery orders must belong to the parent sales order and remain posted.'],
                        ]);
                    }
                }

                if ($lockedInvoice->items()->count() === 0 || bccomp((string) $lockedInvoice->grand_total, '0.00', 2) <= 0) {
                    throw ValidationException::withMessages([
                        'items' => ['Sales invoice must contain valid items with a grand total greater than zero.'],
                    ]);
                }

                // Posting is intentionally allowed even if customer or product was deactivated post-SO-confirm (Spec §5.2 #5).
                $lockedInvoice->update([
                    'status' => SalesInvoiceStatus::Unpaid,
                    'posted_by' => $actor->id,
                    'posted_at' => now(),
                ]);

                AuditLogger::record(
                    'SalesInvoice',
                    'posted',
                    "Posted sales invoice {$lockedInvoice->invoice_number} for {$so->so_number}.",
                    $lockedInvoice,
                    [
                        'invoice_number' => $lockedInvoice->invoice_number,
                        'so_number' => $so->so_number,
                        'linked_do_numbers' => $this->extractDeliveryNumbers($activeClaimDoIds, $lockedDos),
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

    public function void(User $actor, SalesInvoice $invoice, string $reason): SalesInvoice
    {
        return DB::transaction(function () use ($actor, $invoice, $reason): SalesInvoice {
            // Canonical lock order: customers -> sales_orders -> delivery_orders (id ASC) -> sales_invoices
            $salesOrderId = (int) (SalesInvoice::query()->whereKey($invoice->id)->value('sales_order_id') ?? abort(404));
            [, $so] = $this->lockCustomerAndSalesOrder($salesOrderId, 'voiding this sales invoice');
            abort_unless($actor->canAccessWarehouse((int) $so->warehouse_id), 403, 'You do not have access to this warehouse.');
            $attachedDoIds = $this->fetchAttachedDeliveryOrderIds((int) $invoice->id);
            $lockedDos = $this->lockDeliveryOrdersByIds((int) $so->id, $attachedDoIds);
            $lockedInvoice = $this->lockSalesInvoice((int) $invoice->id);

            if ((int) $lockedInvoice->sales_order_id !== (int) $so->id) {
                throw ValidationException::withMessages([
                    'sales_order_id' => ['The sales invoice sales order was modified concurrently. Please retry voiding this sales invoice.'],
                ]);
            }

            if ($lockedInvoice->status !== SalesInvoiceStatus::Unpaid || bccomp((string) $lockedInvoice->paid_amount, '0.00', 2) !== 0) {
                throw ValidationException::withMessages([
                    'status' => ['Only unpaid sales invoices with zero paid amount can be voided. Void active payments first.'],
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
                'status' => SalesInvoiceStatus::Void,
                'voided_by' => $actor->id,
                'voided_at' => $now,
                'void_reason' => $normalizedReason,
            ]);

            // Preserve pivot rows for historical audit trail; release DO claim only.
            DB::table('sales_invoice_delivery_orders')
                ->where('sales_invoice_id', $lockedInvoice->id)
                ->update([
                    'is_active_claim' => false,
                    'updated_at' => $now,
                ]);

            AuditLogger::record(
                'SalesInvoice',
                'voided',
                "Voided sales invoice {$lockedInvoice->invoice_number} for {$so->so_number}.",
                $lockedInvoice,
                [
                    'invoice_number' => $lockedInvoice->invoice_number,
                    'so_number' => $so->so_number,
                    'linked_do_numbers' => $this->extractDeliveryNumbers($attachedDoIds, $lockedDos),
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
    public function recordPayment(User $actor, SalesInvoice $invoice, array $data): CustomerPayment
    {
        return DB::transaction(function () use ($actor, $invoice, $data): CustomerPayment {
            // Canonical lock order: customers -> sales_orders -> sales_invoices
            $salesOrderId = (int) (SalesInvoice::query()->whereKey($invoice->id)->value('sales_order_id') ?? abort(404));
            [, $so] = $this->lockCustomerAndSalesOrder($salesOrderId, 'recording this payment');
            abort_unless($actor->canAccessWarehouse((int) $so->warehouse_id), 403, 'You do not have access to this warehouse.');

            $lockedInvoice = $this->lockSalesInvoice((int) $invoice->id);

            if ((int) $lockedInvoice->sales_order_id !== (int) $so->id) {
                throw ValidationException::withMessages([
                    'sales_order_id' => ['The sales invoice sales order was modified concurrently. Please retry recording this payment.'],
                ]);
            }

            if (! in_array($lockedInvoice->status, [SalesInvoiceStatus::Unpaid, SalesInvoiceStatus::PartiallyPaid], true)) {
                throw ValidationException::withMessages([
                    'status' => ['Payments can only be recorded for unpaid or partially paid sales invoices.'],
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
            $year = $parsedDate !== false ? (int) $parsedDate->format('Y') : 0;
            if ($parsedDate === false || $parsedDate->format('Y-m-d') !== $paymentDate || $year < 1900 || $year > 9999) {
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

            $paymentNumber = $this->numberGenerator->generate('RCP');

            $payment = CustomerPayment::query()->create([
                'payment_number' => $paymentNumber,
                'sales_invoice_id' => $lockedInvoice->id,
                'payment_date' => $paymentDate,
                'amount' => $amount,
                'payment_method' => $paymentMethod,
                'reference_number' => $this->nullableTrimmed($data['reference_number'] ?? null),
                'notes' => $this->nullableTrimmed($data['notes'] ?? null),
                'status' => CustomerPaymentStatus::Posted,
                'created_by' => $actor->id,
            ]);

            $this->recomputeInvoicePaymentState($lockedInvoice);

            AuditLogger::record(
                'CustomerPayment',
                'created',
                "Recorded customer payment {$payment->payment_number} ({$amount}) for sales invoice {$lockedInvoice->invoice_number}.",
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

    public function voidPayment(User $actor, CustomerPayment $payment, string $reason): CustomerPayment
    {
        return DB::transaction(function () use ($actor, $payment, $reason): CustomerPayment {
            // Canonical lock order: customers -> sales_orders -> sales_invoices -> customer_payments
            $salesInvoiceId = (int) (CustomerPayment::query()->whereKey($payment->id)->value('sales_invoice_id') ?? abort(404));
            $salesOrderId = (int) (SalesInvoice::query()->whereKey($salesInvoiceId)->value('sales_order_id') ?? abort(404));
            [, $so] = $this->lockCustomerAndSalesOrder($salesOrderId, 'voiding this payment');
            abort_unless($actor->canAccessWarehouse((int) $so->warehouse_id), 403, 'You do not have access to this warehouse.');

            $lockedInvoice = $this->lockSalesInvoice($salesInvoiceId);

            if ((int) $lockedInvoice->sales_order_id !== (int) $so->id) {
                throw ValidationException::withMessages([
                    'sales_order_id' => ['The sales invoice sales order was modified concurrently. Please retry voiding this payment.'],
                ]);
            }

            $lockedPayment = CustomerPayment::query()
                ->whereKey($payment->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ((int) $lockedPayment->sales_invoice_id !== (int) $lockedInvoice->id) {
                throw ValidationException::withMessages([
                    'sales_invoice_id' => ['The customer payment invoice was modified concurrently. Please retry voiding this payment.'],
                ]);
            }

            if ($lockedPayment->status !== CustomerPaymentStatus::Posted) {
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
                'status' => CustomerPaymentStatus::Void,
                'voided_by' => $actor->id,
                'voided_at' => now(),
                'void_reason' => $normalizedReason,
            ]);

            $this->recomputeInvoicePaymentState($lockedInvoice);

            AuditLogger::record(
                'CustomerPayment',
                'voided',
                "Voided customer payment {$lockedPayment->payment_number} for sales invoice {$lockedInvoice->invoice_number}.",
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

    private function recomputeInvoicePaymentState(SalesInvoice $lockedInvoice): void
    {
        $rawSum = CustomerPayment::query()
            ->where('sales_invoice_id', $lockedInvoice->id)
            ->where('status', CustomerPaymentStatus::Posted->value)
            ->sum('amount');

        $paidAmount = bcadd((string) ($rawSum ?? '0'), '0', 2);
        $grandTotal = bcadd((string) $lockedInvoice->grand_total, '0', 2);

        if (bccomp($paidAmount, $grandTotal, 2) === 0) {
            $nextStatus = SalesInvoiceStatus::Paid;
        } elseif (bccomp($paidAmount, '0', 2) > 0) {
            $nextStatus = SalesInvoiceStatus::PartiallyPaid;
        } else {
            $nextStatus = SalesInvoiceStatus::Unpaid;
        }

        $lockedInvoice->update([
            'paid_amount' => $paidAmount,
            'status' => $nextStatus,
        ]);
    }

    /**
     * @return array{0: Customer, 1: SalesOrder}
     */
    private function lockCustomerAndSalesOrder(int $salesOrderId, string $action): array
    {
        $customerId = (int) (SalesOrder::query()->whereKey($salesOrderId)->value('customer_id') ?? abort(404));
        $customer = Customer::query()->whereKey($customerId)->lockForUpdate()->firstOrFail();
        $so = $this->lockSalesOrderById($salesOrderId);

        if ((int) $so->customer_id !== (int) $customer->id) {
            throw ValidationException::withMessages([
                'customer_id' => ["The sales order customer was modified concurrently. Please retry {$action}."],
            ]);
        }

        return [$customer, $so];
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

    /**
     * @param  list<int>  $doIds
     * @return Collection<int, DeliveryOrder>
     */
    private function lockDeliveryOrdersByIds(int $salesOrderId, array $doIds): Collection
    {
        if ($doIds === []) {
            return new Collection;
        }

        return DeliveryOrder::query()
            ->where('sales_order_id', $salesOrderId)
            ->whereIn('id', $doIds)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');
    }

    private function lockSalesInvoice(int $invoiceId): SalesInvoice
    {
        return SalesInvoice::query()
            ->whereKey($invoiceId)
            ->lockForUpdate()
            ->firstOrFail();
    }

    /**
     * @return list<int>
     */
    private function fetchAttachedDeliveryOrderIds(int $invoiceId): array
    {
        $ids = DB::table('sales_invoice_delivery_orders')
            ->where('sales_invoice_id', $invoiceId)
            ->orderBy('delivery_order_id')
            ->pluck('delivery_order_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();

        sort($ids);

        return array_values(array_unique($ids));
    }

    /**
     * @return list<int>
     */
    private function normalizeDeliveryOrderIds(mixed $rawIds): array
    {
        if (! is_array($rawIds) || $rawIds === []) {
            throw ValidationException::withMessages([
                'delivery_order_ids' => ['Select at least one posted delivery order.'],
            ]);
        }

        $ids = [];
        foreach ($rawIds as $rawId) {
            $id = (int) $rawId;
            if ($id <= 0) {
                throw ValidationException::withMessages([
                    'delivery_order_ids' => ['Invalid delivery order selection.'],
                ]);
            }
            $ids[] = $id;
        }

        $unique = array_values(array_unique($ids));
        sort($unique);

        return $unique;
    }

    private function assertSalesOrderInvoicable(SalesOrder $so): void
    {
        if (! in_array($so->status, [
            SalesOrderStatus::PartiallyDelivered,
            SalesOrderStatus::Delivered,
            SalesOrderStatus::Closed,
        ], true)) {
            throw ValidationException::withMessages([
                'sales_order_id' => ['Sales invoices can only be created or updated for partially delivered, delivered, or closed short sales orders.'],
            ]);
        }
    }

    /**
     * @param  list<int>  $doIds
     */
    private function assertDeliveryOrdersBelongToSalesOrderWithoutLock(User $actor, SalesOrder $so, array $doIds): void
    {
        $rows = DeliveryOrder::query()
            ->whereIn('id', $doIds)
            ->get(['id', 'sales_order_id', 'warehouse_id', 'delivery_number'])
            ->keyBy('id');

        if (! $actor->hasAllWarehouseAccess()) {
            $accessibleIds = $actor->accessibleWarehouseIds() ?? [];
            $hasOutOfScope = $rows->contains(
                static fn (DeliveryOrder $row): bool => ! in_array((int) $row->warehouse_id, $accessibleIds, true),
            );

            abort_if($hasOutOfScope, 403, 'You do not have access to one or more selected delivery orders.');
        }

        foreach ($doIds as $doId) {
            $row = $rows->get($doId);

            if ($row === null) {
                throw ValidationException::withMessages([
                    'delivery_order_ids' => ["Delivery order #{$doId} does not exist."],
                ]);
            }

            if ((int) $row->sales_order_id !== (int) $so->id) {
                throw ValidationException::withMessages([
                    'delivery_order_ids' => ["Delivery order {$row->delivery_number} does not belong to sales order {$so->so_number}."],
                ]);
            }
        }
    }

    /**
     * @param  list<int>  $doIds
     * @param  Collection<int, DeliveryOrder>  $lockedDos
     */
    private function assertDeliveryOrdersClaimable(
        SalesOrder $so,
        array $doIds,
        Collection $lockedDos,
        ?int $excludeInvoiceId,
    ): void {
        foreach ($doIds as $doId) {
            $do = $lockedDos->get($doId);

            if ($do === null) {
                throw ValidationException::withMessages([
                    'delivery_order_ids' => ["Delivery order #{$doId} does not exist."],
                ]);
            }

            if ((int) $do->sales_order_id !== (int) $so->id) {
                throw ValidationException::withMessages([
                    'delivery_order_ids' => ["Delivery order {$do->delivery_number} does not belong to sales order {$so->so_number}."],
                ]);
            }

            if ($do->status !== DeliveryOrderStatus::Posted) {
                throw ValidationException::withMessages([
                    'delivery_order_ids' => ["Delivery order {$do->delivery_number} must be posted before invoicing."],
                ]);
            }
        }

        $claimQuery = DB::table('sales_invoice_delivery_orders')
            ->whereIn('delivery_order_id', $doIds)
            ->where('is_active_claim', true);

        if ($excludeInvoiceId !== null) {
            $claimQuery->where('sales_invoice_id', '!=', $excludeInvoiceId);
        }

        $claimedDoIds = $claimQuery
            ->pluck('delivery_order_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();

        if ($claimedDoIds !== []) {
            $numbers = $this->extractDeliveryNumbers($claimedDoIds, $lockedDos);
            throw ValidationException::withMessages([
                'delivery_order_ids' => ['One or more selected delivery orders are already claimed by an active sales invoice: '.implode(', ', $numbers).'.'],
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

        // COD lock: due_date MUST strictly equal invoice_date when payment_terms_days === 0.
        if ($paymentTermsDays === 0) {
            if ($trimmedDue !== '' && $trimmedDue !== $invoiceDate) {
                throw ValidationException::withMessages([
                    'due_date' => ['Due date must equal invoice date for COD sales orders.'],
                ]);
            }

            return [$invoiceDate, $invoiceDate];
        }

        if ($trimmedDue === '') {
            $dueDate = $parsedInvoice->addDays($paymentTermsDays)->toDateString();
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
     * Aggregate linked delivery_order_items per sales_order_item_id and compute strict SO-priced totals & COGS.
     *
     * @param  list<int>  $doIds
     * @param  Collection<int, SalesOrderItem>  $soItems
     * @return array{
     *     0: list<array{sales_order_item_id: int, product_id: int, quantity: int, unit_price: string, line_total: string, cogs_total: string}>,
     *     1: array{subtotal: string, tax_amount: string, grand_total: string, lines: list<array{line_total: string}>},
     *     2: string
     * }
     */
    private function aggregateAndCalculateTotals(array $doIds, Collection $soItems, string $taxRate): array
    {
        $doItems = DB::table('delivery_order_items')
            ->whereIn('delivery_order_id', $doIds)
            ->orderBy('delivery_order_id')
            ->orderBy('id')
            ->get(['sales_order_item_id', 'quantity', 'unit_cost']);

        if ($doItems->isEmpty()) {
            throw ValidationException::withMessages([
                'delivery_order_ids' => ['Selected delivery orders contain no items to invoice.'],
            ]);
        }

        /** @var array<int, int> $qtyBySoItem */
        $qtyBySoItem = [];
        /** @var array<int, string> $cogsBySoItem */
        $cogsBySoItem = [];

        foreach ($doItems as $doItem) {
            $soItemId = (int) $doItem->sales_order_item_id;
            $qty = (int) $doItem->quantity;

            if ($doItem->unit_cost === null) {
                throw new LogicException("Posted delivery order item for sales order item #{$soItemId} is missing its unit_cost snapshot.");
            }

            // '0.00' is a valid COGS snapshot for zero-cost opening stock.
            $unitCost = bcadd((string) $doItem->unit_cost, '0', 2);
            $lineCogs = bcmul((string) $qty, $unitCost, 2);

            $qtyBySoItem[$soItemId] = ($qtyBySoItem[$soItemId] ?? 0) + $qty;
            $cogsBySoItem[$soItemId] = bcadd($cogsBySoItem[$soItemId] ?? '0.00', $lineCogs, 2);
        }

        ksort($qtyBySoItem);

        $calcLines = [];
        $meta = [];
        $totalCogs = '0.00';

        foreach ($qtyBySoItem as $soItemId => $quantity) {
            $soItem = $soItems->get($soItemId);

            if ($soItem === null) {
                throw ValidationException::withMessages([
                    'delivery_order_ids' => ["Delivery order item references invalid sales order item #{$soItemId}."],
                ]);
            }

            if ($quantity <= 0) {
                throw ValidationException::withMessages([
                    'delivery_order_ids' => ['Aggregated quantity for each line item must be greater than zero.'],
                ]);
            }

            $unitPrice = bcadd((string) $soItem->unit_price, '0', 2);
            if (bccomp($unitPrice, '0.00', 2) <= 0) {
                throw ValidationException::withMessages([
                    'delivery_order_ids' => ['Sales order item unit price must be greater than zero.'],
                ]);
            }

            $cogsTotal = bcadd($cogsBySoItem[$soItemId] ?? '0.00', '0', 2);
            $totalCogs = bcadd($totalCogs, $cogsTotal, 2);

            $calcLines[] = [
                'ordered_qty' => $quantity,
                'unit_price' => $unitPrice,
            ];

            $meta[] = [
                'sales_order_item_id' => $soItem->id,
                'product_id' => (int) $soItem->product_id,
                'quantity' => $quantity,
                'unit_price' => $unitPrice,
                'cogs_total' => $cogsTotal,
            ];
        }

        $totals = SalesOrderService::calculateTotals($calcLines, $taxRate);
        $this->assertTotalsWithinDecimalRange($totals, $meta, $totalCogs);

        if (bccomp($totals['grand_total'], '0.00', 2) <= 0) {
            throw ValidationException::withMessages([
                'delivery_order_ids' => ['Computed invoice grand total must be greater than zero.'],
            ]);
        }

        $aggregatedItems = [];
        foreach ($meta as $index => $row) {
            $aggregatedItems[] = [
                ...$row,
                'line_total' => $totals['lines'][$index]['line_total'],
            ];
        }

        return [$aggregatedItems, $totals, $totalCogs];
    }

    /**
     * @param  array{subtotal: string, tax_amount: string, grand_total: string, lines: list<array{line_total: string}>}  $totals
     * @param  list<array{cogs_total: string}>  $meta
     */
    private function assertTotalsWithinDecimalRange(array $totals, array $meta, string $totalCogs): void
    {
        $errors = [];

        foreach ($totals['lines'] as $line) {
            if (bccomp($line['line_total'], self::MAX_DECIMAL_15_2, 2) > 0) {
                $errors['delivery_order_ids'][] = 'Invoice line total exceeds the maximum supported amount of '.self::MAX_DECIMAL_15_2.'.';
                break;
            }
        }

        foreach ($meta as $row) {
            if (bccomp($row['cogs_total'], self::MAX_DECIMAL_15_2, 2) > 0) {
                $errors['delivery_order_ids'][] = 'Invoice line COGS exceeds the maximum supported amount of '.self::MAX_DECIMAL_15_2.'.';
                break;
            }
        }

        if (bccomp($totals['subtotal'], self::MAX_DECIMAL_15_2, 2) > 0) {
            $errors['delivery_order_ids'][] = 'Invoice subtotal exceeds the maximum supported amount of '.self::MAX_DECIMAL_15_2.'.';
        }

        if (bccomp($totals['tax_amount'], self::MAX_DECIMAL_15_2, 2) > 0) {
            $errors['delivery_order_ids'][] = 'Calculated tax amount exceeds the maximum supported amount of '.self::MAX_DECIMAL_15_2.'.';
        }

        if (bccomp($totals['grand_total'], self::MAX_DECIMAL_15_2, 2) > 0) {
            $errors['delivery_order_ids'][] = 'Invoice grand total exceeds the maximum supported amount of '.self::MAX_DECIMAL_15_2.'.';
        }

        if (bccomp($totalCogs, self::MAX_DECIMAL_15_2, 2) > 0) {
            $errors['delivery_order_ids'][] = 'Invoice total COGS exceeds the maximum supported amount of '.self::MAX_DECIMAL_15_2.'.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * @param  list<array{sales_order_item_id: int, product_id: int, quantity: int, unit_price: string, line_total: string, cogs_total: string}>  $items
     */
    private function insertItems(SalesInvoice $invoice, array $items): void
    {
        foreach ($items as $item) {
            $invoice->items()->create($item);
        }
    }

    /**
     * @param  list<int>  $doIds
     * @param  Collection<int, DeliveryOrder>  $lockedDos
     * @return list<string>
     */
    private function extractDeliveryNumbers(array $doIds, Collection $lockedDos): array
    {
        return array_values(array_map(
            static fn (int $doId): string => $lockedDos->get($doId)?->delivery_number ?? "#{$doId}",
            $doIds,
        ));
    }

    private function rethrowUniqueViolationAsValidation(QueryException $e): void
    {
        $sqlState = $e->errorInfo[0] ?? $e->getCode();

        if ($sqlState !== '23505') {
            return;
        }

        if (str_contains($e->getMessage(), 'sales_invoice_delivery_orders_active_do_unique')) {
            throw ValidationException::withMessages([
                'delivery_order_ids' => ['One or more selected delivery orders are already claimed by an active sales invoice.'],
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
