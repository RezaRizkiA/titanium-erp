<?php

namespace Tests\Feature\Procurement;

use App\Enums\GoodsReceiptStatus;
use App\Enums\PurchaseOrderStatus;
use App\Enums\SupplierInvoiceStatus;
use App\Enums\SystemPermission;
use App\Enums\SystemRole;
use App\Models\Category;
use App\Models\GoodsReceipt;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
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

class SupplierInvoiceWorkflowTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array{
     *     whJkt: Warehouse,
     *     whSby: Warehouse,
     *     supplier1: Supplier,
     *     supplier2: Supplier,
     *     productA: Product,
     *     productB: Product,
     *     purchasing: User,
     *     manager: User,
     *     warehouse: User,
     *     finance: User,
     *     scopedApViewer: User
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
            'payment_terms_days' => 0,
            'is_active' => true,
        ]);

        $category = Category::factory()->create();
        $uom = Uom::factory()->create(['code' => 'PCS', 'name' => 'Pieces']);

        $productA = Product::factory()->create([
            'sku' => 'SKU-SINV-A',
            'name' => 'H-Beam Steel',
            'category_id' => $category->id,
            'uom_id' => $uom->id,
            'purchase_price' => '100000.00',
            'is_active' => true,
        ]);

        $productB = Product::factory()->create([
            'sku' => 'SKU-SINV-B',
            'name' => 'Anchor Bolt Set',
            'category_id' => $category->id,
            'uom_id' => $uom->id,
            'purchase_price' => '200000.00',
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

        $finance = User::factory()->create([
            'name' => 'Sari Finance',
            'is_active' => true,
            'has_all_warehouse_access' => true,
        ]);
        $finance->assignRole(SystemRole::Finance->value);

        $scopedApRole = Role::create(['name' => 'Scoped AP Viewer', 'guard_name' => 'web', 'is_system' => false]);
        $scopedApRole->syncPermissions([
            SystemPermission::SupplierInvoicesView->value,
        ]);

        $scopedApViewer = User::factory()->create([
            'name' => 'Dina Scoped AP',
            'is_active' => true,
            'has_all_warehouse_access' => false,
        ]);
        $scopedApViewer->assignRole($scopedApRole);
        $scopedApViewer->warehouses()->sync([$whJkt->id]);

        return compact(
            'whJkt',
            'whSby',
            'supplier1',
            'supplier2',
            'productA',
            'productB',
            'purchasing',
            'manager',
            'warehouse',
            'finance',
            'scopedApViewer',
        );
    }

    /**
     * @param  list<array{product_id: int, ordered_qty: int, unit_price: string}>  $items
     */
    private function createApprovedPo(
        User $purchasing,
        User $manager,
        Supplier $supplier,
        Warehouse $warehouse,
        array $items,
        string $taxRate = '11.00',
        ?string $orderDate = null,
    ): PurchaseOrder {
        $poService = app(PurchaseOrderService::class);

        $po = $poService->createDraft($purchasing, [
            'supplier_id' => $supplier->id,
            'warehouse_id' => $warehouse->id,
            'order_date' => $orderDate ?? now()->toDateString(),
            'expected_delivery_date' => null,
            'tax_rate' => $taxRate,
            'notes' => 'Test PO',
            'items' => $items,
        ]);

        $po = $poService->submit($purchasing, $po);

        return $poService->approve($manager, $po)->load('items');
    }

    /**
     * @param  list<array{purchase_order_item_id: int, quantity: int}>  $items
     */
    private function createPostedGr(
        User $actor,
        PurchaseOrder $po,
        array $items,
        ?string $receivedDate = null,
        ?string $deliveryNote = null,
    ): GoodsReceipt {
        $grService = app(GoodsReceiptService::class);

        $gr = $grService->createDraft($actor, [
            'purchase_order_id' => $po->id,
            'received_date' => $receivedDate ?? now()->toDateString(),
            'supplier_delivery_note' => $deliveryNote,
            'notes' => null,
            'items' => $items,
        ]);

        return $grService->post($actor, $gr)->load('items');
    }

    public function test_strict_3_way_matching_aggregates_multiple_grs_locks_po_price_and_allows_closed_po_grs(): void
    {
        $ctx = $this->seedContext();

        $po = $this->createApprovedPo(
            $ctx['purchasing'],
            $ctx['manager'],
            $ctx['supplier1'],
            $ctx['whJkt'],
            [
                ['product_id' => $ctx['productA']->id, 'ordered_qty' => 10, 'unit_price' => '100000.00'],
                ['product_id' => $ctx['productB']->id, 'ordered_qty' => 5, 'unit_price' => '200000.00'],
            ],
            '11.00',
            '2026-12-01',
        );

        $poItemA = $po->items->firstWhere('product_id', $ctx['productA']->id);
        $poItemB = $po->items->firstWhere('product_id', $ctx['productB']->id);

        $gr1 = $this->createPostedGr($ctx['warehouse'], $po, [
            ['purchase_order_item_id' => $poItemA->id, 'quantity' => 4],
            ['purchase_order_item_id' => $poItemB->id, 'quantity' => 2],
        ], '2026-12-02', 'SJ-001');

        $gr2 = $this->createPostedGr($ctx['warehouse'], $po, [
            ['purchase_order_item_id' => $poItemA->id, 'quantity' => 3],
        ], '2026-12-03', 'SJ-002');

        $po = app(PurchaseOrderService::class)->closeShort($ctx['manager'], $po, 'Supplier out of stock for balance.');
        $this->assertSame(PurchaseOrderStatus::Closed, $po->status);

        // Mutate supplier payment_terms_days after PO creation to verify invoice default due_date uses the PO snapshot (30 days, not 90).
        $ctx['supplier1']->update(['payment_terms_days' => 90]);
        $this->assertSame(30, (int) $po->fresh()->payment_terms_days);

        // Finance creates Draft Supplier Invoice linking [GR-1, GR-2] on closed PO with client price/total spoofing.
        $response = $this->actingAs($ctx['finance'])->post(route('procurement.supplier-invoices.store'), [
            'purchase_order_id' => $po->id,
            'supplier_invoice_number' => '  FP-2026-0001  ',
            'invoice_date' => '2026-12-10',
            'due_date' => '',
            'goods_receipt_ids' => [$gr1->id, $gr2->id],
            'notes' => 'Matched two deliveries on closed short PO.',
            'unit_price' => '1.00',
            'subtotal' => '1.00',
            'tax_amount' => '0.00',
            'grand_total' => '1.00',
            'tax_rate' => '0.00',
        ]);

        $invoice = SupplierInvoice::query()->firstOrFail();
        $response->assertRedirect(route('procurement.supplier-invoices.show', $invoice));

        $this->assertSame('FP-2026-0001', $invoice->supplier_invoice_number);
        $this->assertMatchesRegularExpression('/^SINV-\d{8}-\d{4}$/', $invoice->invoice_number);
        $this->assertSame(SupplierInvoiceStatus::Draft, $invoice->status);
        $this->assertSame('2026-12-10', $invoice->invoice_date->toDateString());
        $this->assertSame('2027-01-09', $invoice->due_date->toDateString()); // +30 days from PO payment_terms_days snapshot
        $this->assertSame('11.00', (string) $invoice->tax_rate);
        $this->assertSame('1100000.00', (string) $invoice->subtotal);
        $this->assertSame('121000.00', (string) $invoice->tax_amount);
        $this->assertSame('1221000.00', (string) $invoice->grand_total);
        $this->assertSame('0.00', (string) $invoice->paid_amount);

        // Exactly 2 aggregated rows by purchase_order_item_id.
        $items = $invoice->items()->orderBy('purchase_order_item_id')->get();
        $this->assertCount(2, $items);

        $lineA = $items->firstWhere('purchase_order_item_id', $poItemA->id);
        $lineB = $items->firstWhere('purchase_order_item_id', $poItemB->id);

        $this->assertSame(7, $lineA->quantity);
        $this->assertSame('100000.00', (string) $lineA->unit_price);
        $this->assertSame('700000.00', (string) $lineA->line_total);

        $this->assertSame(2, $lineB->quantity);
        $this->assertSame('200000.00', (string) $lineB->unit_price);
        $this->assertSame('400000.00', (string) $lineB->line_total);

        // due_date < invoice_date fails 422.
        $this->actingAs($ctx['finance'])
            ->from(route('procurement.supplier-invoices.edit', $invoice))
            ->put(route('procurement.supplier-invoices.update', $invoice), [
                'supplier_invoice_number' => 'FP-2026-0001',
                'invoice_date' => '2026-12-10',
                'due_date' => '2026-12-09',
                'goods_receipt_ids' => [$gr1->id, $gr2->id],
                'notes' => 'Invalid due date.',
            ])
            ->assertSessionHasErrors('due_date');

        // Custom due_date >= invoice_date succeeds while Draft.
        $this->actingAs($ctx['finance'])
            ->put(route('procurement.supplier-invoices.update', $invoice), [
                'supplier_invoice_number' => 'FP-2026-0001',
                'invoice_date' => '2026-12-10',
                'due_date' => '2026-12-25',
                'goods_receipt_ids' => [$gr1->id, $gr2->id],
                'notes' => 'Custom due date approved.',
            ])
            ->assertRedirect(route('procurement.supplier-invoices.show', $invoice));

        $invoice->refresh();
        $this->assertSame('2026-12-25', $invoice->due_date->toDateString());

        // Post -> unpaid.
        $this->actingAs($ctx['finance'])
            ->post(route('procurement.supplier-invoices.post', $invoice))
            ->assertRedirect(route('procurement.supplier-invoices.show', $invoice));

        $invoice->refresh();
        $this->assertSame(SupplierInvoiceStatus::Unpaid, $invoice->status);
        $this->assertSame($ctx['finance']->id, $invoice->posted_by);
        $this->assertNotNull($invoice->posted_at);

        // Audit logs recorded for created, updated, posted with forensic metadata.
        $events = Activity::query()
            ->where('log_name', 'SupplierInvoice')
            ->where('subject_id', $invoice->id)
            ->orderBy('id')
            ->get();

        $this->assertSame(['created', 'updated', 'posted'], $events->pluck('event')->all());
        $createdProps = $events->first()->properties->toArray();
        $this->assertSame($invoice->invoice_number, $createdProps['invoice_number']);
        $this->assertSame('FP-2026-0001', $createdProps['supplier_invoice_number']);
        $this->assertSame($po->po_number, $createdProps['po_number']);
        $this->assertSame([$gr1->receipt_number, $gr2->receipt_number], $createdProps['linked_gr_numbers']);
        $this->assertSame('1221000.00', $createdProps['grand_total']);

        // Confirm no DELETE route exists.
        $deleteResponse = $this->actingAs($ctx['finance'])->delete("/procurement/supplier-invoices/{$invoice->id}");
        $this->assertTrue(in_array($deleteResponse->status(), [404, 405], true));
    }

    public function test_gr_claim_lock_pivot_history_preservation_and_cancel_posted_gr_guard(): void
    {
        $ctx = $this->seedContext();

        $po = $this->createApprovedPo(
            $ctx['purchasing'],
            $ctx['manager'],
            $ctx['supplier1'],
            $ctx['whJkt'],
            [
                ['product_id' => $ctx['productA']->id, 'ordered_qty' => 10, 'unit_price' => '100000.00'],
            ],
        );
        $poItemA = $po->items->first();

        $gr1 = $this->createPostedGr($ctx['warehouse'], $po, [
            ['purchase_order_item_id' => $poItemA->id, 'quantity' => 5],
        ], '2026-12-02', 'SJ-LOCK-1');

        $gr2 = $this->createPostedGr($ctx['warehouse'], $po, [
            ['purchase_order_item_id' => $poItemA->id, 'quantity' => 5],
        ], '2026-12-03', 'SJ-LOCK-2');

        // Draft Invoice 1 claims GR-1.
        $this->actingAs($ctx['finance'])
            ->post(route('procurement.supplier-invoices.store'), [
                'purchase_order_id' => $po->id,
                'supplier_invoice_number' => 'LOCK-001',
                'invoice_date' => '2026-12-05',
                'goods_receipt_ids' => [$gr1->id],
            ])
            ->assertRedirect();

        $invoice1 = SupplierInvoice::query()->where('supplier_invoice_number', 'LOCK-001')->firstOrFail();
        $this->assertTrue($gr1->fresh()->hasActiveInvoiceClaim());
        $this->assertFalse($gr2->fresh()->hasActiveInvoiceClaim());

        $this->assertDatabaseHas('supplier_invoice_goods_receipts', [
            'supplier_invoice_id' => $invoice1->id,
            'goods_receipt_id' => $gr1->id,
            'is_active_claim' => true,
        ]);

        // Draft Invoice 2 attempting to claim GR-1 fails 422.
        $this->actingAs($ctx['finance'])
            ->postJson(route('procurement.supplier-invoices.store'), [
                'purchase_order_id' => $po->id,
                'supplier_invoice_number' => 'LOCK-002',
                'invoice_date' => '2026-12-06',
                'goods_receipt_ids' => [$gr1->id],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('goods_receipt_ids');

        // Direct DB partial unique index also rejects a second active claim for GR-1.
        $manualInvoiceId = DB::table('supplier_invoices')->insertGetId([
            'invoice_number' => 'SINV-TEST-MANUAL',
            'supplier_invoice_number' => 'MANUAL-001',
            'purchase_order_id' => $po->id,
            'supplier_id' => $ctx['supplier1']->id,
            'invoice_date' => '2026-12-06',
            'due_date' => '2027-01-05',
            'tax_rate' => '11.00',
            'subtotal' => '100000.00',
            'tax_amount' => '11000.00',
            'grand_total' => '111000.00',
            'paid_amount' => '0.00',
            'status' => 'draft',
            'created_by' => $ctx['finance']->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $partialIndexFailed = false;
        try {
            DB::transaction(static fn () => DB::table('supplier_invoice_goods_receipts')->insert([
                'supplier_invoice_id' => $manualInvoiceId,
                'goods_receipt_id' => $gr1->id,
                'is_active_claim' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]));
        } catch (QueryException $e) {
            $partialIndexFailed = str_contains($e->getMessage(), 'supplier_invoice_goods_receipts_active_gr_unique')
                || $e->getCode() === '23505';
        }
        $this->assertTrue($partialIndexFailed, 'Partial unique index must block duplicate active GR claim.');
        DB::table('supplier_invoices')->where('id', $manualInvoiceId)->delete();

        // Manager POST /goods-receipts/{gr1}/cancel-posted fails 422 while GR-1 has active claim.
        $this->actingAs($ctx['manager'])
            ->postJson(route('procurement.goods-receipts.cancel-posted', $gr1), [
                'cancellation_reason' => 'Trying to cancel claimed GR.',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('status');

        $this->assertSame(GoodsReceiptStatus::Posted, $gr1->fresh()->status);

        // Cancel Draft Invoice 1 -> pivot row RETAINED with is_active_claim=false.
        $this->actingAs($ctx['finance'])
            ->post(route('procurement.supplier-invoices.cancel', $invoice1), [
                'cancellation_reason' => 'Wrong invoice number.',
            ])
            ->assertRedirect(route('procurement.supplier-invoices.show', $invoice1));

        $this->assertSame(SupplierInvoiceStatus::Cancelled, $invoice1->fresh()->status);
        $this->assertFalse($gr1->fresh()->hasActiveInvoiceClaim());
        $this->assertDatabaseHas('supplier_invoice_goods_receipts', [
            'supplier_invoice_id' => $invoice1->id,
            'goods_receipt_id' => $gr1->id,
            'is_active_claim' => false,
        ]);
        $this->assertTrue(
            Activity::query()
                ->where('log_name', 'SupplierInvoice')
                ->where('subject_id', $invoice1->id)
                ->where('event', 'cancelled_draft')
                ->exists(),
        );

        // Invoice 2 can now claim GR-1 and be posted.
        $this->actingAs($ctx['finance'])
            ->post(route('procurement.supplier-invoices.store'), [
                'purchase_order_id' => $po->id,
                'supplier_invoice_number' => 'LOCK-002',
                'invoice_date' => '2026-12-06',
                'goods_receipt_ids' => [$gr1->id],
            ])
            ->assertRedirect();

        $invoice2 = SupplierInvoice::query()->where('supplier_invoice_number', 'LOCK-002')->firstOrFail();

        $this->actingAs($ctx['finance'])
            ->post(route('procurement.supplier-invoices.post', $invoice2))
            ->assertRedirect();

        $this->assertSame(SupplierInvoiceStatus::Unpaid, $invoice2->fresh()->status);

        // Void Unpaid requires mandatory void_reason.
        $this->actingAs($ctx['finance'])
            ->postJson(route('procurement.supplier-invoices.void', $invoice2), [
                'void_reason' => '   ',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('void_reason');

        // Void Unpaid Invoice 2 -> pivot row RETAINED with is_active_claim=false, GR-1 released again.
        $this->actingAs($ctx['finance'])
            ->post(route('procurement.supplier-invoices.void', $invoice2), [
                'void_reason' => 'Supplier issued revised tax invoice.',
            ])
            ->assertRedirect(route('procurement.supplier-invoices.show', $invoice2));

        $this->assertSame(SupplierInvoiceStatus::Void, $invoice2->fresh()->status);
        $this->assertFalse($gr1->fresh()->hasActiveInvoiceClaim());
        $this->assertDatabaseHas('supplier_invoice_goods_receipts', [
            'supplier_invoice_id' => $invoice2->id,
            'goods_receipt_id' => $gr1->id,
            'is_active_claim' => false,
        ]);
        $this->assertTrue(
            Activity::query()
                ->where('log_name', 'SupplierInvoice')
                ->where('subject_id', $invoice2->id)
                ->where('event', 'voided')
                ->exists(),
        );

        // Now Manager can cancel-posted GR-1 cleanly.
        $this->actingAs($ctx['manager'])
            ->post(route('procurement.goods-receipts.cancel-posted', $gr1), [
                'cancellation_reason' => 'Released after invoice voided.',
            ])
            ->assertRedirect(route('procurement.goods-receipts.show', $gr1));

        $this->assertSame(GoodsReceiptStatus::Cancelled, $gr1->fresh()->status);
    }

    public function test_case_insensitive_supplier_invoice_number_uniqueness_and_company_wide_ap_kpis(): void
    {
        $ctx = $this->seedContext();
        $today = now()->toDateString();
        $yesterday = now()->subDay()->toDateString();
        $fiveDaysAgo = now()->subDays(5)->toDateString();

        // PO-1 on WH-JKT-01 for SUP-001.
        $po1 = $this->createApprovedPo(
            $ctx['purchasing'],
            $ctx['manager'],
            $ctx['supplier1'],
            $ctx['whJkt'],
            [['product_id' => $ctx['productA']->id, 'ordered_qty' => 10, 'unit_price' => '100000.00']],
            '0.00',
            $fiveDaysAgo,
        );
        $gr1 = $this->createPostedGr($ctx['warehouse'], $po1, [
            ['purchase_order_item_id' => $po1->items->first()->id, 'quantity' => 5],
        ], $fiveDaysAgo);
        $gr1b = $this->createPostedGr($ctx['warehouse'], $po1, [
            ['purchase_order_item_id' => $po1->items->first()->id, 'quantity' => 5],
        ], $fiveDaysAgo);

        // PO-2 on WH-SBY-01 (different warehouse!) for SUP-002 (0-day COD).
        $po2 = $this->createApprovedPo(
            $ctx['purchasing'],
            $ctx['manager'],
            $ctx['supplier2'],
            $ctx['whSby'],
            [['product_id' => $ctx['productB']->id, 'ordered_qty' => 2, 'unit_price' => '200000.00']],
            '0.00',
            $today,
        );
        $gr2 = $this->createPostedGr($ctx['warehouse'], $po2, [
            ['purchase_order_item_id' => $po2->items->first()->id, 'quantity' => 2],
        ], $today);

        $service = app(SupplierInvoiceService::class);

        // Active invoice for SUP-001 with 'INV/001' due yesterday -> OVERDUE (500,000.00).
        $inv1 = $service->createDraft($ctx['finance'], [
            'purchase_order_id' => $po1->id,
            'supplier_invoice_number' => 'INV/001',
            'invoice_date' => $fiveDaysAgo,
            'due_date' => $yesterday,
            'goods_receipt_ids' => [$gr1->id],
        ]);
        $inv1 = $service->post($ctx['finance'], $inv1);
        $this->assertTrue($inv1->fresh()->is_overdue);

        // Duplicate 'inv/001' for SUP-001 fails 422.
        $this->actingAs($ctx['finance'])
            ->postJson(route('procurement.supplier-invoices.store'), [
                'purchase_order_id' => $po1->id,
                'supplier_invoice_number' => 'inv/001',
                'invoice_date' => $today,
                'goods_receipt_ids' => [$gr1b->id],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('supplier_invoice_number');

        // Same 'INV/001' for SUP-002 IS ALLOWED. 0-day COD due today is NOT overdue.
        $inv2 = $service->createDraft($ctx['finance'], [
            'purchase_order_id' => $po2->id,
            'supplier_invoice_number' => 'INV/001',
            'invoice_date' => $today,
            'due_date' => null,
            'goods_receipt_ids' => [$gr2->id],
        ]);
        $inv2 = $service->post($ctx['finance'], $inv2);
        $this->assertSame($today, $inv2->due_date->toDateString());
        $this->assertFalse($inv2->fresh()->is_overdue);

        // All-warehouse Finance retains company-wide AP KPIs & invoices across warehouses.
        $this->actingAs($ctx['finance'])
            ->get(route('procurement.supplier-invoices.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('procurement/supplier-invoices/Index')
                ->where('kpis.outstanding_ap', '900000.00')
                ->where('kpis.overdue_ap', '500000.00')
                ->where('kpis.overdue_count', 1)
                ->has('invoices.data', 2)
            );

        // Warehouse-scoped user WITH supplier-invoices.view sees only WH-JKT-01 invoices & KPIs.
        $this->actingAs($ctx['scopedApViewer'])
            ->get(route('procurement.supplier-invoices.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('procurement/supplier-invoices/Index')
                ->where('kpis.outstanding_ap', '500000.00')
                ->where('kpis.overdue_ap', '500000.00')
                ->where('kpis.overdue_count', 1)
                ->has('invoices.data', 1)
                ->where('invoices.data.0.id', $inv1->id)
            );

        // status=overdue filter returns only inv1 (excludes 0-day COD inv2 due today).
        $this->actingAs($ctx['finance'])
            ->get(route('procurement.supplier-invoices.index', ['status' => 'overdue']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('invoices.data', 1)
                ->where('invoices.data.0.id', $inv1->id)
                ->where('invoices.data.0.is_overdue', true)
            );

        // KPIs follow supplier_id filter for all-warehouse Finance; scoped user cannot see WH-SBY supplier2 invoice.
        $this->actingAs($ctx['finance'])
            ->get(route('procurement.supplier-invoices.index', ['supplier_id' => $ctx['supplier2']->id]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('kpis.outstanding_ap', '400000.00')
                ->where('kpis.overdue_ap', '0.00')
                ->where('kpis.overdue_count', 0)
                ->has('invoices.data', 1)
            );

        $this->actingAs($ctx['scopedApViewer'])
            ->get(route('procurement.supplier-invoices.index', ['supplier_id' => $ctx['supplier2']->id]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('kpis.outstanding_ap', '0.00')
                ->where('kpis.overdue_ap', '0.00')
                ->where('kpis.overdue_count', 0)
                ->has('invoices.data', 0)
            );

        // Malformed supplier_id does not 500.
        $this->actingAs($ctx['scopedApViewer'])
            ->get(route('procurement.supplier-invoices.index', ['supplier_id' => 'not-an-id']))
            ->assertOk();

        // Malformed dates return 422.
        foreach (['0000-01-01', '2026-02-31', 'not-a-date'] as $badDate) {
            $this->actingAs($ctx['scopedApViewer'])
                ->getJson(route('procurement.supplier-invoices.index', ['date_from' => $badDate]))
                ->assertStatus(422)
                ->assertJsonValidationErrors('date_from');
        }

        $this->actingAs($ctx['scopedApViewer'])
            ->getJson(route('procurement.supplier-invoices.index', [
                'date_from' => '2026-12-20',
                'date_to' => '2026-12-10',
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('date_to');

        // After Void Unpaid inv1, 'inv/001' succeeds for SUP-001 even after supplier & product deactivation!
        $service->void($ctx['finance'], $inv1, 'Re-issuing invoice.');
        $ctx['supplier1']->update(['is_active' => false]);
        $ctx['productA']->update(['is_active' => false]);

        $inv1Reissued = $service->createDraft($ctx['finance'], [
            'purchase_order_id' => $po1->id,
            'supplier_invoice_number' => 'inv/001',
            'invoice_date' => $today,
            'due_date' => null,
            'goods_receipt_ids' => [$gr1->id],
        ]);
        $inv1Reissued = $service->post($ctx['finance'], $inv1Reissued);

        $this->assertSame(SupplierInvoiceStatus::Unpaid, $inv1Reissued->status);
        $this->assertSame('inv/001', $inv1Reissued->supplier_invoice_number);
    }

    public function test_database_constraints_and_partial_unique_index_on_supplier_invoice_number(): void
    {
        $ctx = $this->seedContext();
        $po = $this->createApprovedPo(
            $ctx['purchasing'],
            $ctx['manager'],
            $ctx['supplier1'],
            $ctx['whJkt'],
            [['product_id' => $ctx['productA']->id, 'ordered_qty' => 5, 'unit_price' => '100000.00']],
        );
        $poItem = $po->items->first();

        $base = [
            'invoice_number' => 'SINV-CHK-1',
            'supplier_invoice_number' => 'CHK/001',
            'purchase_order_id' => $po->id,
            'supplier_id' => $ctx['supplier1']->id,
            'invoice_date' => '2026-12-10',
            'due_date' => '2026-12-20',
            'tax_rate' => '11.00',
            'subtotal' => '100000.00',
            'tax_amount' => '11000.00',
            'grand_total' => '111000.00',
            'paid_amount' => '0.00',
            'status' => 'draft',
            'created_by' => $ctx['finance']->id,
            'created_at' => now(),
            'updated_at' => now(),
        ];

        // 1. due_date < invoice_date
        $this->expectQueryException(fn () => DB::table('supplier_invoices')->insert([
            ...$base,
            'due_date' => '2026-12-09',
        ]));

        // 2. grand_total != subtotal + tax_amount
        $this->expectQueryException(fn () => DB::table('supplier_invoices')->insert([
            ...$base,
            'grand_total' => '120000.00',
        ]));

        // 3. paid_amount > grand_total
        $this->expectQueryException(fn () => DB::table('supplier_invoices')->insert([
            ...$base,
            'paid_amount' => '200000.00',
        ]));

        $validId = DB::table('supplier_invoices')->insertGetId($base);

        // 4. Case-insensitive active partial unique index
        $this->expectQueryException(fn () => DB::table('supplier_invoices')->insert([
            ...$base,
            'invoice_number' => 'SINV-CHK-2',
            'supplier_invoice_number' => 'chk/001',
        ]));

        // 5. Item CHECK constraints
        $this->expectQueryException(fn () => DB::table('supplier_invoice_items')->insert([
            'supplier_invoice_id' => $validId,
            'purchase_order_item_id' => $poItem->id,
            'product_id' => $ctx['productA']->id,
            'quantity' => 0,
            'unit_price' => '100000.00',
            'line_total' => '100000.00',
            'created_at' => now(),
            'updated_at' => now(),
        ]));

        $this->expectQueryException(fn () => DB::table('supplier_invoice_items')->insert([
            'supplier_invoice_id' => $validId,
            'purchase_order_item_id' => $poItem->id,
            'product_id' => $ctx['productA']->id,
            'quantity' => 1,
            'unit_price' => '0.00',
            'line_total' => '100000.00',
            'created_at' => now(),
            'updated_at' => now(),
        ]));
    }

    public function test_void_rejects_paid_or_non_unpaid_invoices_and_cross_links_work_on_po_and_gr(): void
    {
        $ctx = $this->seedContext();
        $po = $this->createApprovedPo(
            $ctx['purchasing'],
            $ctx['manager'],
            $ctx['supplier1'],
            $ctx['whJkt'],
            [['product_id' => $ctx['productA']->id, 'ordered_qty' => 10, 'unit_price' => '100000.00']],
        );
        $poItem = $po->items->first();

        $gr1 = $this->createPostedGr($ctx['warehouse'], $po, [
            ['purchase_order_item_id' => $poItem->id, 'quantity' => 4],
        ]);
        $gr2 = $this->createPostedGr($ctx['warehouse'], $po, [
            ['purchase_order_item_id' => $poItem->id, 'quantity' => 4],
        ]);

        $inv = app(SupplierInvoiceService::class)->createDraft($ctx['finance'], [
            'purchase_order_id' => $po->id,
            'supplier_invoice_number' => 'LINK-001',
            'invoice_date' => now()->toDateString(),
            'goods_receipt_ids' => [$gr1->id],
        ]);

        // Void on Draft fails 422.
        $this->actingAs($ctx['finance'])
            ->postJson(route('procurement.supplier-invoices.void', $inv), [
                'void_reason' => 'Cannot void draft.',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('status');

        $inv = app(SupplierInvoiceService::class)->post($ctx['finance'], $inv);

        // Simulate partial payment in DB (Task 6 implements payment workflow).
        DB::table('supplier_invoices')->where('id', $inv->id)->update([
            'paid_amount' => '10000.00',
            'status' => SupplierInvoiceStatus::PartiallyPaid->value,
        ]);

        $this->actingAs($ctx['finance'])
            ->postJson(route('procurement.supplier-invoices.void', $inv), [
                'void_reason' => 'Has payment.',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('status');

        // Also reject void if status=unpaid but paid_amount > 0.
        DB::table('supplier_invoices')->where('id', $inv->id)->update([
            'paid_amount' => '10000.00',
            'status' => SupplierInvoiceStatus::Unpaid->value,
        ]);

        $this->actingAs($ctx['finance'])
            ->postJson(route('procurement.supplier-invoices.void', $inv), [
                'void_reason' => 'Has residual paid amount.',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('status');

        // PO Show displays linked supplier invoices and has_unbilled_posted_gr=true (gr2 unbilled).
        $this->actingAs($ctx['finance'])
            ->get(route('procurement.purchase-orders.show', $po))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('purchaseOrder.has_unbilled_posted_gr', true)
                ->has('purchaseOrder.supplier_invoices', 1)
                ->where('purchaseOrder.supplier_invoices.0.invoice_number', $inv->invoice_number)
            );

        // GR Index billing_status filter separates billed (gr1) and unbilled (gr2).
        $this->actingAs($ctx['finance'])
            ->get(route('procurement.goods-receipts.index', ['billing_status' => 'billed']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('goodsReceipts.data', 1)
                ->where('goodsReceipts.data.0.id', $gr1->id)
                ->where('goodsReceipts.data.0.active_supplier_invoice.invoice_number', $inv->invoice_number)
            );

        $this->actingAs($ctx['finance'])
            ->get(route('procurement.goods-receipts.index', ['billing_status' => 'unbilled']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('goodsReceipts.data', 1)
                ->where('goodsReceipts.data.0.id', $gr2->id)
                ->where('goodsReceipts.data.0.active_supplier_invoice', null)
            );

        // GR Show displays active supplier invoice reference.
        $this->actingAs($ctx['finance'])
            ->get(route('procurement.goods-receipts.show', $gr1))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('goodsReceipt.active_supplier_invoice.invoice_number', $inv->invoice_number)
            );
    }

    public function test_permissions_and_cross_po_or_non_posted_gr_guards(): void
    {
        $ctx = $this->seedContext();
        $po1 = $this->createApprovedPo(
            $ctx['purchasing'],
            $ctx['manager'],
            $ctx['supplier1'],
            $ctx['whJkt'],
            [['product_id' => $ctx['productA']->id, 'ordered_qty' => 5, 'unit_price' => '100000.00']],
        );
        $po2 = $this->createApprovedPo(
            $ctx['purchasing'],
            $ctx['manager'],
            $ctx['supplier1'],
            $ctx['whJkt'],
            [['product_id' => $ctx['productA']->id, 'ordered_qty' => 5, 'unit_price' => '100000.00']],
        );

        $draftGr = app(GoodsReceiptService::class)->createDraft($ctx['warehouse'], [
            'purchase_order_id' => $po1->id,
            'received_date' => now()->toDateString(),
            'supplier_delivery_note' => null,
            'notes' => null,
            'items' => [['purchase_order_item_id' => $po1->items->first()->id, 'quantity' => 2]],
        ]);
        $grPo2 = $this->createPostedGr($ctx['warehouse'], $po2, [
            ['purchase_order_item_id' => $po2->items->first()->id, 'quantity' => 2],
        ]);

        // Warehouse role lacks supplier-invoices.view -> 403.
        $this->actingAs($ctx['warehouse'])
            ->get(route('procurement.supplier-invoices.index'))
            ->assertForbidden();

        // Draft GR rejected 422.
        $this->actingAs($ctx['finance'])
            ->postJson(route('procurement.supplier-invoices.store'), [
                'purchase_order_id' => $po1->id,
                'supplier_invoice_number' => 'BAD-GR-1',
                'invoice_date' => now()->toDateString(),
                'goods_receipt_ids' => [$draftGr->id],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('goods_receipt_ids');

        // GR from different PO rejected 422 without taking FOR UPDATE lock on goods_receipts (prevents lock-order inversion).
        $grLockQueries = [];
        DB::listen(function ($query) use (&$grLockQueries): void {
            $sql = strtolower($query->sql);
            if (str_contains($sql, 'from "goods_receipts"') && str_contains($sql, 'for update')) {
                $grLockQueries[] = $query->sql;
            }
        });

        $this->actingAs($ctx['finance'])
            ->postJson(route('procurement.supplier-invoices.store'), [
                'purchase_order_id' => $po1->id,
                'supplier_invoice_number' => 'BAD-GR-2',
                'invoice_date' => now()->toDateString(),
                'goods_receipt_ids' => [$grPo2->id],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('goods_receipt_ids');

        $this->assertSame([], $grLockQueries, 'Cross-PO GR must be rejected before acquiring FOR UPDATE lock on goods_receipts.');

        // Also assert updateDraft rejects cross-PO GR without locking foreign goods_receipts rows.
        $grPo1 = $this->createPostedGr($ctx['warehouse'], $po1, [
            ['purchase_order_item_id' => $po1->items->first()->id, 'quantity' => 3],
        ]);
        $draftInv = app(SupplierInvoiceService::class)->createDraft($ctx['finance'], [
            'purchase_order_id' => $po1->id,
            'supplier_invoice_number' => 'SAFE-DRAFT-1',
            'invoice_date' => now()->toDateString(),
            'goods_receipt_ids' => [$grPo1->id],
        ]);

        $grLockQueries = [];
        $this->actingAs($ctx['finance'])
            ->putJson(route('procurement.supplier-invoices.update', $draftInv), [
                'supplier_invoice_number' => 'SAFE-DRAFT-1',
                'invoice_date' => now()->toDateString(),
                'due_date' => now()->addDays(30)->toDateString(),
                'goods_receipt_ids' => [$grPo2->id],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('goods_receipt_ids');

        $this->assertSame([], $grLockQueries, 'Cross-PO GR on updateDraft must be rejected before acquiring FOR UPDATE lock on goods_receipts.');
    }

    public function test_edit_draft_gr_sync_releases_previous_gr_cancel_draft_allows_number_reuse_and_inertia_pages_render(): void
    {
        $ctx = $this->seedContext();
        $today = now()->toDateString();

        $po = $this->createApprovedPo(
            $ctx['purchasing'],
            $ctx['manager'],
            $ctx['supplier1'],
            $ctx['whJkt'],
            [['product_id' => $ctx['productA']->id, 'ordered_qty' => 10, 'unit_price' => '100000.00']],
            '11.00',
            $today,
        );
        $poItem = $po->items->first();

        $gr1 = $this->createPostedGr($ctx['warehouse'], $po, [
            ['purchase_order_item_id' => $poItem->id, 'quantity' => 4],
        ], $today, 'SJ-EDIT-1');
        $gr2 = $this->createPostedGr($ctx['warehouse'], $po, [
            ['purchase_order_item_id' => $poItem->id, 'quantity' => 6],
        ], $today, 'SJ-EDIT-2');

        // Draft Invoice 1 claims GR-1 with 'EDIT/001'.
        $inv1 = app(SupplierInvoiceService::class)->createDraft($ctx['finance'], [
            'purchase_order_id' => $po->id,
            'supplier_invoice_number' => 'EDIT/001',
            'invoice_date' => $today,
            'goods_receipt_ids' => [$gr1->id],
        ]);

        // GET create prefill lists only unbilled GR-2 (GR-1 is claimed by inv1).
        $this->actingAs($ctx['finance'])
            ->get(route('procurement.supplier-invoices.create', ['purchase_order_id' => $po->id]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('procurement/supplier-invoices/Create')
                ->where('selectedPurchaseOrderId', $po->id)
                ->has('purchaseOrders', 1)
                ->has('purchaseOrders.0.goods_receipts', 1)
                ->where('purchaseOrders.0.goods_receipts.0.id', $gr2->id)
            );

        // GET show renders aggregated lines and active claim pivot.
        $this->actingAs($ctx['finance'])
            ->get(route('procurement.supplier-invoices.show', $inv1))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('procurement/supplier-invoices/Show')
                ->where('invoice.id', $inv1->id)
                ->where('invoice.is_overdue', false)
                ->where('invoice.balance_due', '444000.00')
                ->has('invoice.items', 1)
                ->has('invoice.goods_receipts', 1)
                ->where('invoice.goods_receipts.0.id', $gr1->id)
                ->where('invoice.goods_receipts.0.is_active_claim', true)
            );

        // GET edit exposes both currently claimed GR-1 and unbilled GR-2 with selected_gr_ids=[gr1.id].
        $this->actingAs($ctx['finance'])
            ->get(route('procurement.supplier-invoices.edit', $inv1))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('procurement/supplier-invoices/Edit')
                ->where('invoice.id', $inv1->id)
                ->where('invoice.selected_gr_ids', [$gr1->id])
                ->has('invoice.purchase_order.goods_receipts', 2)
            );

        // Edit Draft swaps claim from GR-1 to GR-2, releasing GR-1.
        $this->actingAs($ctx['finance'])
            ->put(route('procurement.supplier-invoices.update', $inv1), [
                'supplier_invoice_number' => 'EDIT/001',
                'invoice_date' => $today,
                'due_date' => now()->addDays(30)->toDateString(),
                'goods_receipt_ids' => [$gr2->id],
                'notes' => 'Swapped to GR-2.',
            ])
            ->assertRedirect(route('procurement.supplier-invoices.show', $inv1));

        $this->assertFalse($gr1->fresh()->hasActiveInvoiceClaim());
        $this->assertTrue($gr2->fresh()->hasActiveInvoiceClaim());
        $this->assertDatabaseMissing('supplier_invoice_goods_receipts', [
            'supplier_invoice_id' => $inv1->id,
            'goods_receipt_id' => $gr1->id,
        ]);
        $this->assertDatabaseHas('supplier_invoice_goods_receipts', [
            'supplier_invoice_id' => $inv1->id,
            'goods_receipt_id' => $gr2->id,
            'is_active_claim' => true,
        ]);

        // Released GR-1 can now be claimed by Draft Invoice 2.
        $this->actingAs($ctx['finance'])
            ->post(route('procurement.supplier-invoices.store'), [
                'purchase_order_id' => $po->id,
                'supplier_invoice_number' => 'EDIT/002',
                'invoice_date' => $today,
                'goods_receipt_ids' => [$gr1->id],
            ])
            ->assertRedirect();

        $inv2 = SupplierInvoice::query()->where('supplier_invoice_number', 'EDIT/002')->firstOrFail();

        // Cancel Draft Invoice 2 releases GR-1 so Manager can cancel-posted GR-1.
        $this->actingAs($ctx['finance'])
            ->post(route('procurement.supplier-invoices.cancel', $inv2))
            ->assertRedirect(route('procurement.supplier-invoices.show', $inv2));

        $this->actingAs($ctx['manager'])
            ->post(route('procurement.goods-receipts.cancel-posted', $gr1), [
                'cancellation_reason' => 'Released after Edit Draft swap and Draft 2 cancellation.',
            ])
            ->assertRedirect(route('procurement.goods-receipts.show', $gr1));

        $this->assertSame(GoodsReceiptStatus::Cancelled, $gr1->fresh()->status);

        // Case-insensitive 'edit/001' is blocked while Draft Invoice 1 is active, then allowed after Cancel Draft Invoice 1.
        $gr3 = $this->createPostedGr($ctx['warehouse'], $po, [
            ['purchase_order_item_id' => $poItem->id, 'quantity' => 2],
        ], $today, 'SJ-EDIT-3');

        $this->actingAs($ctx['finance'])
            ->postJson(route('procurement.supplier-invoices.store'), [
                'purchase_order_id' => $po->id,
                'supplier_invoice_number' => 'edit/001',
                'invoice_date' => $today,
                'goods_receipt_ids' => [$gr3->id],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('supplier_invoice_number');

        $this->actingAs($ctx['finance'])
            ->post(route('procurement.supplier-invoices.cancel', $inv1), [
                'cancellation_reason' => 'Releasing invoice number and GR-2.',
            ])
            ->assertRedirect(route('procurement.supplier-invoices.show', $inv1));

        $this->actingAs($ctx['finance'])
            ->get(route('procurement.supplier-invoices.show', $inv1))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('invoice.status', 'cancelled')
                ->where('invoice.goods_receipts.0.is_active_claim', false)
            );

        $this->actingAs($ctx['finance'])
            ->post(route('procurement.supplier-invoices.store'), [
                'purchase_order_id' => $po->id,
                'supplier_invoice_number' => 'edit/001',
                'invoice_date' => $today,
                'goods_receipt_ids' => [$gr2->id],
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('supplier_invoices', [
            'supplier_id' => $ctx['supplier1']->id,
            'supplier_invoice_number' => 'edit/001',
            'status' => SupplierInvoiceStatus::Draft->value,
        ]);
    }

    private function expectQueryException(callable $callback): void
    {
        $failed = false;

        try {
            DB::transaction(static fn () => $callback());
        } catch (QueryException) {
            $failed = true;
        }

        $this->assertTrue($failed, 'Expected database QueryException for constraint violation.');
    }
}
