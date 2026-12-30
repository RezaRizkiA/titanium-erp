<?php

namespace Tests\Feature\Sales;

use App\Enums\DeliveryOrderStatus;
use App\Enums\SalesInvoiceStatus;
use App\Enums\SalesOrderStatus;
use App\Enums\StockMovementType;
use App\Enums\SystemRole;
use App\Models\Category;
use App\Models\Customer;
use App\Models\DeliveryOrder;
use App\Models\Product;
use App\Models\SalesInvoice;
use App\Models\SalesOrder;
use App\Models\Uom;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Inventory\StockLedgerEntryData;
use App\Services\Inventory\StockLedgerService;
use App\Services\Sales\CustomerCreditService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class SalesInvoiceWorkflowTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array{
     *     whJkt: Warehouse,
     *     whSby: Warehouse,
     *     creditCustomer: Customer,
     *     codCustomer: Customer,
     *     productA: Product,
     *     productB: Product,
     *     sales: User,
     *     manager: User,
     *     finance: User,
     *     warehouseJkt: User
     * }
     */
    private function seedInvoiceContext(): array
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $whJkt = Warehouse::factory()->create(['code' => 'WH-JKT-01', 'name' => 'Jakarta Central']);
        $whSby = Warehouse::factory()->create(['code' => 'WH-SBY-01', 'name' => 'Surabaya Hub']);

        $creditCustomer = Customer::factory()->withCredit(10000000.00, 30)->create([
            'code' => 'CUST-INV-01',
            'name' => 'PT Maju Bersama',
            'is_active' => true,
        ]);

        $codCustomer = Customer::factory()->cod()->create([
            'code' => 'CUST-COD-01',
            'name' => 'Toko Tunai Jaya',
            'is_active' => true,
        ]);

        $category = Category::factory()->create();
        $uom = Uom::factory()->create(['code' => 'PCS', 'name' => 'Pieces']);

        $productA = Product::factory()->create([
            'sku' => 'SKU-INV-A',
            'name' => 'Industrial Pump 3"',
            'category_id' => $category->id,
            'uom_id' => $uom->id,
            'purchase_price' => '100000.00',
            'selling_price' => '150000.00',
            'is_active' => true,
        ]);

        $productB = Product::factory()->create([
            'sku' => 'SKU-INV-B',
            'name' => 'Seal Bearing Kit',
            'category_id' => $category->id,
            'uom_id' => $uom->id,
            'purchase_price' => '50000.00',
            'selling_price' => '80000.00',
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

        $finance = User::factory()->create([
            'name' => 'Farid Finance',
            'is_active' => true,
            'has_all_warehouse_access' => true,
        ]);
        $finance->assignRole(SystemRole::Finance->value);

        $warehouseJkt = User::factory()->create([
            'name' => 'Budi WH JKT',
            'is_active' => true,
            'has_all_warehouse_access' => false,
        ]);
        $warehouseJkt->assignRole(SystemRole::Warehouse->value);
        $warehouseJkt->warehouses()->sync([$whJkt->id]);

        return compact(
            'whJkt',
            'whSby',
            'creditCustomer',
            'codCustomer',
            'productA',
            'productB',
            'sales',
            'manager',
            'finance',
            'warehouseJkt',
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
     * @param  list<array{product_id: int, ordered_qty: int, unit_price: string}>  $items
     */
    private function createConfirmedSo(
        User $sales,
        Customer $customer,
        Warehouse $warehouse,
        array $items,
        string $taxRate = '11.00',
        ?string $customerPoNumber = null,
    ): SalesOrder {
        $this->actingAs($sales)->post('/sales/sales-orders', [
            'customer_id' => $customer->id,
            'warehouse_id' => $warehouse->id,
            'customer_po_number' => $customerPoNumber,
            'order_date' => now()->toDateString(),
            'tax_rate' => $taxRate,
            'items' => $items,
        ])->assertRedirect();

        $so = SalesOrder::query()->latest('id')->firstOrFail();

        $this->actingAs($sales)
            ->post("/sales/sales-orders/{$so->id}/confirm")
            ->assertRedirect("/sales/sales-orders/{$so->id}");

        $so->refresh();
        $this->assertSame(SalesOrderStatus::Confirmed, $so->status);

        return $so;
    }

    /**
     * @param  list<array{sales_order_item_id: int, quantity: int}>  $items
     */
    private function createAndPostDo(User $actor, SalesOrder $so, array $items, ?string $deliveryDate = null): DeliveryOrder
    {
        $this->actingAs($actor)->post('/sales/delivery-orders', [
            'sales_order_id' => $so->id,
            'delivery_date' => $deliveryDate ?? now()->toDateString(),
            'recipient_name' => 'Receiving Dock',
            'items' => $items,
        ])->assertRedirect();

        $do = DeliveryOrder::query()->latest('id')->firstOrFail();

        $this->actingAs($actor)
            ->post("/sales/delivery-orders/{$do->id}/post")
            ->assertRedirect("/sales/delivery-orders/{$do->id}");

        $do->refresh();
        $this->assertSame(DeliveryOrderStatus::Posted, $do->status);

        return $do;
    }

    public function test_delivery_linked_invoicing_aggregates_items_cogs_and_transitions_closed_so_exposure_cleanly(): void
    {
        $ctx = $this->seedInvoiceContext();
        $this->seedOpeningStock($ctx['whJkt'], $ctx['productA'], 20, '100000.00', $ctx['manager']);
        $this->seedOpeningStock($ctx['whJkt'], $ctx['productB'], 10, '0.00', $ctx['manager']);

        $so = $this->createConfirmedSo(
            $ctx['sales'],
            $ctx['creditCustomer'],
            $ctx['whJkt'],
            [
                ['product_id' => $ctx['productA']->id, 'ordered_qty' => 10, 'unit_price' => '150000.00'],
                ['product_id' => $ctx['productB']->id, 'ordered_qty' => 5, 'unit_price' => '80000.00'],
            ],
            '11.00',
            'PO-CUST-INV-100',
        );

        $soItemA = $so->items()->where('product_id', $ctx['productA']->id)->firstOrFail();
        $soItemB = $so->items()->where('product_id', $ctx['productB']->id)->firstOrFail();

        // DO-1 ships 3 of productA (@100,000 COGS) and 2 of productB (@0.00 COGS)
        $do1 = $this->createAndPostDo($ctx['warehouseJkt'], $so, [
            ['sales_order_item_id' => $soItemA->id, 'quantity' => 3],
            ['sales_order_item_id' => $soItemB->id, 'quantity' => 2],
        ]);

        // DO-2 ships 2 more of productA (@100,000 COGS)
        $do2 = $this->createAndPostDo($ctx['warehouseJkt'], $so, [
            ['sales_order_item_id' => $soItemA->id, 'quantity' => 2],
        ]);

        // Close Short the SO so remaining unshipped qty is closed; DO-1 + DO-2 remain unbilled.
        $this->actingAs($ctx['sales'])
            ->post("/sales/sales-orders/{$so->id}/close", ['close_reason' => 'Customer stopped remaining qty'])
            ->assertRedirect("/sales/sales-orders/{$so->id}");

        $so->refresh();
        $this->assertSame(SalesOrderStatus::Closed, $so->status);

        // Mutate product catalog selling_price after SO confirm to verify invoice locks SO unit_price.
        $ctx['productA']->update(['selling_price' => '999999.00']);

        // Expected aggregation:
        // Item A: qty = 3 + 2 = 5, unit_price = 150000.00, line_total = 750000.00, cogs_total = 500000.00
        // Item B: qty = 2, unit_price = 80000.00, line_total = 160000.00, cogs_total = 0.00
        // Subtotal = 910000.00, Tax (11%) = 100100.00, Grand Total = 1010100.00, Total COGS = 500000.00
        $creditBeforeDraft = app(CustomerCreditService::class)->evaluate($ctx['creditCustomer']);
        $this->assertSame('1010100.00', $creditBeforeDraft['unbilled_closed_so']);
        $this->assertSame('0.00', $creditBeforeDraft['unpaid_ar']);

        // Finance creates Draft Sales Invoice linking [DO-1, DO-2] (even for a closed SO)
        $invoiceDate = now()->toDateString();
        $this->actingAs($ctx['finance'])
            ->post('/sales/sales-invoices', [
                'sales_order_id' => $so->id,
                'invoice_date' => $invoiceDate,
                'due_date' => null,
                'delivery_order_ids' => [$do1->id, $do2->id],
                'notes' => 'Combined billing for DO-1 and DO-2',
            ])
            ->assertRedirect();

        $invoice = SalesInvoice::query()->latest('id')->firstOrFail();
        $this->assertMatchesRegularExpression('/^INV-\d{8}-\d{4}$/', $invoice->invoice_number);
        $this->assertSame(SalesInvoiceStatus::Draft, $invoice->status);
        $this->assertSame(now()->addDays(30)->toDateString(), $invoice->due_date->toDateString());
        $this->assertSame('910000.00', (string) $invoice->subtotal);
        $this->assertSame('100100.00', (string) $invoice->tax_amount);
        $this->assertSame('1010100.00', (string) $invoice->grand_total);
        $this->assertSame('500000.00', (string) $invoice->total_cogs);
        $this->assertSame('0.00', (string) $invoice->paid_amount);

        // Exactly 1 aggregated row per sales_order_item_id
        $items = $invoice->items()->get()->keyBy('sales_order_item_id');
        $this->assertCount(2, $items);
        $this->assertSame(5, (int) $items[$soItemA->id]->quantity);
        $this->assertSame('150000.00', (string) $items[$soItemA->id]->unit_price);
        $this->assertSame('750000.00', (string) $items[$soItemA->id]->line_total);
        $this->assertSame('500000.00', (string) $items[$soItemA->id]->cogs_total);
        $this->assertSame(2, (int) $items[$soItemB->id]->quantity);
        $this->assertSame('80000.00', (string) $items[$soItemB->id]->unit_price);
        $this->assertSame('160000.00', (string) $items[$soItemB->id]->line_total);
        $this->assertSame('0.00', (string) $items[$soItemB->id]->cogs_total);

        // While Draft, unbilled_closed_so STILL includes DO-1 + DO-2 gross value and unpaid_ar is 0.00
        $creditWhileDraft = app(CustomerCreditService::class)->evaluate($ctx['creditCustomer']);
        $this->assertSame('1010100.00', $creditWhileDraft['unbilled_closed_so']);
        $this->assertSame('0.00', $creditWhileDraft['unpaid_ar']);
        $this->assertSame('1010100.00', $creditWhileDraft['current_exposure']);

        // Update Draft: deselect DO-2 then re-select [DO-1, DO-2] (must not trip UNIQUE (sales_invoice_id, delivery_order_id))
        $this->actingAs($ctx['finance'])
            ->put("/sales/sales-invoices/{$invoice->id}", [
                'invoice_date' => $invoiceDate,
                'due_date' => now()->addDays(15)->toDateString(),
                'delivery_order_ids' => [$do1->id],
                'notes' => 'Temporarily DO-1 only',
            ])
            ->assertRedirect("/sales/sales-invoices/{$invoice->id}");

        $invoice->refresh();
        // DO-1 only: 3*150k + 2*80k = 610k, tax = 67.1k, grand = 677.1k, cogs = 300k
        $this->assertSame('610000.00', (string) $invoice->subtotal);
        $this->assertSame('300000.00', (string) $invoice->total_cogs);

        $this->actingAs($ctx['finance'])
            ->put("/sales/sales-invoices/{$invoice->id}", [
                'invoice_date' => $invoiceDate,
                'due_date' => now()->addDays(20)->toDateString(),
                'delivery_order_ids' => [$do1->id, $do2->id],
                'notes' => 'Re-linked DO-1 and DO-2',
            ])
            ->assertRedirect("/sales/sales-invoices/{$invoice->id}");

        $invoice->refresh();
        $this->assertSame('1010100.00', (string) $invoice->grand_total);
        $this->assertSame('500000.00', (string) $invoice->total_cogs);

        // Spec §5.2 #5: Deactivating customer & products post-SO-confirm must NOT block posting the Sales Invoice
        $ctx['creditCustomer']->update(['is_active' => false]);
        $ctx['productA']->update(['is_active' => false]);
        $ctx['productB']->update(['is_active' => false]);

        $this->actingAs($ctx['finance'])
            ->post("/sales/sales-invoices/{$invoice->id}/post")
            ->assertRedirect("/sales/sales-invoices/{$invoice->id}");

        $invoice->refresh();
        $this->assertSame(SalesInvoiceStatus::Unpaid, $invoice->status);
        $this->assertSame($ctx['finance']->id, $invoice->posted_by);
        $this->assertNotNull($invoice->posted_at);

        // Upon Post: unbilled_closed_so drops to '0.00' and unpaid_ar increases by exact grand_total (zero double-counting!)
        $creditAfterPost = app(CustomerCreditService::class)->evaluate($ctx['creditCustomer']);
        $this->assertSame('0.00', $creditAfterPost['unbilled_closed_so']);
        $this->assertSame('1010100.00', $creditAfterPost['unpaid_ar']);
        $this->assertSame(1, $creditAfterPost['active_unpaid_invoices_count']);
        $this->assertSame('1010100.00', $creditAfterPost['current_exposure']);

        // Active SO deduction check: partial invoice on active SO subtracts posted invoice grand_total from unbilled_active_so
        $ctx['creditCustomer']->update(['is_active' => true]);
        $ctx['productA']->update(['is_active' => true]);

        $activeSo = $this->createConfirmedSo(
            $ctx['sales'],
            $ctx['creditCustomer'],
            $ctx['whJkt'],
            [
                ['product_id' => $ctx['productA']->id, 'ordered_qty' => 4, 'unit_price' => '150000.00'],
            ],
            '11.00',
        );
        // activeSo grand_total = 600000 + 66000 = 666000.00
        $activeSoItem = $activeSo->items()->firstOrFail();
        $activeDo = $this->createAndPostDo($ctx['warehouseJkt'], $activeSo, [
            ['sales_order_item_id' => $activeSoItem->id, 'quantity' => 1],
        ]);
        // activeDo invoice = 150000 + 16500 = 166500.00
        $this->actingAs($ctx['finance'])
            ->post('/sales/sales-invoices', [
                'sales_order_id' => $activeSo->id,
                'invoice_date' => $invoiceDate,
                'delivery_order_ids' => [$activeDo->id],
            ])
            ->assertRedirect();

        $activeInv = SalesInvoice::query()->latest('id')->firstOrFail();
        $this->actingAs($ctx['finance'])
            ->post("/sales/sales-invoices/{$activeInv->id}/post")
            ->assertRedirect("/sales/sales-invoices/{$activeInv->id}");

        $creditWithActiveSo = app(CustomerCreditService::class)->evaluate($ctx['creditCustomer']);
        $this->assertSame('499500.00', $creditWithActiveSo['unbilled_active_so']);
        $this->assertSame('1176600.00', $creditWithActiveSo['unpaid_ar']);
        $this->assertSame('1676100.00', $creditWithActiveSo['current_exposure']);

        // Sales Order Show page displays linked sales_invoices and credit summary fields
        $this->actingAs($ctx['sales'])
            ->get("/sales/sales-orders/{$so->id}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('salesOrder.sales_invoices', 1)
                ->where('salesOrder.sales_invoices.0.id', $invoice->id)
                ->where('salesOrder.sales_invoices.0.invoice_number', $invoice->invoice_number)
                ->where('salesOrder.has_unbilled_posted_dos', false)
                ->where('creditSummary.unbilled_closed_so', '0.00')
                ->where('creditSummary.overdue_ar', '0.00'));

        // Forensic AuditLogger entries exist for SalesInvoice
        $events = Activity::query()
            ->where('log_name', 'SalesInvoice')
            ->where('subject_id', $invoice->id)
            ->pluck('event')
            ->all();
        $this->assertContains('created', $events);
        $this->assertContains('updated', $events);
        $this->assertContains('posted', $events);
    }

    public function test_cod_due_date_lock_unpaid_cod_credit_block_and_dynamic_overdue_boundary(): void
    {
        $ctx = $this->seedInvoiceContext();
        $this->seedOpeningStock($ctx['whJkt'], $ctx['productA'], 20, '100000.00', $ctx['manager']);

        $codSo = $this->createConfirmedSo(
            $ctx['sales'],
            $ctx['codCustomer'],
            $ctx['whJkt'],
            [
                ['product_id' => $ctx['productA']->id, 'ordered_qty' => 2, 'unit_price' => '150000.00'],
            ],
            '11.00',
        );
        $codSoItem = $codSo->items()->firstOrFail();
        $codDo = $this->createAndPostDo($ctx['warehouseJkt'], $codSo, [
            ['sales_order_item_id' => $codSoItem->id, 'quantity' => 2],
        ]);

        $today = now()->toDateString();
        $tomorrow = now()->addDay()->toDateString();
        $yesterday = now()->subDay()->toDateString();

        // COD customer: creating Draft with due_date > invoice_date fails 422
        $this->actingAs($ctx['finance'])
            ->postJson('/sales/sales-invoices', [
                'sales_order_id' => $codSo->id,
                'invoice_date' => $today,
                'due_date' => $tomorrow,
                'delivery_order_ids' => [$codDo->id],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['due_date']);

        // COD customer: due_date === invoice_date === today succeeds
        $this->actingAs($ctx['finance'])
            ->post('/sales/sales-invoices', [
                'sales_order_id' => $codSo->id,
                'invoice_date' => $today,
                'due_date' => $today,
                'delivery_order_ids' => [$codDo->id],
            ])
            ->assertRedirect();

        $codInvoice = SalesInvoice::query()->latest('id')->firstOrFail();
        $this->assertSame($today, $codInvoice->due_date->toDateString());

        // COD customer: updating Draft with due_date > invoice_date fails 422
        $this->actingAs($ctx['finance'])
            ->putJson("/sales/sales-invoices/{$codInvoice->id}", [
                'invoice_date' => $today,
                'due_date' => $tomorrow,
                'delivery_order_ids' => [$codDo->id],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['due_date']);

        // Post COD invoice: due today => NOT overdue
        $this->actingAs($ctx['finance'])
            ->post("/sales/sales-invoices/{$codInvoice->id}/post")
            ->assertRedirect("/sales/sales-invoices/{$codInvoice->id}");

        $codInvoice->refresh();
        $this->assertSame(SalesInvoiceStatus::Unpaid, $codInvoice->status);
        $this->assertFalse($codInvoice->is_overdue);
        $this->assertSame('333000.00', $codInvoice->balance_due);

        // While that COD invoice is Unpaid, confirming a new SO for COD customer escalates with ['cod_unpaid_balance']
        $this->actingAs($ctx['sales'])->post('/sales/sales-orders', [
            'customer_id' => $ctx['codCustomer']->id,
            'warehouse_id' => $ctx['whJkt']->id,
            'order_date' => $today,
            'tax_rate' => '11.00',
            'items' => [
                ['product_id' => $ctx['productA']->id, 'ordered_qty' => 1, 'unit_price' => '150000.00'],
            ],
        ])->assertRedirect();

        $secondCodSo = SalesOrder::query()->latest('id')->firstOrFail();
        $this->actingAs($ctx['sales'])
            ->post("/sales/sales-orders/{$secondCodSo->id}/confirm")
            ->assertRedirect("/sales/sales-orders/{$secondCodSo->id}");

        $secondCodSo->refresh();
        $this->assertSame(SalesOrderStatus::PendingCreditApproval, $secondCodSo->status);
        $this->assertSame(['cod_unpaid_balance'], $secondCodSo->credit_check_triggers);

        // Create a Credit customer invoice due YESTERDAY => IS overdue
        $creditSo = $this->createConfirmedSo(
            $ctx['sales'],
            $ctx['creditCustomer'],
            $ctx['whJkt'],
            [
                ['product_id' => $ctx['productA']->id, 'ordered_qty' => 2, 'unit_price' => '150000.00'],
            ],
            '11.00',
        );
        $creditSoItem = $creditSo->items()->firstOrFail();
        $creditDo = $this->createAndPostDo($ctx['warehouseJkt'], $creditSo, [
            ['sales_order_item_id' => $creditSoItem->id, 'quantity' => 2],
        ]);

        $this->actingAs($ctx['finance'])
            ->post('/sales/sales-invoices', [
                'sales_order_id' => $creditSo->id,
                'invoice_date' => now()->subDays(5)->toDateString(),
                'due_date' => $yesterday,
                'delivery_order_ids' => [$creditDo->id],
            ])
            ->assertRedirect();

        $overdueInvoice = SalesInvoice::query()->latest('id')->firstOrFail();
        $this->actingAs($ctx['finance'])
            ->post("/sales/sales-invoices/{$overdueInvoice->id}/post")
            ->assertRedirect("/sales/sales-invoices/{$overdueInvoice->id}");

        $overdueInvoice->refresh();
        $this->assertTrue($overdueInvoice->is_overdue);

        // CustomerCreditService counts ONLY the overdue invoice in overdue_ar / overdue_invoices_count
        $creditEval = app(CustomerCreditService::class)->evaluate($ctx['creditCustomer']);
        $this->assertSame(1, $creditEval['overdue_invoices_count']);
        $this->assertSame('333000.00', $creditEval['overdue_ar']);
        $this->assertContains('has_overdue_invoices', $creditEval['triggers']);

        // ?status=overdue returns ONLY the invoice with due_date == yesterday (NOT the COD invoice due today)
        $this->actingAs($ctx['finance'])
            ->get('/sales/sales-invoices?status=overdue')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('sales/sales-invoices/Index')
                ->where('kpis.outstanding_ar', '666000.00')
                ->where('kpis.overdue_ar', '333000.00')
                ->where('kpis.overdue_count', 1)
                ->has('invoices.data', 1)
                ->where('invoices.data.0.id', $overdueInvoice->id)
                ->where('invoices.data.0.is_overdue', true));
    }

    public function test_do_claim_lock_pivot_history_preservation_cancel_posted_do_guard_and_margin_anti_leak(): void
    {
        $ctx = $this->seedInvoiceContext();
        $this->seedOpeningStock($ctx['whJkt'], $ctx['productA'], 20, '120000.00', $ctx['manager']);
        $this->seedOpeningStock($ctx['whSby'], $ctx['productA'], 20, '100000.00', $ctx['manager']);

        // WH-JKT SO (sell @ 100000 below COGS 120000 so Finance sees negative gross profit & margin)
        $jktSo = $this->createConfirmedSo(
            $ctx['sales'],
            $ctx['creditCustomer'],
            $ctx['whJkt'],
            [
                ['product_id' => $ctx['productA']->id, 'ordered_qty' => 5, 'unit_price' => '100000.00'],
            ],
            '11.00',
        );
        $jktItem = $jktSo->items()->firstOrFail();
        $jktDo = $this->createAndPostDo($ctx['warehouseJkt'], $jktSo, [
            ['sales_order_item_id' => $jktItem->id, 'quantity' => 2],
        ]);
        $jktUnbilledDo = $this->createAndPostDo($ctx['warehouseJkt'], $jktSo, [
            ['sales_order_item_id' => $jktItem->id, 'quantity' => 1],
        ]);

        // WH-SBY SO & Invoice (to verify company-wide AR visibility regardless of warehouse scope)
        $sbySo = $this->createConfirmedSo(
            $ctx['sales'],
            $ctx['creditCustomer'],
            $ctx['whSby'],
            [
                ['product_id' => $ctx['productA']->id, 'ordered_qty' => 2, 'unit_price' => '150000.00'],
            ],
            '11.00',
        );
        $sbyItem = $sbySo->items()->firstOrFail();
        $sbyDo = $this->createAndPostDo($ctx['manager'], $sbySo, [
            ['sales_order_item_id' => $sbyItem->id, 'quantity' => 2],
        ]);

        $this->actingAs($ctx['finance'])
            ->post('/sales/sales-invoices', [
                'sales_order_id' => $sbySo->id,
                'invoice_date' => now()->toDateString(),
                'delivery_order_ids' => [$sbyDo->id],
            ])
            ->assertRedirect();
        $sbyInv = SalesInvoice::query()->latest('id')->firstOrFail();
        $this->actingAs($ctx['finance'])
            ->post("/sales/sales-invoices/{$sbyInv->id}/post")
            ->assertRedirect("/sales/sales-invoices/{$sbyInv->id}");

        // First Draft claims jktDo
        $this->actingAs($ctx['finance'])
            ->post('/sales/sales-invoices', [
                'sales_order_id' => $jktSo->id,
                'invoice_date' => now()->toDateString(),
                'delivery_order_ids' => [$jktDo->id],
            ])
            ->assertRedirect();
        $firstDraft = SalesInvoice::query()->latest('id')->firstOrFail();

        // Second Draft claiming same jktDo fails 422
        $this->actingAs($ctx['finance'])
            ->postJson('/sales/sales-invoices', [
                'sales_order_id' => $jktSo->id,
                'invoice_date' => now()->toDateString(),
                'delivery_order_ids' => [$jktDo->id],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['delivery_order_ids']);

        // Partial unique index enforces claim uniqueness at PostgreSQL level too
        $caughtUniqueViolation = false;
        try {
            DB::transaction(static function () use ($sbyInv, $jktDo): void {
                DB::table('sales_invoice_delivery_orders')->insert([
                    'sales_invoice_id' => $sbyInv->id,
                    'delivery_order_id' => $jktDo->id,
                    'is_active_claim' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            });
        } catch (QueryException $e) {
            $caughtUniqueViolation = str_contains($e->getMessage(), 'sales_invoice_delivery_orders_active_do_unique');
        }
        $this->assertTrue($caughtUniqueViolation, 'Expected sales_invoice_delivery_orders_active_do_unique violation.');

        $this->assertDatabaseHas('sales_invoice_delivery_orders', [
            'sales_invoice_id' => $firstDraft->id,
            'delivery_order_id' => $jktDo->id,
            'is_active_claim' => true,
        ]);
    }

    public function test_pivot_release_void_guards_db_constraints_billing_status_and_validation(): void
    {
        $ctx = $this->seedInvoiceContext();
        $this->seedOpeningStock($ctx['whJkt'], $ctx['productA'], 20, '120000.00', $ctx['manager']);
        $this->seedOpeningStock($ctx['whSby'], $ctx['productA'], 20, '100000.00', $ctx['manager']);

        $jktSo = $this->createConfirmedSo(
            $ctx['sales'],
            $ctx['creditCustomer'],
            $ctx['whJkt'],
            [
                ['product_id' => $ctx['productA']->id, 'ordered_qty' => 5, 'unit_price' => '100000.00'],
            ],
            '11.00',
        );
        $jktItem = $jktSo->items()->firstOrFail();
        $jktDo = $this->createAndPostDo($ctx['warehouseJkt'], $jktSo, [
            ['sales_order_item_id' => $jktItem->id, 'quantity' => 2],
        ]);
        $jktUnbilledDo = $this->createAndPostDo($ctx['warehouseJkt'], $jktSo, [
            ['sales_order_item_id' => $jktItem->id, 'quantity' => 1],
        ]);

        // WH-SBY invoice posted for company-wide AR KPI check
        $sbySo = $this->createConfirmedSo(
            $ctx['sales'],
            $ctx['creditCustomer'],
            $ctx['whSby'],
            [
                ['product_id' => $ctx['productA']->id, 'ordered_qty' => 2, 'unit_price' => '150000.00'],
            ],
            '11.00',
        );
        $sbyItem = $sbySo->items()->firstOrFail();
        $sbyDo = $this->createAndPostDo($ctx['manager'], $sbySo, [
            ['sales_order_item_id' => $sbyItem->id, 'quantity' => 2],
        ]);

        $this->actingAs($ctx['finance'])
            ->post('/sales/sales-invoices', [
                'sales_order_id' => $sbySo->id,
                'invoice_date' => now()->toDateString(),
                'delivery_order_ids' => [$sbyDo->id],
            ])
            ->assertRedirect();
        $sbyInv = SalesInvoice::query()->latest('id')->firstOrFail();
        $this->actingAs($ctx['finance'])
            ->post("/sales/sales-invoices/{$sbyInv->id}/post")
            ->assertRedirect("/sales/sales-invoices/{$sbyInv->id}");

        // Claim jktDo in firstDraft
        $this->actingAs($ctx['finance'])
            ->post('/sales/sales-invoices', [
                'sales_order_id' => $jktSo->id,
                'invoice_date' => now()->toDateString(),
                'delivery_order_ids' => [$jktDo->id],
            ])
            ->assertRedirect();
        $firstDraft = SalesInvoice::query()->latest('id')->firstOrFail();

        // PostgreSQL CHECK constraints spot check (due_date < invoice_date, paid_amount > grand_total, total_cogs < 0)
        foreach ([
            ['due_date' => now()->subDay()->toDateString()],
            ['paid_amount' => '99999999.00'],
            ['total_cogs' => '-1.00'],
        ] as $invalidUpdate) {
            $failed = false;
            try {
                DB::transaction(static function () use ($firstDraft, $invalidUpdate): void {
                    DB::table('sales_invoices')->where('id', $firstDraft->id)->update($invalidUpdate);
                });
            } catch (QueryException) {
                $failed = true;
            }
            $this->assertTrue($failed, 'Expected CHECK constraint failure for '.json_encode($invalidUpdate));
        }

        // Manager cancel-posted on DO claimed by Draft fails 422
        $this->actingAs($ctx['manager'])
            ->postJson("/sales/delivery-orders/{$jktDo->id}/cancel-posted", [
                'cancellation_reason' => 'Trying while claimed by draft invoice',
            ])
            ->assertUnprocessable();

        // Delivery Orders Index billing_status filter & active invoice link
        $this->actingAs($ctx['manager'])
            ->get('/sales/delivery-orders?billing_status=billed')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('deliveryOrders.data', 2)
                ->where('filters.billing_status', 'billed'));

        $this->actingAs($ctx['manager'])
            ->get('/sales/delivery-orders?billing_status=unbilled')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('deliveryOrders.data', 1)
                ->where('deliveryOrders.data.0.id', $jktUnbilledDo->id)
                ->where('deliveryOrders.data.0.billing_status', 'unbilled'));

        $this->actingAs($ctx['manager'])
            ->get("/sales/delivery-orders/{$jktDo->id}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('deliveryOrder.active_invoice.id', $firstDraft->id)
                ->where('deliveryOrder.active_invoice.invoice_number', $firstDraft->invoice_number));

        // Cancel Draft preserves pivot row with is_active_claim = false and frees jktDo
        $this->actingAs($ctx['finance'])
            ->post("/sales/sales-invoices/{$firstDraft->id}/cancel", ['cancellation_reason' => 'Re-issuing invoice'])
            ->assertRedirect("/sales/sales-invoices/{$firstDraft->id}");

        $this->assertDatabaseHas('sales_invoice_delivery_orders', [
            'sales_invoice_id' => $firstDraft->id,
            'delivery_order_id' => $jktDo->id,
            'is_active_claim' => false,
        ]);

        // Re-claim jktDo in a new invoice and Post
        $this->actingAs($ctx['finance'])
            ->post('/sales/sales-invoices', [
                'sales_order_id' => $jktSo->id,
                'invoice_date' => now()->toDateString(),
                'delivery_order_ids' => [$jktDo->id],
            ])
            ->assertRedirect();
        $secondInvoice = SalesInvoice::query()->latest('id')->firstOrFail();

        // Sales user cannot post or void (403)
        $this->actingAs($ctx['sales'])
            ->post("/sales/sales-invoices/{$secondInvoice->id}/post")
            ->assertForbidden();

        $this->actingAs($ctx['finance'])
            ->post("/sales/sales-invoices/{$secondInvoice->id}/post")
            ->assertRedirect("/sales/sales-invoices/{$secondInvoice->id}");

        // Sales user cannot void (403)
        $this->actingAs($ctx['sales'])
            ->post("/sales/sales-invoices/{$secondInvoice->id}/void", ['void_reason' => 'Unauthorized'])
            ->assertForbidden();

        // Manager cancel-posted on DO claimed by Unpaid invoice fails 422
        $this->actingAs($ctx['manager'])
            ->postJson("/sales/delivery-orders/{$jktDo->id}/cancel-posted", [
                'cancellation_reason' => 'Trying while claimed by unpaid invoice',
            ])
            ->assertUnprocessable();

        // Margin anti-leak: Sales user receives null for COGS/profit/margin fields
        // jktDo invoice: subtotal = 200000.00, total_cogs = 240000.00, gross_profit = -40000.00, gross_margin_percent = -20.00
        $this->actingAs($ctx['sales'])
            ->get("/sales/sales-invoices/{$secondInvoice->id}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('sales/sales-invoices/Show')
                ->where('canViewMargin', false)
                ->where('invoice.total_cogs', null)
                ->where('invoice.gross_profit', null)
                ->where('invoice.gross_margin_percent', null)
                ->where('invoice.items.0.cogs_total', null));

        // Finance user receives exact calculated negative margin values
        $this->actingAs($ctx['finance'])
            ->get("/sales/sales-invoices/{$secondInvoice->id}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('sales/sales-invoices/Show')
                ->where('canViewMargin', true)
                ->where('invoice.subtotal', '200000.00')
                ->where('invoice.total_cogs', '240000.00')
                ->where('invoice.gross_profit', '-40000.00')
                ->where('invoice.gross_margin_percent', '-20.00')
                ->where('invoice.items.0.cogs_total', '240000.00'));

        // All-warehouse Finance retains company-wide AR KPIs: sbyInv (333000.00) + secondInvoice (222000.00) = 555000.00
        $this->actingAs($ctx['finance'])
            ->get('/sales/sales-invoices')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('kpis.outstanding_ar', '555000.00')
                ->where('invoices.total', 3));

        // Warehouse-scoped Finance (WH-JKT-01 only) sees only WH-JKT-01 AR KPIs & invoices (firstDraft + secondInvoice).
        $scopedFinance = User::factory()->create([
            'is_active' => true,
            'has_all_warehouse_access' => false,
        ]);
        $scopedFinance->assignRole(SystemRole::Finance->value);
        $scopedFinance->warehouses()->sync([$ctx['whJkt']->id]);

        $this->actingAs($scopedFinance)
            ->get('/sales/sales-invoices')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('kpis.outstanding_ar', '222000.00')
                ->where('invoices.total', 2));

        // Void without void_reason fails 422
        $this->actingAs($ctx['finance'])
            ->postJson("/sales/sales-invoices/{$secondInvoice->id}/void", ['void_reason' => '   '])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['void_reason']);

        // Void with paid_amount > 0 fails 422
        DB::table('sales_invoices')->where('id', $secondInvoice->id)->update(['paid_amount' => '100.00']);
        $this->actingAs($ctx['finance'])
            ->postJson("/sales/sales-invoices/{$secondInvoice->id}/void", ['void_reason' => 'Paid invoice test'])
            ->assertUnprocessable();
        DB::table('sales_invoices')->where('id', $secondInvoice->id)->update(['paid_amount' => '0.00']);

        // Void unpaid invoice with paid_amount = 0 succeeds and preserves pivot history with is_active_claim = false
        $this->actingAs($ctx['finance'])
            ->post("/sales/sales-invoices/{$secondInvoice->id}/void", ['void_reason' => 'Incorrect billing selection'])
            ->assertRedirect("/sales/sales-invoices/{$secondInvoice->id}");

        $secondInvoice->refresh();
        $this->assertSame(SalesInvoiceStatus::Void, $secondInvoice->status);
        $this->assertDatabaseHas('sales_invoice_delivery_orders', [
            'sales_invoice_id' => $secondInvoice->id,
            'delivery_order_id' => $jktDo->id,
            'is_active_claim' => false,
        ]);

        // After void, DO is freed so cancel-posted now succeeds
        $this->actingAs($ctx['manager'])
            ->post("/sales/delivery-orders/{$jktDo->id}/cancel-posted", [
                'cancellation_reason' => 'Released after invoice void',
            ])
            ->assertRedirect("/sales/delivery-orders/{$jktDo->id}");
        $this->assertSame(DeliveryOrderStatus::Cancelled, $jktDo->fresh()->status);

        // Invalid date_from and inverted date range return 422
        foreach (['0000-01-01', '2026-02-31', 'not-a-date'] as $badDate) {
            $this->actingAs($ctx['finance'])
                ->getJson('/sales/sales-invoices?date_from='.urlencode($badDate))
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['date_from']);
        }
        $this->actingAs($ctx['finance'])
            ->getJson('/sales/sales-invoices?date_from=2026-12-29&date_to=2026-12-20')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['date_to']);

        // No DELETE endpoint
        $deleteResp = $this->actingAs($ctx['finance'])->delete("/sales/sales-invoices/{$secondInvoice->id}");
        $this->assertContains($deleteResp->getStatusCode(), [404, 405]);
    }
}
