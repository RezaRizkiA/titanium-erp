<?php

namespace Tests\Feature\Core;

use App\Enums\DeliveryOrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\SalesInvoiceStatus;
use App\Enums\SalesOrderStatus;
use App\Enums\StockMovementType;
use App\Enums\SupplierInvoiceStatus;
use App\Enums\SystemPermission;
use App\Enums\SystemRole;
use App\Models\Category;
use App\Models\Customer;
use App\Models\CustomerPayment;
use App\Models\DeliveryOrder;
use App\Models\GoodsReceipt;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\SalesInvoice;
use App\Models\SalesOrder;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\SupplierInvoicePayment;
use App\Models\Uom;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Inventory\StockLedgerEntryData;
use App\Services\Inventory\StockLedgerService;
use App\Services\Procurement\GoodsReceiptService;
use App\Services\Procurement\PurchaseOrderService;
use App\Services\Procurement\SupplierInvoiceService;
use App\Services\Sales\SalesInvoiceService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class ApArWarehouseScopingTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array{
     *     whA: Warehouse,
     *     whB: Warehouse,
     *     supplier: Supplier,
     *     customer: Customer,
     *     product: Product,
     *     purchasing: User,
     *     sales: User,
     *     manager: User,
     *     warehouse: User,
     *     finance: User,
     *     scopedApArUser: User,
     *     noWarehouseUser: User,
     * }
     */
    private function seedBaseContext(): array
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $whA = Warehouse::factory()->create(['code' => 'WH-A-01', 'name' => 'Warehouse Alpha']);
        $whB = Warehouse::factory()->create(['code' => 'WH-B-01', 'name' => 'Warehouse Bravo']);

        $supplier = Supplier::factory()->create([
            'code' => 'SUP-SCOPED-01',
            'name' => 'PT Baja Nasional',
            'payment_terms_days' => 30,
            'is_active' => true,
        ]);

        $customer = Customer::factory()->withCredit(50000000.00, 30)->create([
            'code' => 'CUST-SCOPED-01',
            'name' => 'PT Karya Mandiri',
            'is_active' => true,
        ]);

        $category = Category::factory()->create();
        $uom = Uom::factory()->create(['code' => 'PCS', 'name' => 'Pieces']);

        $product = Product::factory()->create([
            'sku' => 'SKU-SCOPE-01',
            'name' => 'Steel Pipe Schedule 40',
            'category_id' => $category->id,
            'uom_id' => $uom->id,
            'purchase_price' => '100000.00',
            'selling_price' => '150000.00',
            'is_active' => true,
        ]);

        $purchasing = User::factory()->create(['is_active' => true, 'has_all_warehouse_access' => true]);
        $purchasing->assignRole(SystemRole::Purchasing->value);

        $sales = User::factory()->create(['is_active' => true, 'has_all_warehouse_access' => true]);
        $sales->assignRole(SystemRole::Sales->value);

        $manager = User::factory()->create(['is_active' => true, 'has_all_warehouse_access' => true]);
        $manager->assignRole(SystemRole::OperationalManager->value);

        $warehouse = User::factory()->create(['is_active' => true, 'has_all_warehouse_access' => true]);
        $warehouse->assignRole(SystemRole::Warehouse->value);

        $finance = User::factory()->create(['is_active' => true, 'has_all_warehouse_access' => true]);
        $finance->assignRole(SystemRole::Finance->value);

        $stockLedger = app(StockLedgerService::class);
        foreach ([$whA, $whB] as $wh) {
            $stockLedger->record(new StockLedgerEntryData(
                warehouseId: $wh->id,
                productId: $product->id,
                movementType: StockMovementType::OpeningStock,
                quantityDelta: 50,
                unitCost: '100000.00',
                referenceType: 'opening_stock',
                referenceId: $product->id,
                referenceNumber: "OS-{$wh->code}-{$product->sku}",
                actorId: $manager->id,
                notes: 'Opening stock for scoping tests',
            ));
        }

        $scopedRole = Role::create(['name' => 'Branch Finance Operator', 'guard_name' => 'web', 'is_system' => false]);
        $scopedRole->syncPermissions([
            SystemPermission::SupplierInvoicesView->value,
            SystemPermission::SupplierInvoicesCreate->value,
            SystemPermission::SupplierInvoicesPost->value,
            SystemPermission::SupplierInvoicesVoid->value,
            SystemPermission::SupplierPaymentsView->value,
            SystemPermission::SupplierPaymentsCreate->value,
            SystemPermission::SupplierPaymentsVoid->value,
            SystemPermission::SalesInvoicesView->value,
            SystemPermission::SalesInvoicesCreate->value,
            SystemPermission::SalesInvoicesPost->value,
            SystemPermission::SalesInvoicesVoid->value,
            SystemPermission::CustomerPaymentsView->value,
            SystemPermission::CustomerPaymentsCreate->value,
            SystemPermission::CustomerPaymentsVoid->value,
        ]);

        $scopedApArUser = User::factory()->create([
            'is_active' => true,
            'has_all_warehouse_access' => false,
        ]);
        $scopedApArUser->assignRole($scopedRole);
        $scopedApArUser->warehouses()->sync([$whA->id]);

        $noWarehouseUser = User::factory()->create([
            'is_active' => true,
            'has_all_warehouse_access' => false,
        ]);
        $noWarehouseUser->assignRole($scopedRole);

        return compact(
            'whA',
            'whB',
            'supplier',
            'customer',
            'product',
            'purchasing',
            'sales',
            'manager',
            'warehouse',
            'finance',
            'scopedApArUser',
            'noWarehouseUser',
        );
    }

    /**
     * @return array{po: PurchaseOrder, gr: GoodsReceipt}
     */
    private function createApprovedPoWithPostedGr(
        User $purchasing,
        User $manager,
        User $warehouse,
        Supplier $supplier,
        Warehouse $wh,
        Product $product,
        int $qty = 5,
        string $unitPrice = '100000.00',
        string $taxRate = '0.00',
    ): array {
        $poService = app(PurchaseOrderService::class);
        $grService = app(GoodsReceiptService::class);

        $po = $poService->createDraft($purchasing, [
            'supplier_id' => $supplier->id,
            'warehouse_id' => $wh->id,
            'order_date' => now()->toDateString(),
            'expected_delivery_date' => null,
            'tax_rate' => $taxRate,
            'notes' => null,
            'items' => [
                ['product_id' => $product->id, 'ordered_qty' => $qty, 'unit_price' => $unitPrice],
            ],
        ]);
        $po = $poService->submit($purchasing, $po);
        $po = $poService->approve($manager, $po)->load('items');

        $gr = $grService->createDraft($warehouse, [
            'purchase_order_id' => $po->id,
            'received_date' => now()->toDateString(),
            'supplier_delivery_note' => null,
            'notes' => null,
            'items' => [
                ['purchase_order_item_id' => $po->items->first()->id, 'quantity' => $qty],
            ],
        ]);
        $gr = $grService->post($warehouse, $gr)->load('items');

        return compact('po', 'gr');
    }

    /**
     * @return array{so: SalesOrder, do: DeliveryOrder}
     */
    private function createConfirmedSoWithPostedDo(
        User $sales,
        User $manager,
        Customer $customer,
        Warehouse $wh,
        Product $product,
        int $qty = 4,
        string $unitPrice = '150000.00',
        string $taxRate = '0.00',
    ): array {
        $this->actingAs($sales)->post('/sales/sales-orders', [
            'customer_id' => $customer->id,
            'warehouse_id' => $wh->id,
            'customer_po_number' => null,
            'order_date' => now()->toDateString(),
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

        $this->actingAs($manager)->post('/sales/delivery-orders', [
            'sales_order_id' => $so->id,
            'delivery_date' => now()->toDateString(),
            'recipient_name' => 'Dock Receiver',
            'items' => [
                ['sales_order_item_id' => $so->items()->firstOrFail()->id, 'quantity' => $qty],
            ],
        ])->assertRedirect();

        $do = DeliveryOrder::query()->latest('id')->firstOrFail();
        $this->actingAs($manager)
            ->post("/sales/delivery-orders/{$do->id}/post")
            ->assertRedirect("/sales/delivery-orders/{$do->id}");
        $do->refresh();
        $this->assertSame(DeliveryOrderStatus::Posted, $do->status);

        return compact('so', 'do');
    }

    private function assertThrowsForbidden(callable $callback, string $message): void
    {
        try {
            $callback();
            $this->fail("Expected 403 HttpException: {$message}");
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode(), $message);
        }
    }

    public function test_all_warehouse_finance_retains_company_wide_ap_and_ar(): void
    {
        $ctx = $this->seedBaseContext();
        $today = now()->toDateString();
        $apService = app(SupplierInvoiceService::class);
        $arService = app(SalesInvoiceService::class);

        $apA = $this->createApprovedPoWithPostedGr($ctx['purchasing'], $ctx['manager'], $ctx['warehouse'], $ctx['supplier'], $ctx['whA'], $ctx['product'], 5, '100000.00');
        $apB = $this->createApprovedPoWithPostedGr($ctx['purchasing'], $ctx['manager'], $ctx['warehouse'], $ctx['supplier'], $ctx['whB'], $ctx['product'], 3, '100000.00');

        $sinvA = $apService->post($ctx['finance'], $apService->createDraft($ctx['finance'], [
            'purchase_order_id' => $apA['po']->id,
            'supplier_invoice_number' => 'SINV-A-01',
            'invoice_date' => $today,
            'goods_receipt_ids' => [$apA['gr']->id],
        ]));
        $sinvB = $apService->post($ctx['finance'], $apService->createDraft($ctx['finance'], [
            'purchase_order_id' => $apB['po']->id,
            'supplier_invoice_number' => 'SINV-B-01',
            'invoice_date' => $today,
            'goods_receipt_ids' => [$apB['gr']->id],
        ]));
        $apService->recordPayment($ctx['finance'], $sinvA, [
            'payment_date' => $today,
            'amount' => '100000.00',
            'payment_method' => PaymentMethod::BankTransfer->value,
        ]);
        $apService->recordPayment($ctx['finance'], $sinvB, [
            'payment_date' => $today,
            'amount' => '50000.00',
            'payment_method' => PaymentMethod::BankTransfer->value,
        ]);

        $arA = $this->createConfirmedSoWithPostedDo($ctx['sales'], $ctx['manager'], $ctx['customer'], $ctx['whA'], $ctx['product'], 4, '150000.00');
        $arB = $this->createConfirmedSoWithPostedDo($ctx['sales'], $ctx['manager'], $ctx['customer'], $ctx['whB'], $ctx['product'], 2, '150000.00');

        $invA = $arService->post($ctx['finance'], $arService->createDraft($ctx['finance'], [
            'sales_order_id' => $arA['so']->id,
            'invoice_date' => $today,
            'delivery_order_ids' => [$arA['do']->id],
        ]));
        $invB = $arService->post($ctx['finance'], $arService->createDraft($ctx['finance'], [
            'sales_order_id' => $arB['so']->id,
            'invoice_date' => $today,
            'delivery_order_ids' => [$arB['do']->id],
        ]));
        $arService->recordPayment($ctx['finance'], $invA, [
            'payment_date' => $today,
            'amount' => '200000.00',
            'payment_method' => PaymentMethod::BankTransfer->value,
        ]);
        $arService->recordPayment($ctx['finance'], $invB, [
            'payment_date' => $today,
            'amount' => '100000.00',
            'payment_method' => PaymentMethod::BankTransfer->value,
        ]);

        $this->actingAs($ctx['finance'])
            ->get(route('procurement.supplier-invoices.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('kpis.outstanding_ap', '650000.00')
                ->has('invoices.data', 2)
            );

        $this->actingAs($ctx['finance'])
            ->get(route('procurement.supplier-payments.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('payments.data', 2)
            );

        $this->actingAs($ctx['finance'])
            ->get(route('sales.sales-invoices.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('kpis.outstanding_ar', '600000.00')
                ->has('invoices.data', 2)
            );

        $this->actingAs($ctx['finance'])
            ->get(route('sales.customer-payments.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('payments.data', 2)
            );

        $this->actingAs($ctx['finance'])
            ->get(route('procurement.supplier-invoices.show', $sinvB))
            ->assertOk();
        $this->actingAs($ctx['finance'])
            ->get(route('sales.sales-invoices.show', $invB))
            ->assertOk();
    }

    public function test_wh_a_scoped_user_sees_only_wh_a_ap_and_gets_403_on_wh_b_show_and_edit(): void
    {
        $ctx = $this->seedBaseContext();
        $today = now()->toDateString();
        $yesterday = now()->subDay()->toDateString();
        $apService = app(SupplierInvoiceService::class);

        $apA = $this->createApprovedPoWithPostedGr($ctx['purchasing'], $ctx['manager'], $ctx['warehouse'], $ctx['supplier'], $ctx['whA'], $ctx['product'], 5, '100000.00');
        $apB = $this->createApprovedPoWithPostedGr($ctx['purchasing'], $ctx['manager'], $ctx['warehouse'], $ctx['supplier'], $ctx['whB'], $ctx['product'], 4, '100000.00');
        $apBDraft = $this->createApprovedPoWithPostedGr($ctx['purchasing'], $ctx['manager'], $ctx['warehouse'], $ctx['supplier'], $ctx['whB'], $ctx['product'], 2, '100000.00');

        $sinvA = $apService->post($ctx['finance'], $apService->createDraft($ctx['finance'], [
            'purchase_order_id' => $apA['po']->id,
            'supplier_invoice_number' => 'AP-A-001',
            'invoice_date' => $yesterday,
            'due_date' => $yesterday,
            'goods_receipt_ids' => [$apA['gr']->id],
        ]));
        $sinvB = $apService->post($ctx['finance'], $apService->createDraft($ctx['finance'], [
            'purchase_order_id' => $apB['po']->id,
            'supplier_invoice_number' => 'AP-B-001',
            'invoice_date' => $yesterday,
            'due_date' => $yesterday,
            'goods_receipt_ids' => [$apB['gr']->id],
        ]));
        $sinvBDraft = $apService->createDraft($ctx['finance'], [
            'purchase_order_id' => $apBDraft['po']->id,
            'supplier_invoice_number' => 'AP-B-DRAFT',
            'invoice_date' => $today,
            'goods_receipt_ids' => [$apBDraft['gr']->id],
        ]);

        $payA = $apService->recordPayment($ctx['finance'], $sinvA, [
            'payment_date' => $today,
            'amount' => '100000.00',
            'payment_method' => PaymentMethod::BankTransfer->value,
        ]);
        $payB = $apService->recordPayment($ctx['finance'], $sinvB, [
            'payment_date' => $today,
            'amount' => '150000.00',
            'payment_method' => PaymentMethod::BankTransfer->value,
        ]);

        // Index returns only WH-A invoice & WH-A-scoped KPIs (500k - 100k = 400k).
        $this->actingAs($ctx['scopedApArUser'])
            ->get(route('procurement.supplier-invoices.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('kpis.outstanding_ap', '400000.00')
                ->where('kpis.overdue_ap', '400000.00')
                ->where('kpis.overdue_count', 1)
                ->has('invoices.data', 1)
                ->where('invoices.data.0.id', $sinvA->id)
            );

        // Payments index returns only WH-A payment.
        $this->actingAs($ctx['scopedApArUser'])
            ->get(route('procurement.supplier-payments.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('payments.data', 1)
                ->where('payments.data.0.id', $payA->id)
            );

        // Direct WH-A access succeeds; WH-B show & edit (both draft and posted) return 403.
        $this->actingAs($ctx['scopedApArUser'])
            ->get(route('procurement.supplier-invoices.show', $sinvA))
            ->assertOk();
        $this->actingAs($ctx['scopedApArUser'])
            ->get(route('procurement.supplier-invoices.show', $sinvB))
            ->assertForbidden();
        $this->actingAs($ctx['scopedApArUser'])
            ->getJson(route('procurement.supplier-invoices.edit', $sinvB))
            ->assertForbidden();
        $this->actingAs($ctx['scopedApArUser'])
            ->get(route('procurement.supplier-invoices.edit', $sinvBDraft))
            ->assertForbidden();

        // Model scope/helper safety for user with empty warehouse assignment.
        $this->assertSame(0, SupplierInvoice::query()->visibleTo($ctx['noWarehouseUser'])->count());
        $this->assertSame(0, SupplierInvoicePayment::query()->visibleTo($ctx['noWarehouseUser'])->count());
        $this->assertFalse($sinvA->isVisibleTo($ctx['noWarehouseUser']));
        $this->assertFalse($payA->isVisibleTo($ctx['noWarehouseUser']));
        $this->assertTrue($sinvA->isVisibleTo($ctx['scopedApArUser']));
        $this->assertFalse($sinvB->isVisibleTo($ctx['scopedApArUser']));
        $this->assertTrue($payA->isVisibleTo($ctx['scopedApArUser']));
        $this->assertFalse($payB->isVisibleTo($ctx['scopedApArUser']));
    }

    public function test_wh_a_scoped_user_with_write_perms_gets_403_and_zero_mutation_on_wh_b_ap(): void
    {
        $ctx = $this->seedBaseContext();
        $today = now()->toDateString();
        $apService = app(SupplierInvoiceService::class);

        $apBNew = $this->createApprovedPoWithPostedGr($ctx['purchasing'], $ctx['manager'], $ctx['warehouse'], $ctx['supplier'], $ctx['whB'], $ctx['product'], 2, '100000.00');
        $apBDraft = $this->createApprovedPoWithPostedGr($ctx['purchasing'], $ctx['manager'], $ctx['warehouse'], $ctx['supplier'], $ctx['whB'], $ctx['product'], 3, '100000.00');
        $apBUnpaid = $this->createApprovedPoWithPostedGr($ctx['purchasing'], $ctx['manager'], $ctx['warehouse'], $ctx['supplier'], $ctx['whB'], $ctx['product'], 4, '100000.00');

        $sinvBDraft = $apService->createDraft($ctx['finance'], [
            'purchase_order_id' => $apBDraft['po']->id,
            'supplier_invoice_number' => 'AP-B-DRAFT-W',
            'invoice_date' => $today,
            'goods_receipt_ids' => [$apBDraft['gr']->id],
        ]);
        $sinvBUnpaid = $apService->post($ctx['finance'], $apService->createDraft($ctx['finance'], [
            'purchase_order_id' => $apBUnpaid['po']->id,
            'supplier_invoice_number' => 'AP-B-UNPAID-W',
            'invoice_date' => $today,
            'goods_receipt_ids' => [$apBUnpaid['gr']->id],
        ]));
        $payB = $apService->recordPayment($ctx['finance'], $sinvBUnpaid, [
            'payment_date' => $today,
            'amount' => '100000.00',
            'payment_method' => PaymentMethod::BankTransfer->value,
        ]);

        // Unpaid invoice without payments so void is otherwise eligible.
        $apBVoidable = $this->createApprovedPoWithPostedGr($ctx['purchasing'], $ctx['manager'], $ctx['warehouse'], $ctx['supplier'], $ctx['whB'], $ctx['product'], 2, '100000.00');
        $sinvBVoidable = $apService->post($ctx['finance'], $apService->createDraft($ctx['finance'], [
            'purchase_order_id' => $apBVoidable['po']->id,
            'supplier_invoice_number' => 'AP-B-VOIDABLE-W',
            'invoice_date' => $today,
            'goods_receipt_ids' => [$apBVoidable['gr']->id],
        ]));

        $initialInvoiceCount = SupplierInvoice::query()->count();
        $initialPaymentCount = SupplierInvoicePayment::query()->count();

        // HTTP layer: all cross-warehouse mutations return 403 (not 422).
        $this->actingAs($ctx['scopedApArUser'])
            ->postJson(route('procurement.supplier-invoices.store'), [
                'purchase_order_id' => $apBNew['po']->id,
                'supplier_invoice_number' => 'AP-B-STEAL',
                'invoice_date' => $today,
                'goods_receipt_ids' => [$apBNew['gr']->id],
            ])
            ->assertForbidden();

        // Non-existent PO ID with non-existent GR ID still falls through to normal 422 validation.
        $this->actingAs($ctx['scopedApArUser'])
            ->postJson(route('procurement.supplier-invoices.store'), [
                'purchase_order_id' => 999999,
                'supplier_invoice_number' => 'AP-MISSING-PO',
                'invoice_date' => $today,
                'goods_receipt_ids' => [999999],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('purchase_order_id');

        $this->actingAs($ctx['scopedApArUser'])
            ->putJson(route('procurement.supplier-invoices.update', $sinvBDraft), [
                'supplier_invoice_number' => 'AP-B-TAMPER',
                'invoice_date' => $today,
                'goods_receipt_ids' => [$apBDraft['gr']->id],
            ])
            ->assertForbidden();

        $this->actingAs($ctx['scopedApArUser'])
            ->postJson(route('procurement.supplier-invoices.cancel', $sinvBDraft), [
                'cancellation_reason' => 'Unauthorized cancel',
            ])
            ->assertForbidden();

        $this->actingAs($ctx['scopedApArUser'])
            ->postJson(route('procurement.supplier-invoices.post', $sinvBDraft))
            ->assertForbidden();

        // Even with invalid/empty void_reason, unauthorized user must get 403 (not 422).
        $this->actingAs($ctx['scopedApArUser'])
            ->postJson(route('procurement.supplier-invoices.void', $sinvBVoidable), [
                'void_reason' => '',
            ])
            ->assertForbidden();

        $this->actingAs($ctx['scopedApArUser'])
            ->postJson(route('procurement.supplier-invoices.void', $sinvBVoidable), [
                'void_reason' => 'Unauthorized void',
            ])
            ->assertForbidden();

        $this->actingAs($ctx['scopedApArUser'])
            ->postJson(route('procurement.supplier-invoices.payments.store', $sinvBUnpaid), [
                'payment_date' => $today,
                'amount' => '50000.00',
                'payment_method' => PaymentMethod::Cash->value,
            ])
            ->assertForbidden();

        $this->actingAs($ctx['scopedApArUser'])
            ->postJson(route('procurement.supplier-payments.void', $payB), [
                'void_reason' => '',
            ])
            ->assertForbidden();

        // Direct Service layer: all 7 methods enforce warehouse scope inside transaction.
        $this->assertThrowsForbidden(
            fn () => $apService->createDraft($ctx['scopedApArUser'], [
                'purchase_order_id' => $apBNew['po']->id,
                'supplier_invoice_number' => 'AP-B-SVC-NEW',
                'invoice_date' => $today,
                'goods_receipt_ids' => [$apBNew['gr']->id],
            ]),
            'SupplierInvoiceService::createDraft',
        );
        $this->assertThrowsForbidden(
            fn () => $apService->updateDraft($ctx['scopedApArUser'], $sinvBDraft, [
                'supplier_invoice_number' => 'AP-B-SVC-UPD',
                'invoice_date' => $today,
                'goods_receipt_ids' => [$apBDraft['gr']->id],
            ]),
            'SupplierInvoiceService::updateDraft',
        );
        $this->assertThrowsForbidden(
            fn () => $apService->cancelDraft($ctx['scopedApArUser'], $sinvBDraft, 'Attempt'),
            'SupplierInvoiceService::cancelDraft',
        );
        $this->assertThrowsForbidden(
            fn () => $apService->post($ctx['scopedApArUser'], $sinvBDraft),
            'SupplierInvoiceService::post',
        );
        $this->assertThrowsForbidden(
            fn () => $apService->void($ctx['scopedApArUser'], $sinvBVoidable, 'Attempt'),
            'SupplierInvoiceService::void',
        );
        $this->assertThrowsForbidden(
            fn () => $apService->recordPayment($ctx['scopedApArUser'], $sinvBUnpaid, [
                'payment_date' => $today,
                'amount' => '50000.00',
                'payment_method' => PaymentMethod::Cash->value,
            ]),
            'SupplierInvoiceService::recordPayment',
        );
        $this->assertThrowsForbidden(
            fn () => $apService->voidPayment($ctx['scopedApArUser'], $payB, 'Attempt'),
            'SupplierInvoiceService::voidPayment',
        );

        // Zero DB mutations occurred.
        $this->assertSame($initialInvoiceCount, SupplierInvoice::query()->count());
        $this->assertSame($initialPaymentCount, SupplierInvoicePayment::query()->count());
        $this->assertSame(SupplierInvoiceStatus::Draft, $sinvBDraft->fresh()->status);
        $this->assertSame('AP-B-DRAFT-W', $sinvBDraft->fresh()->supplier_invoice_number);
        $this->assertSame(SupplierInvoiceStatus::Unpaid, $sinvBVoidable->fresh()->status);
        $this->assertSame('100000.00', (string) $sinvBUnpaid->fresh()->paid_amount);
        $this->assertNull($payB->fresh()->voided_at);
    }

    public function test_wh_a_scoped_user_ar_visibility_and_write_blocks_http_and_service(): void
    {
        $ctx = $this->seedBaseContext();
        $today = now()->toDateString();
        $yesterday = now()->subDay()->toDateString();
        $arService = app(SalesInvoiceService::class);

        $arA = $this->createConfirmedSoWithPostedDo($ctx['sales'], $ctx['manager'], $ctx['customer'], $ctx['whA'], $ctx['product'], 4, '150000.00');
        $arBNew = $this->createConfirmedSoWithPostedDo($ctx['sales'], $ctx['manager'], $ctx['customer'], $ctx['whB'], $ctx['product'], 2, '150000.00');
        $arBDraft = $this->createConfirmedSoWithPostedDo($ctx['sales'], $ctx['manager'], $ctx['customer'], $ctx['whB'], $ctx['product'], 2, '150000.00');
        $arBUnpaid = $this->createConfirmedSoWithPostedDo($ctx['sales'], $ctx['manager'], $ctx['customer'], $ctx['whB'], $ctx['product'], 3, '150000.00');
        $arBVoidable = $this->createConfirmedSoWithPostedDo($ctx['sales'], $ctx['manager'], $ctx['customer'], $ctx['whB'], $ctx['product'], 2, '150000.00');

        $invA = $arService->post($ctx['finance'], $arService->createDraft($ctx['finance'], [
            'sales_order_id' => $arA['so']->id,
            'invoice_date' => $yesterday,
            'due_date' => $yesterday,
            'delivery_order_ids' => [$arA['do']->id],
        ]));
        $invBDraft = $arService->createDraft($ctx['finance'], [
            'sales_order_id' => $arBDraft['so']->id,
            'invoice_date' => $today,
            'delivery_order_ids' => [$arBDraft['do']->id],
        ]);
        $invBUnpaid = $arService->post($ctx['finance'], $arService->createDraft($ctx['finance'], [
            'sales_order_id' => $arBUnpaid['so']->id,
            'invoice_date' => $yesterday,
            'due_date' => $yesterday,
            'delivery_order_ids' => [$arBUnpaid['do']->id],
        ]));
        $invBVoidable = $arService->post($ctx['finance'], $arService->createDraft($ctx['finance'], [
            'sales_order_id' => $arBVoidable['so']->id,
            'invoice_date' => $today,
            'delivery_order_ids' => [$arBVoidable['do']->id],
        ]));

        $rcpA = $arService->recordPayment($ctx['finance'], $invA, [
            'payment_date' => $today,
            'amount' => '200000.00',
            'payment_method' => PaymentMethod::BankTransfer->value,
        ]);
        $rcpB = $arService->recordPayment($ctx['finance'], $invBUnpaid, [
            'payment_date' => $today,
            'amount' => '100000.00',
            'payment_method' => PaymentMethod::BankTransfer->value,
        ]);

        // Index returns only WH-A invoice & WH-A KPIs (600k - 200k = 400k).
        $this->actingAs($ctx['scopedApArUser'])
            ->get(route('sales.sales-invoices.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('kpis.outstanding_ar', '400000.00')
                ->where('kpis.overdue_ar', '400000.00')
                ->where('kpis.overdue_count', 1)
                ->has('invoices.data', 1)
                ->where('invoices.data.0.id', $invA->id)
            );

        $this->actingAs($ctx['scopedApArUser'])
            ->get(route('sales.customer-payments.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('payments.data', 1)
                ->where('payments.data.0.id', $rcpA->id)
            );

        // WH-A show works; WH-B show & edit return 403.
        $this->actingAs($ctx['scopedApArUser'])
            ->get(route('sales.sales-invoices.show', $invA))
            ->assertOk();
        $this->actingAs($ctx['scopedApArUser'])
            ->get(route('sales.sales-invoices.show', $invBUnpaid))
            ->assertForbidden();
        $this->actingAs($ctx['scopedApArUser'])
            ->getJson(route('sales.sales-invoices.edit', $invBUnpaid))
            ->assertForbidden();
        $this->actingAs($ctx['scopedApArUser'])
            ->get(route('sales.sales-invoices.edit', $invBDraft))
            ->assertForbidden();

        // Empty warehouse assignment returns zero records.
        $this->assertSame(0, SalesInvoice::query()->visibleTo($ctx['noWarehouseUser'])->count());
        $this->assertSame(0, CustomerPayment::query()->visibleTo($ctx['noWarehouseUser'])->count());
        $this->assertFalse($invA->isVisibleTo($ctx['noWarehouseUser']));
        $this->assertFalse($rcpA->isVisibleTo($ctx['noWarehouseUser']));

        $initialInvoiceCount = SalesInvoice::query()->count();
        $initialPaymentCount = CustomerPayment::query()->count();

        // HTTP layer write blocks return 403 (not 422).
        $this->actingAs($ctx['scopedApArUser'])
            ->postJson(route('sales.sales-invoices.store'), [
                'sales_order_id' => $arBNew['so']->id,
                'invoice_date' => $today,
                'delivery_order_ids' => [$arBNew['do']->id],
            ])
            ->assertForbidden();

        $this->actingAs($ctx['scopedApArUser'])
            ->postJson(route('sales.sales-invoices.store'), [
                'sales_order_id' => 999999,
                'invoice_date' => $today,
                'delivery_order_ids' => [999999],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('sales_order_id');

        $this->actingAs($ctx['scopedApArUser'])
            ->putJson(route('sales.sales-invoices.update', $invBDraft), [
                'invoice_date' => $today,
                'delivery_order_ids' => [$arBDraft['do']->id],
            ])
            ->assertForbidden();

        $this->actingAs($ctx['scopedApArUser'])
            ->postJson(route('sales.sales-invoices.cancel', $invBDraft), [
                'cancellation_reason' => 'Unauthorized cancel',
            ])
            ->assertForbidden();

        $this->actingAs($ctx['scopedApArUser'])
            ->postJson(route('sales.sales-invoices.post', $invBDraft))
            ->assertForbidden();

        $this->actingAs($ctx['scopedApArUser'])
            ->postJson(route('sales.sales-invoices.void', $invBVoidable), [
                'void_reason' => '',
            ])
            ->assertForbidden();

        $this->actingAs($ctx['scopedApArUser'])
            ->postJson(route('sales.sales-invoices.void', $invBVoidable), [
                'void_reason' => 'Unauthorized void',
            ])
            ->assertForbidden();

        $this->actingAs($ctx['scopedApArUser'])
            ->postJson(route('sales.sales-invoices.payments.store', $invBUnpaid), [
                'payment_date' => $today,
                'amount' => '50000.00',
                'payment_method' => PaymentMethod::Cash->value,
            ])
            ->assertForbidden();

        $this->actingAs($ctx['scopedApArUser'])
            ->postJson(route('sales.customer-payments.void', $rcpB), [
                'void_reason' => '',
            ])
            ->assertForbidden();

        // Direct Service layer: all 7 methods enforce warehouse scope inside transaction.
        $this->assertThrowsForbidden(
            fn () => $arService->createDraft($ctx['scopedApArUser'], [
                'sales_order_id' => $arBNew['so']->id,
                'invoice_date' => $today,
                'delivery_order_ids' => [$arBNew['do']->id],
            ]),
            'SalesInvoiceService::createDraft',
        );
        $this->assertThrowsForbidden(
            fn () => $arService->updateDraft($ctx['scopedApArUser'], $invBDraft, [
                'invoice_date' => $today,
                'delivery_order_ids' => [$arBDraft['do']->id],
            ]),
            'SalesInvoiceService::updateDraft',
        );
        $this->assertThrowsForbidden(
            fn () => $arService->cancelDraft($ctx['scopedApArUser'], $invBDraft, 'Attempt'),
            'SalesInvoiceService::cancelDraft',
        );
        $this->assertThrowsForbidden(
            fn () => $arService->post($ctx['scopedApArUser'], $invBDraft),
            'SalesInvoiceService::post',
        );
        $this->assertThrowsForbidden(
            fn () => $arService->void($ctx['scopedApArUser'], $invBVoidable, 'Attempt'),
            'SalesInvoiceService::void',
        );
        $this->assertThrowsForbidden(
            fn () => $arService->recordPayment($ctx['scopedApArUser'], $invBUnpaid, [
                'payment_date' => $today,
                'amount' => '50000.00',
                'payment_method' => PaymentMethod::Cash->value,
            ]),
            'SalesInvoiceService::recordPayment',
        );
        $this->assertThrowsForbidden(
            fn () => $arService->voidPayment($ctx['scopedApArUser'], $rcpB, 'Attempt'),
            'SalesInvoiceService::voidPayment',
        );

        // Zero DB mutations occurred.
        $this->assertSame($initialInvoiceCount, SalesInvoice::query()->count());
        $this->assertSame($initialPaymentCount, CustomerPayment::query()->count());
        $this->assertSame(SalesInvoiceStatus::Draft, $invBDraft->fresh()->status);
        $this->assertSame(SalesInvoiceStatus::Unpaid, $invBVoidable->fresh()->status);
        $this->assertSame('100000.00', (string) $invBUnpaid->fresh()->paid_amount);
        $this->assertNull($rcpB->fresh()->voided_at);
    }

    public function test_create_endpoints_exclude_out_of_scope_orders_and_block_direct_query(): void
    {
        $ctx = $this->seedBaseContext();

        $apA = $this->createApprovedPoWithPostedGr($ctx['purchasing'], $ctx['manager'], $ctx['warehouse'], $ctx['supplier'], $ctx['whA'], $ctx['product'], 5);
        $apB = $this->createApprovedPoWithPostedGr($ctx['purchasing'], $ctx['manager'], $ctx['warehouse'], $ctx['supplier'], $ctx['whB'], $ctx['product'], 3);

        $arA = $this->createConfirmedSoWithPostedDo($ctx['sales'], $ctx['manager'], $ctx['customer'], $ctx['whA'], $ctx['product'], 4);
        $arB = $this->createConfirmedSoWithPostedDo($ctx['sales'], $ctx['manager'], $ctx['customer'], $ctx['whB'], $ctx['product'], 2);

        // All-warehouse Finance sees both WH-A and WH-B POs/SOs.
        $this->actingAs($ctx['finance'])
            ->get(route('procurement.supplier-invoices.create'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('purchaseOrders', 2)
            );
        $this->actingAs($ctx['finance'])
            ->get(route('sales.sales-invoices.create'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('salesOrders', 2)
            );

        // WH-A scoped user sees only WH-A PO/SO and gets 403 when targeting WH-B ID directly.
        $this->actingAs($ctx['scopedApArUser'])
            ->get(route('procurement.supplier-invoices.create'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('purchaseOrders', 1)
                ->where('purchaseOrders.0.id', $apA['po']->id)
            );
        $this->actingAs($ctx['scopedApArUser'])
            ->get(route('procurement.supplier-invoices.create', ['purchase_order_id' => $apB['po']->id]))
            ->assertForbidden();

        $this->actingAs($ctx['scopedApArUser'])
            ->get(route('sales.sales-invoices.create'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('salesOrders', 1)
                ->where('salesOrders.0.id', $arA['so']->id)
            );
        $this->actingAs($ctx['scopedApArUser'])
            ->get(route('sales.sales-invoices.create', ['sales_order_id' => $arB['so']->id]))
            ->assertForbidden();
    }

    public function test_cross_warehouse_duplicate_supplier_invoice_number_returns_generic_422(): void
    {
        $ctx = $this->seedBaseContext();
        $today = now()->toDateString();
        $apService = app(SupplierInvoiceService::class);

        $apA = $this->createApprovedPoWithPostedGr($ctx['purchasing'], $ctx['manager'], $ctx['warehouse'], $ctx['supplier'], $ctx['whA'], $ctx['product'], 5);
        $apB = $this->createApprovedPoWithPostedGr($ctx['purchasing'], $ctx['manager'], $ctx['warehouse'], $ctx['supplier'], $ctx['whB'], $ctx['product'], 3);

        $sinvB = $apService->post($ctx['finance'], $apService->createDraft($ctx['finance'], [
            'purchase_order_id' => $apB['po']->id,
            'supplier_invoice_number' => 'DUP-INV-999',
            'invoice_date' => $today,
            'goods_receipt_ids' => [$apB['gr']->id],
        ]));

        $response = $this->actingAs($ctx['scopedApArUser'])
            ->postJson(route('procurement.supplier-invoices.store'), [
                'purchase_order_id' => $apA['po']->id,
                'supplier_invoice_number' => 'dup-inv-999',
                'invoice_date' => $today,
                'goods_receipt_ids' => [$apA['gr']->id],
            ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('supplier_invoice_number');

        $expectedMessage = 'This supplier invoice number is already recorded for the selected supplier.';
        $actualErrors = $response->json('errors.supplier_invoice_number');
        $this->assertSame([$expectedMessage], $actualErrors);

        $payload = (string) $response->getContent();
        $this->assertStringNotContainsString($sinvB->invoice_number, $payload);
        $this->assertStringNotContainsString($apB['po']->po_number, $payload);
        $this->assertStringNotContainsString($ctx['whB']->code, $payload);
        $this->assertStringNotContainsString($ctx['whB']->name, $payload);
        $this->assertStringNotContainsString('DUP-INV-999', $payload);
        $this->assertStringNotContainsString('dup-inv-999', $payload);
    }

    public function test_in_scope_order_with_out_of_scope_gr_or_do_returns_403_without_leak(): void
    {
        $ctx = $this->seedBaseContext();
        $today = now()->toDateString();
        $apService = app(SupplierInvoiceService::class);
        $arService = app(SalesInvoiceService::class);

        $apA1 = $this->createApprovedPoWithPostedGr($ctx['purchasing'], $ctx['manager'], $ctx['warehouse'], $ctx['supplier'], $ctx['whA'], $ctx['product'], 5);
        $apA2 = $this->createApprovedPoWithPostedGr($ctx['purchasing'], $ctx['manager'], $ctx['warehouse'], $ctx['supplier'], $ctx['whA'], $ctx['product'], 2);
        $apADraftSource = $this->createApprovedPoWithPostedGr($ctx['purchasing'], $ctx['manager'], $ctx['warehouse'], $ctx['supplier'], $ctx['whA'], $ctx['product'], 2);
        $apB = $this->createApprovedPoWithPostedGr($ctx['purchasing'], $ctx['manager'], $ctx['warehouse'], $ctx['supplier'], $ctx['whB'], $ctx['product'], 3);

        $sinvADraft = $apService->createDraft($ctx['finance'], [
            'purchase_order_id' => $apADraftSource['po']->id,
            'supplier_invoice_number' => 'AP-A-DRAFT-CHILD',
            'invoice_date' => $today,
            'goods_receipt_ids' => [$apADraftSource['gr']->id],
        ]);

        $arA1 = $this->createConfirmedSoWithPostedDo($ctx['sales'], $ctx['manager'], $ctx['customer'], $ctx['whA'], $ctx['product'], 4);
        $arA2 = $this->createConfirmedSoWithPostedDo($ctx['sales'], $ctx['manager'], $ctx['customer'], $ctx['whA'], $ctx['product'], 2);
        $arADraftSource = $this->createConfirmedSoWithPostedDo($ctx['sales'], $ctx['manager'], $ctx['customer'], $ctx['whA'], $ctx['product'], 2);
        $arB = $this->createConfirmedSoWithPostedDo($ctx['sales'], $ctx['manager'], $ctx['customer'], $ctx['whB'], $ctx['product'], 3);

        $invADraft = $arService->createDraft($ctx['finance'], [
            'sales_order_id' => $arADraftSource['so']->id,
            'invoice_date' => $today,
            'delivery_order_ids' => [$arADraftSource['do']->id],
        ]);

        $initialApCount = SupplierInvoice::query()->count();
        $initialArCount = SalesInvoice::query()->count();

        // AP HTTP store/update with in-scope WH-A PO/draft + out-of-scope WH-B GR -> 403, no receipt_number leak.
        $apStoreResp = $this->actingAs($ctx['scopedApArUser'])
            ->postJson(route('procurement.supplier-invoices.store'), [
                'purchase_order_id' => $apA1['po']->id,
                'supplier_invoice_number' => 'AP-CROSS-GR',
                'invoice_date' => $today,
                'goods_receipt_ids' => [$apB['gr']->id],
            ])
            ->assertForbidden();
        $this->assertStringNotContainsString($apB['gr']->receipt_number, (string) $apStoreResp->getContent());

        // Mixed [missing, out-of-scope] still returns 403 (not 422).
        $this->actingAs($ctx['scopedApArUser'])
            ->postJson(route('procurement.supplier-invoices.store'), [
                'purchase_order_id' => $apA1['po']->id,
                'supplier_invoice_number' => 'AP-MIXED-GR',
                'invoice_date' => $today,
                'goods_receipt_ids' => [999999, $apB['gr']->id],
            ])
            ->assertForbidden();

        // Missing-only GR ID still returns 422.
        $this->actingAs($ctx['scopedApArUser'])
            ->postJson(route('procurement.supplier-invoices.store'), [
                'purchase_order_id' => $apA1['po']->id,
                'supplier_invoice_number' => 'AP-MISSING-GR',
                'invoice_date' => $today,
                'goods_receipt_ids' => [999999],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('goods_receipt_ids.0');

        $apUpdateResp = $this->actingAs($ctx['scopedApArUser'])
            ->putJson(route('procurement.supplier-invoices.update', $sinvADraft), [
                'supplier_invoice_number' => 'AP-A-DRAFT-TAMPER',
                'invoice_date' => $today,
                'goods_receipt_ids' => [$apB['gr']->id],
            ])
            ->assertForbidden();
        $this->assertStringNotContainsString($apB['gr']->receipt_number, (string) $apUpdateResp->getContent());

        // Same-warehouse cross-PO GR mismatch preserves specific 422.
        $apMismatchResp = $this->actingAs($ctx['scopedApArUser'])
            ->postJson(route('procurement.supplier-invoices.store'), [
                'purchase_order_id' => $apA1['po']->id,
                'supplier_invoice_number' => 'AP-SAME-WH-MISMATCH',
                'invoice_date' => $today,
                'goods_receipt_ids' => [$apA2['gr']->id],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('goods_receipt_ids');
        $this->assertStringContainsString($apA2['gr']->receipt_number, (string) $apMismatchResp->getContent());

        // AP direct Service createDraft/updateDraft with out-of-scope GR -> 403, no receipt_number leak.
        foreach ([
            ['createDraft', fn () => $apService->createDraft($ctx['scopedApArUser'], [
                'purchase_order_id' => $apA1['po']->id,
                'supplier_invoice_number' => 'AP-SVC-CROSS-GR',
                'invoice_date' => $today,
                'goods_receipt_ids' => [$apB['gr']->id],
            ])],
            ['updateDraft', fn () => $apService->updateDraft($ctx['scopedApArUser'], $sinvADraft, [
                'supplier_invoice_number' => 'AP-SVC-UPD-CROSS-GR',
                'invoice_date' => $today,
                'goods_receipt_ids' => [$apB['gr']->id],
            ])],
        ] as [$label, $call]) {
            try {
                $call();
                $this->fail("Expected 403 HttpException for SupplierInvoiceService::{$label}");
            } catch (HttpException $e) {
                $this->assertSame(403, $e->getStatusCode(), "SupplierInvoiceService::{$label}");
                $this->assertStringNotContainsString($apB['gr']->receipt_number, $e->getMessage());
            }
        }

        // AR HTTP store/update with in-scope WH-A SO/draft + out-of-scope WH-B DO -> 403, no delivery_number leak.
        $arStoreResp = $this->actingAs($ctx['scopedApArUser'])
            ->postJson(route('sales.sales-invoices.store'), [
                'sales_order_id' => $arA1['so']->id,
                'invoice_date' => $today,
                'delivery_order_ids' => [$arB['do']->id],
            ])
            ->assertForbidden();
        $this->assertStringNotContainsString($arB['do']->delivery_number, (string) $arStoreResp->getContent());

        $this->actingAs($ctx['scopedApArUser'])
            ->postJson(route('sales.sales-invoices.store'), [
                'sales_order_id' => $arA1['so']->id,
                'invoice_date' => $today,
                'delivery_order_ids' => [999999, $arB['do']->id],
            ])
            ->assertForbidden();

        $this->actingAs($ctx['scopedApArUser'])
            ->postJson(route('sales.sales-invoices.store'), [
                'sales_order_id' => $arA1['so']->id,
                'invoice_date' => $today,
                'delivery_order_ids' => [999999],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('delivery_order_ids.0');

        $arUpdateResp = $this->actingAs($ctx['scopedApArUser'])
            ->putJson(route('sales.sales-invoices.update', $invADraft), [
                'invoice_date' => $today,
                'delivery_order_ids' => [$arB['do']->id],
            ])
            ->assertForbidden();
        $this->assertStringNotContainsString($arB['do']->delivery_number, (string) $arUpdateResp->getContent());

        // Same-warehouse cross-SO DO mismatch preserves specific 422.
        $arMismatchResp = $this->actingAs($ctx['scopedApArUser'])
            ->postJson(route('sales.sales-invoices.store'), [
                'sales_order_id' => $arA1['so']->id,
                'invoice_date' => $today,
                'delivery_order_ids' => [$arA2['do']->id],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('delivery_order_ids');
        $this->assertStringContainsString($arA2['do']->delivery_number, (string) $arMismatchResp->getContent());

        // AR direct Service createDraft/updateDraft with out-of-scope DO -> 403, no delivery_number leak.
        foreach ([
            ['createDraft', fn () => $arService->createDraft($ctx['scopedApArUser'], [
                'sales_order_id' => $arA1['so']->id,
                'invoice_date' => $today,
                'delivery_order_ids' => [$arB['do']->id],
            ])],
            ['updateDraft', fn () => $arService->updateDraft($ctx['scopedApArUser'], $invADraft, [
                'invoice_date' => $today,
                'delivery_order_ids' => [$arB['do']->id],
            ])],
        ] as [$label, $call]) {
            try {
                $call();
                $this->fail("Expected 403 HttpException for SalesInvoiceService::{$label}");
            } catch (HttpException $e) {
                $this->assertSame(403, $e->getStatusCode(), "SalesInvoiceService::{$label}");
                $this->assertStringNotContainsString($arB['do']->delivery_number, $e->getMessage());
            }
        }

        // Zero DB mutations occurred.
        $this->assertSame($initialApCount, SupplierInvoice::query()->count());
        $this->assertSame($initialArCount, SalesInvoice::query()->count());
        $this->assertSame('AP-A-DRAFT-CHILD', $sinvADraft->fresh()->supplier_invoice_number);
        $this->assertEquals([$apADraftSource['gr']->id], $sinvADraft->fresh()->goodsReceipts()->pluck('goods_receipts.id')->all());
        $this->assertEquals([$arADraftSource['do']->id], $invADraft->fresh()->deliveryOrders()->pluck('delivery_orders.id')->all());
    }
}
