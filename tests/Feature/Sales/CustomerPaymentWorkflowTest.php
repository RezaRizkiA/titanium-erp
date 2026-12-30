<?php

namespace Tests\Feature\Sales;

use App\Enums\CustomerPaymentStatus;
use App\Enums\DeliveryOrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\SalesInvoiceStatus;
use App\Enums\SalesOrderStatus;
use App\Enums\StockMovementType;
use App\Enums\SystemPermission;
use App\Enums\SystemRole;
use App\Models\Category;
use App\Models\Customer;
use App\Models\CustomerPayment;
use App\Models\DeliveryOrder;
use App\Models\Product;
use App\Models\SalesInvoice;
use App\Models\SalesOrder;
use App\Models\Uom;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Inventory\StockLedgerEntryData;
use App\Services\Inventory\StockLedgerService;
use App\Services\Sales\SalesInvoiceService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CustomerPaymentWorkflowTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array{
     *     whJkt: Warehouse,
     *     whSby: Warehouse,
     *     customer1: Customer,
     *     customer2: Customer,
     *     productA: Product,
     *     sales: User,
     *     manager: User,
     *     warehouse: User,
     *     purchasing: User,
     *     finance: User,
     *     scopedPaymentViewer: User
     * }
     */
    private function seedContext(): array
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $whJkt = Warehouse::factory()->create(['code' => 'WH-JKT-01', 'name' => 'Jakarta Central']);
        $whSby = Warehouse::factory()->create(['code' => 'WH-SBY-01', 'name' => 'Surabaya Hub']);

        $customer1 = Customer::factory()->withCredit(20000000.00, 30)->create([
            'code' => 'CUST-001',
            'name' => 'PT Maju Bersama',
            'is_active' => true,
        ]);

        $customer2 = Customer::factory()->withCredit(20000000.00, 14)->create([
            'code' => 'CUST-002',
            'name' => 'CV Sinar Abadi',
            'is_active' => true,
        ]);

        $category = Category::factory()->create();
        $uom = Uom::factory()->create(['code' => 'PCS', 'name' => 'Pieces']);

        $productA = Product::factory()->create([
            'sku' => 'SKU-RCP-A',
            'name' => 'Industrial Valve',
            'category_id' => $category->id,
            'uom_id' => $uom->id,
            'purchase_price' => '60000.00',
            'selling_price' => '100000.00',
            'is_active' => true,
        ]);

        $sales = User::factory()->create([
            'name' => 'Dina Sales',
            'is_active' => true,
            'has_all_warehouse_access' => true,
        ]);
        $sales->assignRole(SystemRole::Sales->value);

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

        $purchasing = User::factory()->create([
            'name' => 'Rina Purchasing',
            'is_active' => true,
            'has_all_warehouse_access' => true,
        ]);
        $purchasing->assignRole(SystemRole::Purchasing->value);

        $finance = User::factory()->create([
            'name' => 'Farid Finance',
            'is_active' => true,
            'has_all_warehouse_access' => true,
        ]);
        $finance->assignRole(SystemRole::Finance->value);

        $scopedRole = Role::create(['name' => 'Scoped AR Viewer', 'guard_name' => 'web', 'is_system' => false]);
        $scopedRole->syncPermissions([
            SystemPermission::CustomerPaymentsView->value,
        ]);

        $scopedPaymentViewer = User::factory()->create([
            'name' => 'Lia Scoped AR',
            'is_active' => true,
            'has_all_warehouse_access' => false,
        ]);
        $scopedPaymentViewer->assignRole($scopedRole);
        $scopedPaymentViewer->warehouses()->sync([$whJkt->id]);

        return compact(
            'whJkt',
            'whSby',
            'customer1',
            'customer2',
            'productA',
            'sales',
            'manager',
            'warehouse',
            'purchasing',
            'finance',
            'scopedPaymentViewer',
        );
    }

    private function seedOpeningStock(Warehouse $warehouse, Product $product, int $qty, string $unitCost, User $actor): void
    {
        app(StockLedgerService::class)->record(new StockLedgerEntryData(
            warehouseId: $warehouse->id,
            productId: $product->id,
            movementType: StockMovementType::OpeningStock,
            quantityDelta: $qty,
            unitCost: $unitCost,
            referenceType: 'opening_stock',
            referenceId: $product->id,
            referenceNumber: "OS-{$warehouse->code}-{$product->sku}",
            actorId: $actor->id,
            notes: 'Test opening stock',
        ));
    }

    /**
     * @return array{so: SalesOrder, do: DeliveryOrder, invoice: SalesInvoice}
     */
    private function createSalesInvoice(
        User $sales,
        User $warehouse,
        User $finance,
        Customer $customer,
        Warehouse $wh,
        Product $product,
        int $qty,
        string $unitPrice,
        string $taxRate,
        string $invoiceDate,
        bool $post = true,
    ): array {
        $this->actingAs($sales)->post('/sales/sales-orders', [
            'customer_id' => $customer->id,
            'warehouse_id' => $wh->id,
            'order_date' => $invoiceDate,
            'tax_rate' => $taxRate,
            'items' => [
                ['product_id' => $product->id, 'ordered_qty' => $qty, 'unit_price' => $unitPrice],
            ],
        ])->assertRedirect();

        $so = SalesOrder::query()->latest('id')->firstOrFail();

        $this->actingAs($sales)
            ->post("/sales/sales-orders/{$so->id}/confirm")
            ->assertRedirect("/sales/sales-orders/{$so->id}");

        $so->refresh();
        $this->assertSame(SalesOrderStatus::Confirmed, $so->status);

        $soItem = $so->items()->firstOrFail();

        $this->actingAs($warehouse)->post('/sales/delivery-orders', [
            'sales_order_id' => $so->id,
            'delivery_date' => $invoiceDate,
            'recipient_name' => 'Customer Dock',
            'items' => [
                ['sales_order_item_id' => $soItem->id, 'quantity' => $qty],
            ],
        ])->assertRedirect();

        $do = DeliveryOrder::query()->latest('id')->firstOrFail();

        $this->actingAs($warehouse)
            ->post("/sales/delivery-orders/{$do->id}/post")
            ->assertRedirect("/sales/delivery-orders/{$do->id}");

        $do->refresh();
        $this->assertSame(DeliveryOrderStatus::Posted, $do->status);

        $this->actingAs($finance)->post('/sales/sales-invoices', [
            'sales_order_id' => $so->id,
            'delivery_order_ids' => [$do->id],
            'invoice_date' => $invoiceDate,
        ])->assertRedirect();

        $invoice = SalesInvoice::query()->latest('id')->firstOrFail();

        if ($post) {
            $this->actingAs($finance)
                ->post("/sales/sales-invoices/{$invoice->id}/post")
                ->assertRedirect("/sales/sales-invoices/{$invoice->id}");
            $invoice->refresh();
            $this->assertSame(SalesInvoiceStatus::Unpaid, $invoice->status);
        }

        return compact('so', 'do', 'invoice');
    }

    public function test_partial_and_full_customer_payments_use_rcp_prefix_and_enforce_anti_overpayment(): void
    {
        $ctx = $this->seedContext();
        $this->seedOpeningStock($ctx['whJkt'], $ctx['productA'], 50, '60000.00', $ctx['manager']);

        // Past invoice date so due_date (30 days later) is strictly before today -> overdue until paid.
        $pastInvoiceDate = now()->subDays(45)->toDateString();
        $today = now()->toDateString();

        // 10 * 100,000 = 1,000,000 + 11% tax = 1,110,000.00
        ['invoice' => $invoice] = $this->createSalesInvoice(
            $ctx['sales'],
            $ctx['warehouse'],
            $ctx['finance'],
            $ctx['customer1'],
            $ctx['whJkt'],
            $ctx['productA'],
            10,
            '100000.00',
            '11.00',
            $pastInvoiceDate,
            true,
        );

        $this->assertSame('1110000.00', (string) $invoice->grand_total);
        $this->assertTrue($invoice->is_overdue);

        // Payment 1: partial 500,000.00 via bank_transfer
        $this->actingAs($ctx['finance'])
            ->post(route('sales.sales-invoices.payments.store', $invoice), [
                'payment_date' => $today,
                'amount' => '500000.00',
                'payment_method' => PaymentMethod::BankTransfer->value,
                'reference_number' => 'TRF-001',
                'notes' => 'First installment',
            ])
            ->assertRedirect(route('sales.sales-invoices.show', $invoice));

        $payment1 = CustomerPayment::query()->latest('id')->firstOrFail();
        $this->assertStringStartsWith('RCP-', $payment1->payment_number);
        $this->assertMatchesRegularExpression('/^RCP-\d{8}-\d{4}$/', $payment1->payment_number);
        $this->assertSame(CustomerPaymentStatus::Posted, $payment1->status);
        $this->assertSame('500000.00', (string) $payment1->amount);
        $this->assertSame(PaymentMethod::BankTransfer, $payment1->payment_method);

        $invoice->refresh();
        $this->assertSame('500000.00', (string) $invoice->paid_amount);
        $this->assertSame('610000.00', $invoice->balance_due);
        $this->assertSame(SalesInvoiceStatus::PartiallyPaid, $invoice->status);
        $this->assertTrue($invoice->is_overdue);

        // Overpayment (610,000.01) -> 422
        $this->actingAs($ctx['finance'])
            ->postJson(route('sales.sales-invoices.payments.store', $invoice), [
                'payment_date' => $today,
                'amount' => '610000.01',
                'payment_method' => PaymentMethod::BankTransfer->value,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('amount');

        // Zero, negative, and >2 decimals -> 422
        foreach (['0.00', '-50000.00', '100.123'] as $badAmount) {
            $this->actingAs($ctx['finance'])
                ->postJson(route('sales.sales-invoices.payments.store', $invoice), [
                    'payment_date' => $today,
                    'amount' => $badAmount,
                    'payment_method' => PaymentMethod::Cash->value,
                ])
                ->assertUnprocessable()
                ->assertJsonValidationErrors('amount');
        }

        // Draft invoice -> 422 (use customer2 so customer1's overdue invoice doesn't block auto-confirm)
        ['invoice' => $draftInvoice] = $this->createSalesInvoice(
            $ctx['sales'],
            $ctx['warehouse'],
            $ctx['finance'],
            $ctx['customer2'],
            $ctx['whJkt'],
            $ctx['productA'],
            2,
            '100000.00',
            '11.00',
            $today,
            false,
        );

        $this->actingAs($ctx['finance'])
            ->postJson(route('sales.sales-invoices.payments.store', $draftInvoice), [
                'payment_date' => $today,
                'amount' => '1000.00',
                'payment_method' => PaymentMethod::Cash->value,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('status');

        // Cancelled invoice -> 422
        $this->actingAs($ctx['finance'])
            ->post(route('sales.sales-invoices.cancel', $draftInvoice), ['cancellation_reason' => 'Cancelled draft'])
            ->assertRedirect();
        $this->actingAs($ctx['finance'])
            ->postJson(route('sales.sales-invoices.payments.store', $draftInvoice->fresh()), [
                'payment_date' => $today,
                'amount' => '1000.00',
                'payment_method' => PaymentMethod::Cash->value,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('status');

        // Void invoice -> 422
        ['invoice' => $voidInvoice] = $this->createSalesInvoice(
            $ctx['sales'],
            $ctx['warehouse'],
            $ctx['finance'],
            $ctx['customer2'],
            $ctx['whJkt'],
            $ctx['productA'],
            2,
            '100000.00',
            '11.00',
            $today,
            true,
        );
        $this->actingAs($ctx['finance'])
            ->post(route('sales.sales-invoices.void', $voidInvoice), ['void_reason' => 'Entered wrong date'])
            ->assertRedirect();
        $this->actingAs($ctx['finance'])
            ->postJson(route('sales.sales-invoices.payments.store', $voidInvoice->fresh()), [
                'payment_date' => $today,
                'amount' => '1000.00',
                'payment_method' => PaymentMethod::Cash->value,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('status');

        // Payment 2: remaining 610,000.00 via giro -> Paid & is_overdue=false
        $this->actingAs($ctx['finance'])
            ->post(route('sales.sales-invoices.payments.store', $invoice), [
                'payment_date' => $today,
                'amount' => '610000.00',
                'payment_method' => PaymentMethod::Giro->value,
                'reference_number' => 'GIRO-002',
            ])
            ->assertRedirect(route('sales.sales-invoices.show', $invoice));

        $payment2 = CustomerPayment::query()->latest('id')->firstOrFail();
        $this->assertStringStartsWith('RCP-', $payment2->payment_number);
        $this->assertNotSame($payment1->payment_number, $payment2->payment_number);

        $invoice->refresh();
        $this->assertSame('1110000.00', (string) $invoice->paid_amount);
        $this->assertSame('0.00', $invoice->balance_due);
        $this->assertSame(SalesInvoiceStatus::Paid, $invoice->status);
        $this->assertFalse($invoice->is_overdue);
        $this->assertCount(2, $invoice->payments);

        // Additional payment on Paid invoice -> 422
        $this->actingAs($ctx['finance'])
            ->postJson(route('sales.sales-invoices.payments.store', $invoice), [
                'payment_date' => $today,
                'amount' => '1.00',
                'payment_method' => PaymentMethod::Cash->value,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('status');
    }

    public function test_void_payment_unwinds_paid_invoice_to_unpaid_and_reenables_void_invoice(): void
    {
        $ctx = $this->seedContext();
        $this->seedOpeningStock($ctx['whJkt'], $ctx['productA'], 30, '60000.00', $ctx['manager']);
        $today = now()->toDateString();

        ['do' => $do, 'invoice' => $invoice] = $this->createSalesInvoice(
            $ctx['sales'],
            $ctx['warehouse'],
            $ctx['finance'],
            $ctx['customer1'],
            $ctx['whJkt'],
            $ctx['productA'],
            10,
            '100000.00',
            '11.00',
            $today,
            true,
        );

        $this->actingAs($ctx['finance'])
            ->post(route('sales.sales-invoices.payments.store', $invoice), [
                'payment_date' => $today,
                'amount' => '1110000.00',
                'payment_method' => PaymentMethod::BankTransfer->value,
                'reference_number' => 'TRF-FULL-01',
            ])
            ->assertRedirect(route('sales.sales-invoices.show', $invoice));

        $payment = CustomerPayment::query()->latest('id')->firstOrFail();
        $this->assertSame(SalesInvoiceStatus::Paid, $invoice->fresh()->status);

        // Void Invoice while Paid fails 422 (paid_amount > 0)
        $this->actingAs($ctx['finance'])
            ->postJson(route('sales.sales-invoices.void', $invoice), [
                'void_reason' => 'Cannot void paid invoice',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('status');

        // Void Payment without void_reason -> 422
        $this->actingAs($ctx['manager'])
            ->postJson(route('sales.customer-payments.void', $payment), [
                'void_reason' => '   ',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('void_reason');

        // Operational Manager voids payment with reason -> unwinds Paid to Unpaid
        $this->actingAs($ctx['manager'])
            ->post(route('sales.customer-payments.void', $payment), [
                'void_reason' => 'Bank transfer recalled by customer',
            ])
            ->assertRedirect(route('sales.sales-invoices.show', $invoice));

        $payment->refresh();
        $invoice->refresh();

        $this->assertSame(CustomerPaymentStatus::Void, $payment->status);
        $this->assertSame($ctx['manager']->id, $payment->voided_by);
        $this->assertNotNull($payment->voided_at);
        $this->assertSame('Bank transfer recalled by customer', $payment->void_reason);
        $this->assertSame('0.00', (string) $invoice->paid_amount);
        $this->assertSame('1110000.00', $invoice->balance_due);
        $this->assertSame(SalesInvoiceStatus::Unpaid, $invoice->status);

        // Double-void -> 422
        $this->actingAs($ctx['manager'])
            ->postJson(route('sales.customer-payments.void', $payment), [
                'void_reason' => 'Second void attempt',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('status');

        // Finance can now Void Invoice -> status=void, pivot DO released (is_active_claim=false)
        $this->actingAs($ctx['finance'])
            ->post(route('sales.sales-invoices.void', $invoice), [
                'void_reason' => 'Re-issuing invoice with corrected billing note',
            ])
            ->assertRedirect(route('sales.sales-invoices.show', $invoice));

        $this->assertSame(SalesInvoiceStatus::Void, $invoice->fresh()->status);

        $pivot = DB::table('sales_invoice_delivery_orders')
            ->where('sales_invoice_id', $invoice->id)
            ->where('delivery_order_id', $do->id)
            ->first();
        $this->assertNotNull($pivot);
        $this->assertFalse((bool) $pivot->is_active_claim);

        // Forensic CustomerPayment audit logs for created & voided
        $createdLog = Activity::query()
            ->where('log_name', 'CustomerPayment')
            ->where('event', 'created')
            ->where('subject_id', $payment->id)
            ->first();

        $this->assertNotNull($createdLog);
        $this->assertSame($payment->payment_number, $createdLog->properties['payment_number']);
        $this->assertSame($invoice->invoice_number, $createdLog->properties['invoice_number']);
        $this->assertSame('1110000.00', $createdLog->properties['amount']);
        $this->assertSame(PaymentMethod::BankTransfer->value, $createdLog->properties['payment_method']);

        $voidedLog = Activity::query()
            ->where('log_name', 'CustomerPayment')
            ->where('event', 'voided')
            ->where('subject_id', $payment->id)
            ->first();

        $this->assertNotNull($voidedLog);
        $this->assertSame($payment->payment_number, $voidedLog->properties['payment_number']);
        $this->assertSame($invoice->invoice_number, $voidedLog->properties['invoice_number']);
        $this->assertSame('1110000.00', $voidedLog->properties['amount']);
        $this->assertSame(PaymentMethod::BankTransfer->value, $voidedLog->properties['payment_method']);
        $this->assertSame('Bank transfer recalled by customer', $voidedLog->properties['void_reason']);
    }

    public function test_company_wide_register_filters_date_validation_and_no_edit_delete_routes(): void
    {
        $ctx = $this->seedContext();
        $this->seedOpeningStock($ctx['whJkt'], $ctx['productA'], 20, '60000.00', $ctx['manager']);
        $this->seedOpeningStock($ctx['whSby'], $ctx['productA'], 20, '60000.00', $ctx['manager']);

        $date1 = '2026-12-10';
        $date2 = '2026-12-20';

        // Invoice in WH-JKT-01 (customer 1)
        ['invoice' => $invJkt] = $this->createSalesInvoice(
            $ctx['sales'],
            $ctx['warehouse'],
            $ctx['finance'],
            $ctx['customer1'],
            $ctx['whJkt'],
            $ctx['productA'],
            5,
            '100000.00',
            '11.00',
            $date1,
            true,
        );

        // Invoice in WH-SBY-01 (customer 2)
        ['invoice' => $invSby] = $this->createSalesInvoice(
            $ctx['sales'],
            $ctx['warehouse'],
            $ctx['finance'],
            $ctx['customer2'],
            $ctx['whSby'],
            $ctx['productA'],
            4,
            '100000.00',
            '11.00',
            $date2,
            true,
        );

        $invoiceService = app(SalesInvoiceService::class);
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
        $invoiceService->voidPayment($ctx['manager'], $paySby, 'Giro cancelled by issuer');

        // All-warehouse Finance sees ALL payments across warehouses.
        $this->actingAs($ctx['finance'])
            ->get(route('sales.customer-payments.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('sales/customer-payments/Index')
                ->has('payments.data', 2)
            );

        // Warehouse-scoped user WITH customer-payments.view sees only WH-JKT-01 payments.
        $this->actingAs($ctx['scopedPaymentViewer'])
            ->get(route('sales.customer-payments.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('sales/customer-payments/Index')
                ->has('payments.data', 1)
                ->where('payments.data.0.id', $payJkt->id)
            );

        // Warehouse & Purchasing -> 403 on index, store, void
        foreach ([$ctx['warehouse'], $ctx['purchasing']] as $deniedUser) {
            $this->actingAs($deniedUser)
                ->get(route('sales.customer-payments.index'))
                ->assertForbidden();
            $this->actingAs($deniedUser)
                ->post(route('sales.sales-invoices.payments.store', $invJkt), [
                    'payment_date' => $date1,
                    'amount' => '1000.00',
                    'payment_method' => PaymentMethod::Cash->value,
                ])
                ->assertForbidden();
            $this->actingAs($deniedUser)
                ->post(route('sales.customer-payments.void', $payJkt), [
                    'void_reason' => 'Not allowed',
                ])
                ->assertForbidden();
        }

        // Sales -> 200 index, 403 store/void
        $this->actingAs($ctx['sales'])
            ->get(route('sales.customer-payments.index'))
            ->assertOk();
        $this->actingAs($ctx['sales'])
            ->post(route('sales.sales-invoices.payments.store', $invJkt), [
                'payment_date' => $date1,
                'amount' => '1000.00',
                'payment_method' => PaymentMethod::Cash->value,
            ])
            ->assertForbidden();
        $this->actingAs($ctx['sales'])
            ->post(route('sales.customer-payments.void', $payJkt), [
                'void_reason' => 'Not allowed',
            ])
            ->assertForbidden();

        // Operational Manager -> 200 index, 403 store, allowed void
        $this->actingAs($ctx['manager'])
            ->get(route('sales.customer-payments.index'))
            ->assertOk();
        $this->actingAs($ctx['manager'])
            ->post(route('sales.sales-invoices.payments.store', $invJkt), [
                'payment_date' => $date1,
                'amount' => '1000.00',
                'payment_method' => PaymentMethod::Cash->value,
            ])
            ->assertForbidden();

        // Finance -> 200 index, allowed store & void
        $this->actingAs($ctx['finance'])
            ->get(route('sales.customer-payments.index'))
            ->assertOk();
        $this->actingAs($ctx['finance'])
            ->post(route('sales.sales-invoices.payments.store', $invJkt), [
                'payment_date' => $date1,
                'amount' => '50000.00',
                'payment_method' => PaymentMethod::Cash->value,
            ])
            ->assertRedirect(route('sales.sales-invoices.show', $invJkt));

        $payJkt2 = CustomerPayment::query()->latest('id')->firstOrFail();
        $this->actingAs($ctx['manager'])
            ->post(route('sales.customer-payments.void', $payJkt2), [
                'void_reason' => 'Manager void permission check',
            ])
            ->assertRedirect(route('sales.sales-invoices.show', $invJkt));

        // Filters: case-insensitive search (ref, payment_number, invoice_number, customer name), customer_id, method, status, date range
        $this->actingAs($ctx['finance'])
            ->get(route('sales.customer-payments.index', ['search' => 'ref-sby-beta']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('payments.data', 1)
                ->where('payments.data.0.id', $paySby->id)
            );

        $this->actingAs($ctx['finance'])
            ->get(route('sales.customer-payments.index', ['search' => strtolower($payJkt->payment_number)]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('payments.data', 1)
                ->where('payments.data.0.id', $payJkt->id)
            );

        $this->actingAs($ctx['finance'])
            ->get(route('sales.customer-payments.index', ['search' => strtolower($invSby->invoice_number)]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('payments.data', 1)
                ->where('payments.data.0.id', $paySby->id)
            );

        $this->actingAs($ctx['finance'])
            ->get(route('sales.customer-payments.index', ['search' => 'sinar abadi']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('payments.data', 1)
                ->where('payments.data.0.id', $paySby->id)
            );

        $this->actingAs($ctx['finance'])
            ->get(route('sales.customer-payments.index', ['customer_id' => $ctx['customer1']->id]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('payments.data', 2));

        $this->actingAs($ctx['finance'])
            ->get(route('sales.customer-payments.index', ['payment_method' => PaymentMethod::Giro->value]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('payments.data', 1)
                ->where('payments.data.0.id', $paySby->id)
            );

        $this->actingAs($ctx['finance'])
            ->get(route('sales.customer-payments.index', ['status' => CustomerPaymentStatus::Void->value]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('payments.data', 2)
            );

        $this->actingAs($ctx['finance'])
            ->get(route('sales.customer-payments.index', ['status' => CustomerPaymentStatus::Posted->value]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('payments.data', 1)
                ->where('payments.data.0.id', $payJkt->id)
            );

        $this->actingAs($ctx['finance'])
            ->get(route('sales.customer-payments.index', ['status' => 'all']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('payments.data', 3));

        $this->actingAs($ctx['finance'])
            ->get(route('sales.customer-payments.index', [
                'date_from' => '2026-12-15',
                'date_to' => '2026-12-25',
            ]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('payments.data', 1)
                ->where('payments.data.0.id', $paySby->id)
            );

        // Strict date validation: malformed dates & inverted range -> 422
        foreach (['0000-01-01', '2026-02-31', 'not-a-date'] as $invalidDate) {
            $this->actingAs($ctx['finance'])
                ->getJson(route('sales.customer-payments.index', ['date_from' => $invalidDate]))
                ->assertUnprocessable();
        }

        $this->actingAs($ctx['finance'])
            ->getJson(route('sales.customer-payments.index', [
                'date_from' => '2026-12-25',
                'date_to' => '2026-12-15',
            ]))
            ->assertUnprocessable();

        // SalesInvoiceController::show includes payment history while preserving margin anti-leak
        $this->actingAs($ctx['sales'])
            ->get(route('sales.sales-invoices.show', $invJkt))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('sales/sales-invoices/Show')
                ->where('canViewMargin', false)
                ->where('invoice.total_cogs', null)
                ->where('invoice.gross_profit', null)
                ->where('invoice.gross_margin_percent', null)
                ->where('invoice.items.0.cogs_total', null)
                ->where('invoice.delivery_orders.0.total_cogs', null)
                ->has('payments', 2)
                ->has('paymentMethods', 4)
                ->where('defaultPaymentDate', now()->toDateString())
            );

        $this->actingAs($ctx['finance'])
            ->get(route('sales.sales-invoices.show', $invJkt))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('sales/sales-invoices/Show')
                ->where('canViewMargin', true)
                ->where('invoice.total_cogs', '300000.00')
                ->has('payments', 2)
                ->has('paymentMethods', 4)
                ->where('defaultPaymentDate', now()->toDateString())
            );

        // PostgreSQL CHECK (amount > 0) constraint verified cleanly via savepoint
        foreach (['0.00', '-10.00'] as $invalidDbAmount) {
            $caught = false;
            try {
                DB::transaction(function () use ($invJkt, $ctx, $invalidDbAmount, $date1): void {
                    DB::table('customer_payments')->insert([
                        'payment_number' => 'RCP-CHK-'.str_replace(['.', '-'], '', $invalidDbAmount),
                        'sales_invoice_id' => $invJkt->id,
                        'payment_date' => $date1,
                        'amount' => $invalidDbAmount,
                        'payment_method' => PaymentMethod::Cash->value,
                        'status' => CustomerPaymentStatus::Posted->value,
                        'created_by' => $ctx['finance']->id,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                });
            } catch (QueryException $e) {
                $caught = ($e->errorInfo[0] ?? $e->getCode()) === '23514';
            }

            $this->assertTrue($caught, "Expected PostgreSQL CHECK violation (23514) for amount {$invalidDbAmount}.");
        }

        // PUT/PATCH/DELETE on /sales/customer-payments/{id} return 404/405
        foreach (['put', 'patch', 'delete'] as $method) {
            $response = $this->actingAs($ctx['finance'])
                ->{$method}("/sales/customer-payments/{$payJkt->id}");

            $this->assertContains($response->getStatusCode(), [404, 405]);
        }
    }
}
