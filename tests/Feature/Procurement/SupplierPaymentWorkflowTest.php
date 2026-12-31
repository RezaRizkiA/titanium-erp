<?php

namespace Tests\Feature\Procurement;

use App\Enums\PaymentMethod;
use App\Enums\SupplierInvoiceStatus;
use App\Enums\SupplierPaymentStatus;
use App\Enums\SystemPermission;
use App\Enums\SystemRole;
use App\Models\Category;
use App\Models\GoodsReceipt;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\SupplierInvoicePayment;
use App\Models\Uom;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Procurement\GoodsReceiptService;
use App\Services\Procurement\PurchaseOrderService;
use App\Services\Procurement\SupplierInvoiceService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class SupplierPaymentWorkflowTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array{
     *     whJkt: Warehouse,
     *     whSby: Warehouse,
     *     supplier1: Supplier,
     *     supplier2: Supplier,
     *     productA: Product,
     *     purchasing: User,
     *     manager: User,
     *     warehouse: User,
     *     sales: User,
     *     finance: User,
     *     scopedPaymentViewer: User
     * }
     */
    private function seedContext(): array
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $whJkt = Warehouse::factory()->create(['code' => 'WH-JKT-01', 'name' => 'Jakarta Central']);
        $whSby = Warehouse::factory()->create(['code' => 'WH-SBY-01', 'name' => 'Surabaya Hub']);

        $supplier1 = Supplier::factory()->create([
            'code' => 'SUP-001',
            'name' => 'PT Baja Utama',
            'payment_terms_days' => 30,
            'is_active' => true,
        ]);

        $supplier2 = Supplier::factory()->create([
            'code' => 'SUP-002',
            'name' => 'PT Logam Sejahtera',
            'payment_terms_days' => 14,
            'is_active' => true,
        ]);

        $category = Category::factory()->create();
        $uom = Uom::factory()->create(['code' => 'PCS', 'name' => 'Pieces']);

        $productA = Product::factory()->create([
            'sku' => 'SKU-PAY-A',
            'name' => 'Steel Beam',
            'category_id' => $category->id,
            'uom_id' => $uom->id,
            'purchase_price' => '100000.00',
            'is_active' => true,
        ]);

        $purchasing = User::factory()->create([
            'name' => 'Rina Purchasing',
            'is_active' => true,
            'has_all_warehouse_access' => true,
        ]);
        $purchasing->assignRole(SystemRole::Purchasing->value);

        $manager = User::factory()->create([
            'name' => 'Maya Manager',
            'is_active' => true,
            'has_all_warehouse_access' => true,
        ]);
        $manager->assignRole(SystemRole::OperationalManager->value);

        $warehouse = User::factory()->create([
            'name' => 'Budi Warehouse',
            'is_active' => true,
            'has_all_warehouse_access' => true,
        ]);
        $warehouse->assignRole(SystemRole::Warehouse->value);

        $sales = User::factory()->create([
            'name' => 'Andi Sales',
            'is_active' => true,
            'has_all_warehouse_access' => true,
        ]);
        $sales->assignRole(SystemRole::Sales->value);

        $finance = User::factory()->create([
            'name' => 'Sari Finance',
            'is_active' => true,
            'has_all_warehouse_access' => true,
        ]);
        $finance->assignRole(SystemRole::Finance->value);

        $scopedRole = Role::create(['name' => 'Scoped Payment Viewer', 'guard_name' => 'web', 'is_system' => false]);
        $scopedRole->syncPermissions([
            SystemPermission::SupplierPaymentsView->value,
        ]);

        $scopedPaymentViewer = User::factory()->create([
            'name' => 'Dina Scoped AP',
            'is_active' => true,
            'has_all_warehouse_access' => false,
        ]);
        $scopedPaymentViewer->assignRole($scopedRole);
        $scopedPaymentViewer->warehouses()->sync([$whJkt->id]);

        return compact(
            'whJkt',
            'whSby',
            'supplier1',
            'supplier2',
            'productA',
            'purchasing',
            'manager',
            'warehouse',
            'sales',
            'finance',
            'scopedPaymentViewer',
        );
    }

    /**
     * @return array{po: PurchaseOrder, gr: GoodsReceipt, invoice: SupplierInvoice}
     */
    private function createInvoice(
        User $purchasing,
        User $manager,
        User $warehouse,
        User $finance,
        Supplier $supplier,
        Warehouse $wh,
        Product $product,
        int $qty = 10,
        string $unitPrice = '100000.00',
        string $taxRate = '11.00',
        string $supplierInvoiceNumber = 'INV-SUP-001',
        ?string $invoiceDate = null,
        ?string $dueDate = null,
        bool $post = true,
    ): array {
        $poService = app(PurchaseOrderService::class);
        $grService = app(GoodsReceiptService::class);
        $invoiceService = app(SupplierInvoiceService::class);

        $effectiveInvoiceDate = $invoiceDate ?? now()->toDateString();

        $po = $poService->createDraft($purchasing, [
            'supplier_id' => $supplier->id,
            'warehouse_id' => $wh->id,
            'order_date' => $effectiveInvoiceDate,
            'tax_rate' => $taxRate,
            'items' => [
                [
                    'product_id' => $product->id,
                    'ordered_qty' => $qty,
                    'unit_price' => $unitPrice,
                ],
            ],
        ]);
        $poService->submit($purchasing, $po);
        $poService->approve($manager, $po);
        $po->refresh()->load('items');

        $gr = $grService->createDraft($warehouse, [
            'purchase_order_id' => $po->id,
            'received_date' => $effectiveInvoiceDate,
            'items' => [
                [
                    'purchase_order_item_id' => $po->items->firstOrFail()->id,
                    'quantity' => $qty,
                ],
            ],
        ]);
        $grService->post($warehouse, $gr);

        $invoice = $invoiceService->createDraft($finance, [
            'purchase_order_id' => $po->id,
            'goods_receipt_ids' => [$gr->id],
            'supplier_invoice_number' => $supplierInvoiceNumber,
            'invoice_date' => $effectiveInvoiceDate,
            'due_date' => $dueDate,
        ]);

        if ($post) {
            $invoiceService->post($finance, $invoice);
        }

        return [
            'po' => $po->fresh(),
            'gr' => $gr->fresh(),
            'invoice' => $invoice->fresh(),
        ];
    }

    public function test_partial_and_full_payments_enforce_anti_overpayment_atomically(): void
    {
        $ctx = $this->seedContext();
        $today = now()->toDateString();

        // Create an overdue unpaid invoice with grand_total = 1,110,000.00
        ['invoice' => $invoice] = $this->createInvoice(
            $ctx['purchasing'],
            $ctx['manager'],
            $ctx['warehouse'],
            $ctx['finance'],
            $ctx['supplier1'],
            $ctx['whJkt'],
            $ctx['productA'],
            10,
            '100000.00',
            '11.00',
            'INV-PAY-001',
            now()->subDays(40)->toDateString(),
            now()->subDays(10)->toDateString(),
            true,
        );

        $this->assertSame('1110000.00', (string) $invoice->grand_total);
        $this->assertTrue($invoice->is_overdue);

        // Payment 1: partial 500,000.00 via bank_transfer
        $this->actingAs($ctx['finance'])
            ->post(route('procurement.supplier-invoices.payments.store', $invoice), [
                'payment_date' => $today,
                'amount' => '500000.00',
                'payment_method' => PaymentMethod::BankTransfer->value,
                'reference_number' => 'TRF-001',
                'notes' => 'First partial transfer',
            ])
            ->assertRedirect(route('procurement.supplier-invoices.show', $invoice));

        $invoice->refresh();
        $this->assertSame('500000.00', (string) $invoice->paid_amount);
        $this->assertSame('610000.00', $invoice->balance_due);
        $this->assertSame(SupplierInvoiceStatus::PartiallyPaid, $invoice->status);

        $payment1 = SupplierInvoicePayment::query()->firstOrFail();
        $this->assertMatchesRegularExpression('/^PAY-\d{8}-\d{4}$/', $payment1->payment_number);
        $this->assertSame(SupplierPaymentStatus::Posted, $payment1->status);
        $this->assertSame(PaymentMethod::BankTransfer, $payment1->payment_method);

        // Overpayment attempt: 610,000.01 -> 422, paid_amount unchanged
        $this->actingAs($ctx['finance'])
            ->postJson(route('procurement.supplier-invoices.payments.store', $invoice), [
                'payment_date' => $today,
                'amount' => '610000.01',
                'payment_method' => PaymentMethod::BankTransfer->value,
            ])
            ->assertUnprocessable();

        $this->assertSame('500000.00', (string) $invoice->fresh()->paid_amount);
        $this->assertSame(1, SupplierInvoicePayment::query()->count());

        // Zero, negative, and >2 decimal precision payments -> 422
        foreach (['0', '0.00', '-100.00', '100.123'] as $badAmount) {
            $this->actingAs($ctx['finance'])
                ->postJson(route('procurement.supplier-invoices.payments.store', $invoice), [
                    'payment_date' => $today,
                    'amount' => $badAmount,
                    'payment_method' => PaymentMethod::Cash->value,
                ])
                ->assertUnprocessable();
        }

        // Draft invoice payment -> 422
        ['invoice' => $draftInvoice] = $this->createInvoice(
            $ctx['purchasing'],
            $ctx['manager'],
            $ctx['warehouse'],
            $ctx['finance'],
            $ctx['supplier1'],
            $ctx['whJkt'],
            $ctx['productA'],
            2,
            '100000.00',
            '11.00',
            'INV-DRAFT-001',
            $today,
            null,
            false,
        );

        $this->actingAs($ctx['finance'])
            ->postJson(route('procurement.supplier-invoices.payments.store', $draftInvoice), [
                'payment_date' => $today,
                'amount' => '10000.00',
                'payment_method' => PaymentMethod::Cash->value,
            ])
            ->assertUnprocessable();

        // Cancelled invoice payment -> 422
        $invoiceService = app(SupplierInvoiceService::class);
        $invoiceService->cancelDraft($ctx['finance'], $draftInvoice, 'Cancelled for test');
        $this->actingAs($ctx['finance'])
            ->postJson(route('procurement.supplier-invoices.payments.store', $draftInvoice), [
                'payment_date' => $today,
                'amount' => '10000.00',
                'payment_method' => PaymentMethod::Cash->value,
            ])
            ->assertUnprocessable();

        // Void invoice payment -> 422
        ['invoice' => $voidInvoice] = $this->createInvoice(
            $ctx['purchasing'],
            $ctx['manager'],
            $ctx['warehouse'],
            $ctx['finance'],
            $ctx['supplier1'],
            $ctx['whJkt'],
            $ctx['productA'],
            2,
            '100000.00',
            '11.00',
            'INV-VOID-001',
            $today,
            null,
            true,
        );
        $invoiceService->void($ctx['finance'], $voidInvoice, 'Voided for test');
        $this->actingAs($ctx['finance'])
            ->postJson(route('procurement.supplier-invoices.payments.store', $voidInvoice), [
                'payment_date' => $today,
                'amount' => '10000.00',
                'payment_method' => PaymentMethod::Cash->value,
            ])
            ->assertUnprocessable();

        // Payment 2: remaining 610,000.00 via giro -> Paid & no longer overdue
        $this->actingAs($ctx['finance'])
            ->post(route('procurement.supplier-invoices.payments.store', $invoice), [
                'payment_date' => $today,
                'amount' => '610000.00',
                'payment_method' => PaymentMethod::Giro->value,
                'reference_number' => 'GIRO-999',
            ])
            ->assertRedirect(route('procurement.supplier-invoices.show', $invoice));

        $invoice->refresh();
        $this->assertSame('1110000.00', (string) $invoice->paid_amount);
        $this->assertSame('0.00', $invoice->balance_due);
        $this->assertSame(SupplierInvoiceStatus::Paid, $invoice->status);
        $this->assertFalse($invoice->is_overdue);

        // Additional payment on Paid invoice -> 422
        $this->actingAs($ctx['finance'])
            ->postJson(route('procurement.supplier-invoices.payments.store', $invoice), [
                'payment_date' => $today,
                'amount' => '1.00',
                'payment_method' => PaymentMethod::Cash->value,
            ])
            ->assertUnprocessable();
    }

    public function test_void_payment_unwinds_invoice_status_and_reenables_void_invoice(): void
    {
        $ctx = $this->seedContext();
        $today = now()->toDateString();

        ['gr' => $gr, 'invoice' => $invoice] = $this->createInvoice(
            $ctx['purchasing'],
            $ctx['manager'],
            $ctx['warehouse'],
            $ctx['finance'],
            $ctx['supplier1'],
            $ctx['whJkt'],
            $ctx['productA'],
            10,
            '100000.00',
            '11.00',
            'INV-VOID-PAY-001',
            $today,
            null,
            true,
        );

        // Record single full payment
        $this->actingAs($ctx['finance'])
            ->post(route('procurement.supplier-invoices.payments.store', $invoice), [
                'payment_date' => $today,
                'amount' => '1110000.00',
                'payment_method' => PaymentMethod::BankTransfer->value,
                'reference_number' => 'TRF-FULL',
            ])
            ->assertRedirect();

        $payment = SupplierInvoicePayment::query()->firstOrFail();
        $this->assertSame(SupplierInvoiceStatus::Paid, $invoice->fresh()->status);

        // Void Invoice blocked when paid_amount > 0
        $this->actingAs($ctx['finance'])
            ->postJson(route('procurement.supplier-invoices.void', $invoice), [
                'void_reason' => 'Attempt while paid',
            ])
            ->assertUnprocessable();

        // Void Payment without void_reason (or whitespace-only) -> 422
        $this->actingAs($ctx['manager'])
            ->postJson(route('procurement.supplier-payments.void', $payment), [
                'void_reason' => '   ',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['void_reason']);

        // Operational Manager voids payment with reason
        $this->actingAs($ctx['manager'])
            ->post(route('procurement.supplier-payments.void', $payment), [
                'void_reason' => 'Wrong bank account transfer reference',
            ])
            ->assertRedirect(route('procurement.supplier-invoices.show', $invoice));

        $payment->refresh();
        $invoice->refresh();

        $this->assertSame(SupplierPaymentStatus::Void, $payment->status);
        $this->assertSame($ctx['manager']->id, $payment->voided_by);
        $this->assertNotNull($payment->voided_at);
        $this->assertSame('Wrong bank account transfer reference', $payment->void_reason);
        $this->assertSame('0.00', (string) $invoice->paid_amount);
        $this->assertSame(SupplierInvoiceStatus::Unpaid, $invoice->status);

        // Double-voiding same payment -> 422
        $this->actingAs($ctx['manager'])
            ->postJson(route('procurement.supplier-payments.void', $payment), [
                'void_reason' => 'Second void attempt',
            ])
            ->assertUnprocessable();

        // Finance can now void the invoice and release the GR claim
        $this->actingAs($ctx['finance'])
            ->post(route('procurement.supplier-invoices.void', $invoice), [
                'void_reason' => 'Invoice cancelled after payment void',
            ])
            ->assertRedirect(route('procurement.supplier-invoices.show', $invoice));

        $this->assertSame(SupplierInvoiceStatus::Void, $invoice->fresh()->status);

        $pivot = DB::table('supplier_invoice_goods_receipts')
            ->where('supplier_invoice_id', $invoice->id)
            ->where('goods_receipt_id', $gr->id)
            ->first();

        $this->assertNotNull($pivot);
        $this->assertFalse((bool) $pivot->is_active_claim);

        // Forensic audit logs for created & voided
        $createdLog = Activity::query()
            ->where('log_name', 'SupplierInvoicePayment')
            ->where('event', 'created')
            ->where('subject_id', $payment->id)
            ->first();

        $this->assertNotNull($createdLog);
        $this->assertSame($payment->payment_number, $createdLog->properties['payment_number']);
        $this->assertSame($invoice->invoice_number, $createdLog->properties['invoice_number']);
        $this->assertSame('1110000.00', $createdLog->properties['amount']);
        $this->assertSame(PaymentMethod::BankTransfer->value, $createdLog->properties['payment_method']);

        $voidedLog = Activity::query()
            ->where('log_name', 'SupplierInvoicePayment')
            ->where('event', 'voided')
            ->where('subject_id', $payment->id)
            ->first();

        $this->assertNotNull($voidedLog);
        $this->assertSame($payment->payment_number, $voidedLog->properties['payment_number']);
        $this->assertSame($invoice->invoice_number, $voidedLog->properties['invoice_number']);
        $this->assertSame('1110000.00', $voidedLog->properties['amount']);
        $this->assertSame(PaymentMethod::BankTransfer->value, $voidedLog->properties['payment_method']);
        $this->assertSame('Wrong bank account transfer reference', $voidedLog->properties['void_reason']);
    }

    public function test_void_payment_on_paid_invoice_with_two_payments_unwinds_to_partially_paid(): void
    {
        $ctx = $this->seedContext();
        $today = now()->toDateString();

        ['invoice' => $invoice] = $this->createInvoice(
            $ctx['purchasing'],
            $ctx['manager'],
            $ctx['warehouse'],
            $ctx['finance'],
            $ctx['supplier1'],
            $ctx['whJkt'],
            $ctx['productA'],
            10,
            '100000.00',
            '11.00',
            'INV-TWO-PAY-001',
            $today,
            null,
            true,
        );

        $invoiceService = app(SupplierInvoiceService::class);
        $invoiceService->recordPayment($ctx['finance'], $invoice, [
            'payment_date' => $today,
            'amount' => '500000.00',
            'payment_method' => PaymentMethod::BankTransfer->value,
        ]);
        $payment2 = $invoiceService->recordPayment($ctx['finance'], $invoice, [
            'payment_date' => $today,
            'amount' => '610000.00',
            'payment_method' => PaymentMethod::Cheque->value,
        ]);

        $this->assertSame(SupplierInvoiceStatus::Paid, $invoice->fresh()->status);

        $this->actingAs($ctx['finance'])
            ->post(route('procurement.supplier-payments.void', $payment2), [
                'void_reason' => 'Cheque bounced',
            ])
            ->assertRedirect(route('procurement.supplier-invoices.show', $invoice));

        $invoice->refresh();
        $this->assertSame('500000.00', (string) $invoice->paid_amount);
        $this->assertSame('610000.00', $invoice->balance_due);
        $this->assertSame(SupplierInvoiceStatus::PartiallyPaid, $invoice->status);

        // Invoice cannot be voided while one active payment remains
        $this->actingAs($ctx['finance'])
            ->postJson(route('procurement.supplier-invoices.void', $invoice), [
                'void_reason' => 'Should fail',
            ])
            ->assertUnprocessable();
    }

    public function test_company_wide_payment_register_filters_date_validation_and_no_edit_delete_routes(): void
    {
        $ctx = $this->seedContext();
        $date1 = '2026-12-10';
        $date2 = '2026-12-20';

        // Invoice in WH-JKT-01 (supplier 1)
        ['invoice' => $invJkt] = $this->createInvoice(
            $ctx['purchasing'],
            $ctx['manager'],
            $ctx['warehouse'],
            $ctx['finance'],
            $ctx['supplier1'],
            $ctx['whJkt'],
            $ctx['productA'],
            5,
            '100000.00',
            '11.00',
            'SUP-JKT-INV-01',
            $date1,
            null,
            true,
        );

        // Invoice in WH-SBY-01 (supplier 2)
        ['invoice' => $invSby] = $this->createInvoice(
            $ctx['purchasing'],
            $ctx['manager'],
            $ctx['warehouse'],
            $ctx['finance'],
            $ctx['supplier2'],
            $ctx['whSby'],
            $ctx['productA'],
            4,
            '100000.00',
            '11.00',
            'SUP-SBY-INV-02',
            $date2,
            null,
            true,
        );

        $invoiceService = app(SupplierInvoiceService::class);
        $payJkt = $invoiceService->recordPayment($ctx['finance'], $invJkt, [
            'payment_date' => $date1,
            'amount' => '200000.00',
            'payment_method' => PaymentMethod::BankTransfer->value,
            'reference_number' => 'REF-JKT-ALPHA',
        ]);
        $paySby = $invoiceService->recordPayment($ctx['finance'], $invSby, [
            'payment_date' => $date2,
            'amount' => '150000.00',
            'payment_method' => PaymentMethod::Giro->value,
            'reference_number' => 'REF-SBY-BETA',
        ]);
        $invoiceService->voidPayment($ctx['manager'], $paySby, 'Giro cancelled');

        // All-warehouse Finance sees ALL payments across warehouses.
        $this->actingAs($ctx['finance'])
            ->get(route('procurement.supplier-payments.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('procurement/supplier-payments/Index')
                ->has('payments.data', 2)
            );

        // Warehouse-scoped user WITH supplier-payments.view sees only WH-JKT-01 payments.
        $this->actingAs($ctx['scopedPaymentViewer'])
            ->get(route('procurement.supplier-payments.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('procurement/supplier-payments/Index')
                ->has('payments.data', 1)
                ->where('payments.data.0.id', $payJkt->id)
            );

        // RBAC matrix: Warehouse & Sales -> 403
        foreach ([$ctx['warehouse'], $ctx['sales']] as $deniedUser) {
            $this->actingAs($deniedUser)
                ->get(route('procurement.supplier-payments.index'))
                ->assertForbidden();
            $this->actingAs($deniedUser)
                ->post(route('procurement.supplier-invoices.payments.store', $invJkt), [
                    'payment_date' => $date1,
                    'amount' => '1000.00',
                    'payment_method' => PaymentMethod::Cash->value,
                ])
                ->assertForbidden();
            $this->actingAs($deniedUser)
                ->post(route('procurement.supplier-payments.void', $payJkt), [
                    'void_reason' => 'Not allowed',
                ])
                ->assertForbidden();
        }

        // Finance -> allowed on index/store/void
        $this->actingAs($ctx['finance'])
            ->get(route('procurement.supplier-payments.index'))
            ->assertOk();
        $this->actingAs($ctx['finance'])
            ->post(route('procurement.supplier-invoices.payments.store', $invJkt), [
                'payment_date' => $date1,
                'amount' => '50000.00',
                'payment_method' => PaymentMethod::Cash->value,
            ])
            ->assertRedirect(route('procurement.supplier-invoices.show', $invJkt));

        // Operational Manager -> allowed on index/void, 403 on store
        $this->actingAs($ctx['manager'])
            ->get(route('procurement.supplier-payments.index'))
            ->assertOk();
        $this->actingAs($ctx['manager'])
            ->post(route('procurement.supplier-invoices.payments.store', $invJkt), [
                'payment_date' => $date1,
                'amount' => '10000.00',
                'payment_method' => PaymentMethod::Cash->value,
            ])
            ->assertForbidden();

        // Filters: search, supplier_id, payment_method, status, valid date range
        $this->actingAs($ctx['finance'])
            ->get(route('procurement.supplier-payments.index', ['search' => 'ref-sby-beta']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('payments.data', 1)
                ->where('payments.data.0.id', $paySby->id)
            );

        $this->actingAs($ctx['finance'])
            ->get(route('procurement.supplier-payments.index', ['supplier_id' => $ctx['supplier1']->id]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('payments.data', 2));

        $this->actingAs($ctx['finance'])
            ->get(route('procurement.supplier-payments.index', ['payment_method' => PaymentMethod::Giro->value]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('payments.data', 1)
                ->where('payments.data.0.id', $paySby->id)
            );

        $this->actingAs($ctx['finance'])
            ->get(route('procurement.supplier-payments.index', ['status' => SupplierPaymentStatus::Void->value]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('payments.data', 1)
                ->where('payments.data.0.id', $paySby->id)
            );

        $this->actingAs($ctx['finance'])
            ->get(route('procurement.supplier-payments.index', [
                'date_from' => '2026-12-15',
                'date_to' => '2026-12-25',
            ]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('payments.data', 1)
                ->where('payments.data.0.id', $paySby->id)
            );

        // Malformed dates & inverted range -> 422
        foreach (['0000-01-01', '2026-02-31', 'not-a-date'] as $invalidDate) {
            $this->actingAs($ctx['finance'])
                ->getJson(route('procurement.supplier-payments.index', ['date_from' => $invalidDate]))
                ->assertUnprocessable();
        }

        $this->actingAs($ctx['finance'])
            ->getJson(route('procurement.supplier-payments.index', [
                'date_from' => '2026-12-25',
                'date_to' => '2026-12-15',
            ]))
            ->assertUnprocessable();

        // SupplierInvoiceController::show renders payment history & metadata
        $this->actingAs($ctx['finance'])
            ->get(route('procurement.supplier-invoices.show', $invJkt))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('procurement/supplier-invoices/Show')
                ->has('payments', 2)
                ->has('paymentMethods', 4)
                ->where('defaultPaymentDate', now()->toDateString())
            );

        // PUT/PATCH/DELETE on /procurement/supplier-payments/{id} return 404/405
        foreach (['put', 'patch', 'delete'] as $method) {
            $response = $this->actingAs($ctx['finance'])
                ->{$method}("/procurement/supplier-payments/{$payJkt->id}");

            $this->assertContains($response->getStatusCode(), [404, 405]);
        }
    }

    public function test_database_check_constraint_rejects_zero_or_negative_payment_amount(): void
    {
        $ctx = $this->seedContext();
        ['invoice' => $invoice] = $this->createInvoice(
            $ctx['purchasing'],
            $ctx['manager'],
            $ctx['warehouse'],
            $ctx['finance'],
            $ctx['supplier1'],
            $ctx['whJkt'],
            $ctx['productA'],
            1,
            '100000.00',
            '11.00',
            'INV-CHK-001',
            now()->toDateString(),
            null,
            true,
        );

        $this->expectException(QueryException::class);

        DB::table('supplier_invoice_payments')->insert([
            'payment_number' => 'PAY-CHK-0001',
            'supplier_invoice_id' => $invoice->id,
            'payment_date' => now()->toDateString(),
            'amount' => '0.00',
            'payment_method' => PaymentMethod::Cash->value,
            'status' => SupplierPaymentStatus::Posted->value,
            'created_by' => $ctx['finance']->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
