<?php

namespace Tests\Feature\Procurement;

use App\Enums\GoodsReceiptStatus;
use App\Enums\PurchaseOrderStatus;
use App\Enums\StockMovementType;
use App\Enums\SystemRole;
use App\Models\Category;
use App\Models\GoodsReceipt;
use App\Models\InventoryStock;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\Uom;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Inventory\StockLedgerEntryData;
use App\Services\Inventory\StockLedgerService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class GoodsReceiptWorkflowTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array{
     *     whJkt: Warehouse,
     *     whSby: Warehouse,
     *     supplier: Supplier,
     *     productA: Product,
     *     productB: Product,
     *     purchasing: User,
     *     manager: User,
     *     managerJkt: User,
     *     warehouseJkt: User
     * }
     */
    private function seedContext(): array
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $whJkt = Warehouse::factory()->create(['code' => 'WH-JKT-01', 'name' => 'Jakarta Central']);
        $whSby = Warehouse::factory()->create(['code' => 'WH-SBY-01', 'name' => 'Surabaya Hub']);

        $supplier = Supplier::factory()->create([
            'code' => 'SUP-GR-01',
            'name' => 'PT Baja Nusantara',
            'payment_terms_days' => 30,
            'is_active' => true,
        ]);

        $category = Category::factory()->create();
        $uom = Uom::factory()->create(['code' => 'PCS', 'name' => 'Pieces']);

        $productA = Product::factory()->create([
            'sku' => 'SKU-GR-A',
            'name' => 'Steel Angle Bar',
            'category_id' => $category->id,
            'uom_id' => $uom->id,
            'purchase_price' => '100000.00',
            'is_active' => true,
        ]);

        $productB = Product::factory()->create([
            'sku' => 'SKU-GR-B',
            'name' => 'Galvanized Bolt Pack',
            'category_id' => $category->id,
            'uom_id' => $uom->id,
            'purchase_price' => '25000.00',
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

        $managerJkt = User::factory()->create([
            'name' => 'Joko Manager JKT',
            'is_active' => true,
            'has_all_warehouse_access' => false,
        ]);
        $managerJkt->assignRole(SystemRole::OperationalManager->value);
        $managerJkt->warehouses()->sync([$whJkt->id]);

        $warehouseJkt = User::factory()->create([
            'name' => 'Budi Warehouse JKT',
            'is_active' => true,
            'has_all_warehouse_access' => false,
        ]);
        $warehouseJkt->assignRole(SystemRole::Warehouse->value);
        $warehouseJkt->warehouses()->sync([$whJkt->id]);

        return compact(
            'whJkt',
            'whSby',
            'supplier',
            'productA',
            'productB',
            'purchasing',
            'manager',
            'managerJkt',
            'warehouseJkt',
        );
    }

    /**
     * @param  list<array{product: Product, ordered_qty: int, unit_price: string}>  $lines
     */
    private function createApprovedPo(
        User $purchasing,
        User $manager,
        Supplier $supplier,
        Warehouse $warehouse,
        array $lines,
        string $taxRate = '11.00',
    ): PurchaseOrder {
        $this->actingAs($purchasing)
            ->post('/procurement/purchase-orders', [
                'supplier_id' => $supplier->id,
                'warehouse_id' => $warehouse->id,
                'order_date' => '2026-12-27',
                'tax_rate' => $taxRate,
                'items' => array_map(
                    static fn (array $line): array => [
                        'product_id' => $line['product']->id,
                        'ordered_qty' => $line['ordered_qty'],
                        'unit_price' => $line['unit_price'],
                    ],
                    $lines,
                ),
            ])
            ->assertRedirect();

        $po = PurchaseOrder::query()->latest('id')->firstOrFail();

        $this->actingAs($purchasing)
            ->post("/procurement/purchase-orders/{$po->id}/submit")
            ->assertRedirect();

        $this->actingAs($manager)
            ->post("/procurement/purchase-orders/{$po->id}/approve")
            ->assertRedirect();

        return $po->fresh(['items']) ?? $po;
    }

    public function test_partial_goods_receipts_post_dpp_cost_only_and_transition_po_status(): void
    {
        $ctx = $this->seedContext();

        $po = $this->createApprovedPo(
            $ctx['purchasing'],
            $ctx['manager'],
            $ctx['supplier'],
            $ctx['whJkt'],
            [
                ['product' => $ctx['productA'], 'ordered_qty' => 10, 'unit_price' => '100000.00'],
            ],
            '11.00',
        );

        $this->assertSame('1000000.00', (string) $po->subtotal);
        $this->assertSame('110000.00', (string) $po->tax_amount);
        $this->assertSame('1110000.00', (string) $po->grand_total);
        $poItem = $po->items->firstOrFail();

        // Prefill create page via ?purchase_order_id=...
        $this->actingAs($ctx['warehouseJkt'])
            ->get("/procurement/goods-receipts/create?purchase_order_id={$po->id}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('procurement/goods-receipts/Create')
                ->where('selectedPurchaseOrderId', $po->id)
                ->has('purchaseOrders', 1)
                ->where('purchaseOrders.0.po_number', $po->po_number)
                ->where('purchaseOrders.0.items.0.unit_price', '100000.00')
                ->where('purchaseOrders.0.items.0.remaining_qty', 10));

        // Create GR-1 for 6 units with client-spoofed unit_cost -> must lock to PO DPP '100000.00'
        $this->actingAs($ctx['warehouseJkt'])
            ->withServerVariables(['REMOTE_ADDR' => '10.10.10.20', 'HTTP_USER_AGENT' => 'GRTestAgent/1.0'])
            ->post('/procurement/goods-receipts', [
                'purchase_order_id' => $po->id,
                'received_date' => '2026-12-27',
                'supplier_delivery_note' => 'SJ-001',
                'notes' => 'First partial delivery',
                'items' => [
                    [
                        'purchase_order_item_id' => $poItem->id,
                        'quantity' => 6,
                        'unit_cost' => '999999.00',
                        'notes' => 'Crate 1',
                    ],
                ],
            ])
            ->assertRedirect();

        $gr1 = GoodsReceipt::query()->with('items')->firstOrFail();
        $this->assertMatchesRegularExpression('/^GRN-\d{8}-0001$/', $gr1->receipt_number);
        $this->assertSame(GoodsReceiptStatus::Draft, $gr1->status);
        $this->assertSame($ctx['whJkt']->id, $gr1->warehouse_id);
        $this->assertSame('100000.00', (string) $gr1->items->firstOrFail()->unit_cost);
        $this->assertSame(0, (int) $poItem->fresh()->received_qty);
        $this->assertSame(0, InventoryStock::query()->count());
        $this->assertSame(0, StockMovement::query()->count());

        // Update GR-1 draft; spoofed unit_cost must still be ignored
        $this->actingAs($ctx['warehouseJkt'])
            ->put("/procurement/goods-receipts/{$gr1->id}", [
                'received_date' => '2026-12-27',
                'supplier_delivery_note' => 'SJ-001-REV',
                'notes' => 'Updated delivery note',
                'items' => [
                    [
                        'purchase_order_item_id' => $poItem->id,
                        'quantity' => 6,
                        'unit_cost' => '888888.00',
                        'notes' => 'Crate 1 verified',
                    ],
                ],
            ])
            ->assertRedirect("/procurement/goods-receipts/{$gr1->id}");

        $gr1->refresh();
        $this->assertSame('SJ-001-REV', $gr1->supplier_delivery_note);
        $this->assertSame('100000.00', (string) $gr1->items()->firstOrFail()->unit_cost);

        // Post GR-1 -> stock +6 @ '100000.00' DPP (no 11% tax in MAC!), PO partially_received
        $this->actingAs($ctx['warehouseJkt'])
            ->post("/procurement/goods-receipts/{$gr1->id}/post")
            ->assertRedirect("/procurement/goods-receipts/{$gr1->id}");

        $gr1->refresh();
        $po->refresh();
        $poItem->refresh();

        $this->assertSame(GoodsReceiptStatus::Posted, $gr1->status);
        $this->assertSame($ctx['warehouseJkt']->id, $gr1->posted_by);
        $this->assertNotNull($gr1->posted_at);
        $this->assertSame(PurchaseOrderStatus::PartiallyReceived, $po->status);
        $this->assertSame(6, (int) $poItem->received_qty);

        $stock = InventoryStock::query()
            ->where('warehouse_id', $ctx['whJkt']->id)
            ->where('product_id', $ctx['productA']->id)
            ->firstOrFail();
        $this->assertSame(6, (int) $stock->qty_on_hand);
        $this->assertSame('100000.00', (string) $stock->average_cost);

        $movement = StockMovement::query()->firstOrFail();
        $this->assertSame(StockMovementType::GoodsReceiptIn, $movement->movement_type);
        $this->assertSame(6, (int) $movement->quantity_delta);
        $this->assertSame(0, (int) $movement->balance_before);
        $this->assertSame(6, (int) $movement->balance_after);
        $this->assertSame('100000.00', (string) $movement->unit_cost);
        $this->assertSame('100000.00', (string) $movement->average_cost_after);
        $this->assertSame('goods_receipt', $movement->reference_type);
        $this->assertSame($gr1->id, (int) $movement->reference_id);
        $this->assertSame($gr1->receipt_number, $movement->reference_number);

        // Over-receive attempt: GR-2 qty=5 when remaining=4 -> 422
        $this->actingAs($ctx['warehouseJkt'])
            ->postJson('/procurement/goods-receipts', [
                'purchase_order_id' => $po->id,
                'received_date' => '2026-12-27',
                'supplier_delivery_note' => 'SJ-OVER',
                'items' => [
                    ['purchase_order_item_id' => $poItem->id, 'quantity' => 5],
                ],
            ])
            ->assertStatus(422);

        // Stale competing Draft GRs: GR-2A (3) and GR-2B (3) both valid while remaining=4; posting GR-2B after GR-2A must fail 422
        $this->actingAs($ctx['warehouseJkt'])
            ->post('/procurement/goods-receipts', [
                'purchase_order_id' => $po->id,
                'received_date' => '2026-12-27',
                'supplier_delivery_note' => 'SJ-COMP-A',
                'items' => [['purchase_order_item_id' => $poItem->id, 'quantity' => 3]],
            ])
            ->assertRedirect();
        $grCompA = GoodsReceipt::query()->latest('id')->firstOrFail();

        $this->actingAs($ctx['warehouseJkt'])
            ->post('/procurement/goods-receipts', [
                'purchase_order_id' => $po->id,
                'received_date' => '2026-12-27',
                'supplier_delivery_note' => 'SJ-COMP-B',
                'items' => [['purchase_order_item_id' => $poItem->id, 'quantity' => 3]],
            ])
            ->assertRedirect();
        $grCompB = GoodsReceipt::query()->latest('id')->firstOrFail();

        $this->actingAs($ctx['warehouseJkt'])
            ->post("/procurement/goods-receipts/{$grCompA->id}/post")
            ->assertRedirect();
        $this->assertSame(9, (int) $poItem->fresh()->received_qty);

        $this->actingAs($ctx['warehouseJkt'])
            ->from("/procurement/goods-receipts/{$grCompB->id}")
            ->postJson("/procurement/goods-receipts/{$grCompB->id}/post")
            ->assertStatus(422);
        $this->assertSame(GoodsReceiptStatus::Draft, $grCompB->fresh()->status);

        // Cancel stale draft GR-2B (zero stock mutation, zero received_qty change)
        $this->actingAs($ctx['warehouseJkt'])
            ->post("/procurement/goods-receipts/{$grCompB->id}/cancel", [
                'cancellation_reason' => 'Replaced with final 1-unit delivery note',
            ])
            ->assertRedirect();
        $this->assertSame(GoodsReceiptStatus::Cancelled, $grCompB->fresh()->status);
        $this->assertSame(9, (int) $poItem->fresh()->received_qty);

        // Final GR receives 1 & posts -> PO status='received', received_qty=10
        $this->actingAs($ctx['warehouseJkt'])
            ->post('/procurement/goods-receipts', [
                'purchase_order_id' => $po->id,
                'received_date' => '2026-12-27',
                'supplier_delivery_note' => 'SJ-FINAL',
                'items' => [['purchase_order_item_id' => $poItem->id, 'quantity' => 1]],
            ])
            ->assertRedirect();
        $grFinal = GoodsReceipt::query()->latest('id')->firstOrFail();

        $this->actingAs($ctx['warehouseJkt'])
            ->post("/procurement/goods-receipts/{$grFinal->id}/post")
            ->assertRedirect();

        $this->assertSame(PurchaseOrderStatus::Received, $po->fresh()->status);
        $this->assertSame(10, (int) $poItem->fresh()->received_qty);
        $this->assertSame(10, (int) $stock->fresh()->qty_on_hand);
        $this->assertSame('100000.00', (string) $stock->fresh()->average_cost);

        // Index & Show Inertia pages, plus linked GR list on PO Show
        $this->actingAs($ctx['warehouseJkt'])
            ->get('/procurement/goods-receipts')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('procurement/goods-receipts/Index')
                ->has('goodsReceipts.data', 4));

        $this->actingAs($ctx['warehouseJkt'])
            ->get("/procurement/goods-receipts/{$gr1->id}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('procurement/goods-receipts/Show')
                ->where('goodsReceipt.receipt_number', $gr1->receipt_number)
                ->where('goodsReceipt.items.0.unit_cost', '100000.00'));

        $this->actingAs($ctx['warehouseJkt'])
            ->get("/procurement/purchase-orders/{$po->id}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('procurement/purchase-orders/Show')
                ->has('purchaseOrder.goods_receipts', 4));

        // Forensic GoodsReceipt audit logs recorded for created, updated, posted, cancelled_draft
        $events = Activity::query()
            ->where('log_name', 'GoodsReceipt')
            ->where('subject_id', $gr1->id)
            ->pluck('event')
            ->all();
        $this->assertContains('created', $events);
        $this->assertContains('updated', $events);
        $this->assertContains('posted', $events);

        $createdLog = Activity::query()
            ->where('log_name', 'GoodsReceipt')
            ->where('subject_id', $gr1->id)
            ->where('event', 'created')
            ->firstOrFail();
        $this->assertSame($gr1->receipt_number, $createdLog->properties['receipt_number']);
        $this->assertSame($po->po_number, $createdLog->properties['po_number']);
        $this->assertSame('WH-JKT-01', $createdLog->properties['warehouse']);
        $this->assertSame(1, $createdLog->properties['items_count']);
        $this->assertSame('10.10.10.20', $createdLog->properties['ip_address']);
        $this->assertSame('GRTestAgent/1.0', $createdLog->properties['user_agent']);

        $cancelledDraftLog = Activity::query()
            ->where('log_name', 'GoodsReceipt')
            ->where('subject_id', $grCompB->id)
            ->where('event', 'cancelled_draft')
            ->firstOrFail();
        $this->assertSame('Replaced with final 1-unit delivery note', $cancelledDraftLog->properties['cancellation_reason']);

        // PostgreSQL CHECK & UNIQUE constraint checks on goods_receipt_items
        try {
            DB::transaction(function () use ($gr1, $poItem, $ctx): void {
                DB::table('goods_receipt_items')->insert([
                    'goods_receipt_id' => $gr1->id,
                    'purchase_order_item_id' => $poItem->id,
                    'product_id' => $ctx['productA']->id,
                    'quantity' => 1,
                    'unit_cost' => '100000.00',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            });
            $this->fail('Expected unique constraint violation on (goods_receipt_id, purchase_order_item_id).');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }

        try {
            DB::transaction(function () use ($grFinal): void {
                DB::table('goods_receipt_items')->where('goods_receipt_id', $grFinal->id)->update(['quantity' => 0]);
            });
            $this->fail('Expected CHECK (quantity > 0) violation.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }

        try {
            DB::transaction(function () use ($grFinal): void {
                DB::table('goods_receipt_items')->where('goods_receipt_id', $grFinal->id)->update(['unit_cost' => 0]);
            });
            $this->fail('Expected CHECK (unit_cost > 0) violation.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_cancel_posted_gr_manager_guards_and_true_cost_reversal(): void
    {
        $ctx = $this->seedContext();
        $ledger = app(StockLedgerService::class);

        // Seed opening stock: 10 @ 100,000.00 (total value = 1,000,000.00)
        $ledger->record(new StockLedgerEntryData(
            warehouseId: $ctx['whJkt']->id,
            productId: $ctx['productA']->id,
            movementType: StockMovementType::OpeningStock,
            quantityDelta: 10,
            unitCost: '100000.00',
            referenceType: 'opening_stock',
            referenceId: 1,
            referenceNumber: 'OPN-0001',
            actorId: $ctx['manager']->id,
        ));

        $poA = $this->createApprovedPo(
            $ctx['purchasing'],
            $ctx['manager'],
            $ctx['supplier'],
            $ctx['whJkt'],
            [['product' => $ctx['productA'], 'ordered_qty' => 10, 'unit_price' => '120000.00']],
        );
        $poAItem = $poA->items->firstOrFail();

        // Post GR-1 (5 @ 120,000.00 -> qty=15, value=1,600,000.00, MAC=106,666.67)
        $this->actingAs($ctx['warehouseJkt'])
            ->post('/procurement/goods-receipts', [
                'purchase_order_id' => $poA->id,
                'received_date' => '2026-12-27',
                'supplier_delivery_note' => 'SJ-A1',
                'items' => [['purchase_order_item_id' => $poAItem->id, 'quantity' => 5]],
            ])
            ->assertRedirect();
        $gr1 = GoodsReceipt::query()->latest('id')->firstOrFail();
        $this->actingAs($ctx['warehouseJkt'])->post("/procurement/goods-receipts/{$gr1->id}/post")->assertRedirect();

        // Post GR-2 (3 @ 120,000.00 -> qty=18, value=1,960,000.00, MAC=108,888.89)
        $this->actingAs($ctx['warehouseJkt'])
            ->post('/procurement/goods-receipts', [
                'purchase_order_id' => $poA->id,
                'received_date' => '2026-12-27',
                'supplier_delivery_note' => 'SJ-A2',
                'items' => [['purchase_order_item_id' => $poAItem->id, 'quantity' => 3]],
            ])
            ->assertRedirect();
        $gr2 = GoodsReceipt::query()->latest('id')->firstOrFail();
        $this->actingAs($ctx['warehouseJkt'])->post("/procurement/goods-receipts/{$gr2->id}/post")->assertRedirect();

        $stock = InventoryStock::query()
            ->where('warehouse_id', $ctx['whJkt']->id)
            ->where('product_id', $ctx['productA']->id)
            ->firstOrFail();
        $this->assertSame(18, (int) $stock->qty_on_hand);
        $this->assertSame('108888.89', (string) $stock->average_cost);

        // Guard: Warehouse staff POST /cancel-posted -> 403
        $this->actingAs($ctx['warehouseJkt'])
            ->postJson("/procurement/goods-receipts/{$gr2->id}/cancel-posted", [
                'cancellation_reason' => 'Warehouse trying to cancel posted GR',
            ])
            ->assertForbidden();

        // Guard: Manager without cancellation_reason -> 422
        $this->actingAs($ctx['manager'])
            ->postJson("/procurement/goods-receipts/{$gr2->id}/cancel-posted", [
                'cancellation_reason' => '   ',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['cancellation_reason']);

        // Manager cancels GR-2 -> True Cost Reversal using original '120000.00'; PO stays partially_received (received_qty=5)
        $this->actingAs($ctx['manager'])
            ->post("/procurement/goods-receipts/{$gr2->id}/cancel-posted", [
                'cancellation_reason' => 'Wrong delivery batch recorded',
            ])
            ->assertRedirect("/procurement/goods-receipts/{$gr2->id}");

        $this->assertSame(GoodsReceiptStatus::Cancelled, $gr2->fresh()->status);
        $this->assertSame('Wrong delivery batch recorded', $gr2->fresh()->cancellation_reason);
        $this->assertSame(5, (int) $poAItem->fresh()->received_qty);
        $this->assertSame(PurchaseOrderStatus::PartiallyReceived, $poA->fresh()->status);

        $stock->refresh();
        $this->assertSame(15, (int) $stock->qty_on_hand);
        $this->assertSame('106666.67', (string) $stock->average_cost);

        $reversal = StockMovement::query()
            ->where('movement_type', StockMovementType::GoodsReceiptCancelOut->value)
            ->where('reference_id', $gr2->id)
            ->firstOrFail();
        $this->assertSame(-3, (int) $reversal->quantity_delta);
        $this->assertSame('120000.00', (string) $reversal->unit_cost);
        $this->assertSame('goods_receipt', $reversal->reference_type);
        $this->assertSame($gr2->receipt_number, $reversal->reference_number);

        $cancelPostedLog = Activity::query()
            ->where('log_name', 'GoodsReceipt')
            ->where('subject_id', $gr2->id)
            ->where('event', 'cancelled_posted')
            ->firstOrFail();
        $this->assertSame('Wrong delivery batch recorded', $cancelPostedLog->properties['cancellation_reason']);

        // Manager cancels GR-1 -> total received_qty == 0 -> PO reverts to approved
        $this->actingAs($ctx['manager'])
            ->post("/procurement/goods-receipts/{$gr1->id}/cancel-posted", [
                'cancellation_reason' => 'Reverting remaining receipt',
            ])
            ->assertRedirect();

        $this->assertSame(0, (int) $poAItem->fresh()->received_qty);
        $this->assertSame(PurchaseOrderStatus::Approved, $poA->fresh()->status);
        $stock->refresh();
        $this->assertSame(10, (int) $stock->qty_on_hand);
        // 15 * 106,666.67 - 5 * 120,000.00 = 1,000,000.05; / 10 = 100,000.005 -> half-up 100,000.01
        $this->assertSame('100000.01', (string) $stock->average_cost);

        // Guard: Closed PO blocks creating, posting new GR, AND cancel-posted on existing GR (422)
        $poB = $this->createApprovedPo(
            $ctx['purchasing'],
            $ctx['manager'],
            $ctx['supplier'],
            $ctx['whJkt'],
            [['product' => $ctx['productA'], 'ordered_qty' => 10, 'unit_price' => '100000.00']],
        );
        $poBItem = $poB->items->firstOrFail();

        $this->actingAs($ctx['warehouseJkt'])
            ->post('/procurement/goods-receipts', [
                'purchase_order_id' => $poB->id,
                'received_date' => '2026-12-27',
                'supplier_delivery_note' => 'SJ-B1',
                'items' => [['purchase_order_item_id' => $poBItem->id, 'quantity' => 4]],
            ])
            ->assertRedirect();
        $grB1 = GoodsReceipt::query()->latest('id')->firstOrFail();
        $this->actingAs($ctx['warehouseJkt'])->post("/procurement/goods-receipts/{$grB1->id}/post")->assertRedirect();

        // Create a draft GR directly on PO-B to verify post() also guards against closed PO
        $staleDraftOnClosedPo = GoodsReceipt::query()->create([
            'receipt_number' => 'GRN-STALE-0001',
            'purchase_order_id' => $poB->id,
            'warehouse_id' => $ctx['whJkt']->id,
            'received_date' => '2026-12-27',
            'status' => GoodsReceiptStatus::Draft,
            'created_by' => $ctx['warehouseJkt']->id,
        ]);
        $staleDraftOnClosedPo->items()->create([
            'purchase_order_item_id' => $poBItem->id,
            'product_id' => $ctx['productA']->id,
            'quantity' => 2,
            'unit_cost' => '100000.00',
        ]);

        // Cancel the draft before closing short, then restore draft state to confirm post() also blocks closed POs
        $staleDraftOnClosedPo->update(['status' => GoodsReceiptStatus::Cancelled]);
        $this->actingAs($ctx['manager'])
            ->post("/procurement/purchase-orders/{$poB->id}/close", [
                'close_reason' => 'Supplier discontinued remaining stock',
            ])
            ->assertRedirect();
        $this->assertSame(PurchaseOrderStatus::Closed, $poB->fresh()->status);

        // Creating new GR on closed PO -> 422
        $this->actingAs($ctx['warehouseJkt'])
            ->postJson('/procurement/goods-receipts', [
                'purchase_order_id' => $poB->id,
                'received_date' => '2026-12-27',
                'items' => [['purchase_order_item_id' => $poBItem->id, 'quantity' => 2]],
            ])
            ->assertStatus(422);

        // Posting draft GR on closed PO -> 422
        $staleDraftOnClosedPo->update(['status' => GoodsReceiptStatus::Draft]);
        $this->actingAs($ctx['warehouseJkt'])
            ->postJson("/procurement/goods-receipts/{$staleDraftOnClosedPo->id}/post")
            ->assertStatus(422);

        // Manager cancel-posted on closed PO -> 422
        $this->actingAs($ctx['manager'])
            ->postJson("/procurement/goods-receipts/{$grB1->id}/cancel-posted", [
                'cancellation_reason' => 'Attempt on closed PO',
            ])
            ->assertStatus(422);
        $this->assertSame(GoodsReceiptStatus::Posted, $grB1->fresh()->status);

        // Guard: Open PO where intervening outbound movement would make new_total_value < 0 -> 422 & rollback
        $ledger->record(new StockLedgerEntryData(
            warehouseId: $ctx['whJkt']->id,
            productId: $ctx['productB']->id,
            movementType: StockMovementType::OpeningStock,
            quantityDelta: 10,
            unitCost: '50000.00',
            referenceType: 'opening_stock',
            referenceId: 2,
            referenceNumber: 'OPN-0002',
            actorId: $ctx['manager']->id,
        ));

        $poC = $this->createApprovedPo(
            $ctx['purchasing'],
            $ctx['manager'],
            $ctx['supplier'],
            $ctx['whJkt'],
            [['product' => $ctx['productB'], 'ordered_qty' => 10, 'unit_price' => '200000.00']],
        );
        $poCItem = $poC->items->firstOrFail();

        $this->actingAs($ctx['warehouseJkt'])
            ->post('/procurement/goods-receipts', [
                'purchase_order_id' => $poC->id,
                'received_date' => '2026-12-27',
                'items' => [['purchase_order_item_id' => $poCItem->id, 'quantity' => 5]],
            ])
            ->assertRedirect();
        $grC = GoodsReceipt::query()->latest('id')->firstOrFail();
        $this->actingAs($ctx['warehouseJkt'])->post("/procurement/goods-receipts/{$grC->id}/post")->assertRedirect();

        // Stock B: 10 @ 50k + 5 @ 200k = 15 @ 100k (value 1,500,000.00)
        // Outbound 10 units -> 5 @ 100k (value 500,000.00)
        $ledger->record(new StockLedgerEntryData(
            warehouseId: $ctx['whJkt']->id,
            productId: $ctx['productB']->id,
            movementType: StockMovementType::AdjustmentOut,
            quantityDelta: -10,
            unitCost: null,
            referenceType: 'stock_opname',
            referenceId: 1,
            referenceNumber: 'OPNAME-0001',
            actorId: $ctx['manager']->id,
        ));

        $movementsBefore = StockMovement::query()->count();

        // Cancelling GR-C (5 @ 200k = 1,000,000.00) leaves new_total_value = 500k - 1,000k = -500k < 0 -> 422!
        $this->actingAs($ctx['manager'])
            ->postJson("/procurement/goods-receipts/{$grC->id}/cancel-posted", [
                'cancellation_reason' => 'Should fail negative remaining valuation',
            ])
            ->assertStatus(422);

        $this->assertSame(GoodsReceiptStatus::Posted, $grC->fresh()->status);
        $this->assertSame(5, (int) $poCItem->fresh()->received_qty);
        $this->assertSame(PurchaseOrderStatus::PartiallyReceived, $poC->fresh()->status);
        $this->assertSame($movementsBefore, StockMovement::query()->count());

        $stockB = InventoryStock::query()
            ->where('warehouse_id', $ctx['whJkt']->id)
            ->where('product_id', $ctx['productB']->id)
            ->firstOrFail();
        $this->assertSame(5, (int) $stockB->qty_on_hand);
        $this->assertSame('100000.00', (string) $stockB->average_cost);
    }

    public function test_draft_gr_blocks_po_cancel_and_close_short_until_cancelled_and_post_survives_master_deactivation(): void
    {
        $ctx = $this->seedContext();

        // 1. Open Draft GR blocks PO cancel on approved PO until cancelled
        $po1 = $this->createApprovedPo(
            $ctx['purchasing'],
            $ctx['manager'],
            $ctx['supplier'],
            $ctx['whJkt'],
            [['product' => $ctx['productA'], 'ordered_qty' => 10, 'unit_price' => '100000.00']],
        );
        $po1Item = $po1->items->firstOrFail();

        $this->actingAs($ctx['warehouseJkt'])
            ->post('/procurement/goods-receipts', [
                'purchase_order_id' => $po1->id,
                'received_date' => '2026-12-27',
                'items' => [['purchase_order_item_id' => $po1Item->id, 'quantity' => 5]],
            ])
            ->assertRedirect();
        $gr1 = GoodsReceipt::query()->latest('id')->firstOrFail();

        $this->actingAs($ctx['manager'])
            ->postJson("/procurement/purchase-orders/{$po1->id}/cancel", [
                'cancellation_reason' => 'Buyer withdrew order',
            ])
            ->assertStatus(422);
        $this->assertSame(PurchaseOrderStatus::Approved, $po1->fresh()->status);

        $this->actingAs($ctx['warehouseJkt'])
            ->post("/procurement/goods-receipts/{$gr1->id}/cancel")
            ->assertRedirect();

        $this->actingAs($ctx['manager'])
            ->post("/procurement/purchase-orders/{$po1->id}/cancel", [
                'cancellation_reason' => 'Buyer withdrew order',
            ])
            ->assertRedirect();
        $this->assertSame(PurchaseOrderStatus::Cancelled, $po1->fresh()->status);

        // 2. Open Draft GR blocks PO close short on partially_received PO until cancelled
        $po2 = $this->createApprovedPo(
            $ctx['purchasing'],
            $ctx['manager'],
            $ctx['supplier'],
            $ctx['whJkt'],
            [['product' => $ctx['productA'], 'ordered_qty' => 10, 'unit_price' => '100000.00']],
        );
        $po2Item = $po2->items->firstOrFail();

        $this->actingAs($ctx['warehouseJkt'])
            ->post('/procurement/goods-receipts', [
                'purchase_order_id' => $po2->id,
                'received_date' => '2026-12-27',
                'items' => [['purchase_order_item_id' => $po2Item->id, 'quantity' => 4]],
            ])
            ->assertRedirect();
        $gr2Posted = GoodsReceipt::query()->latest('id')->firstOrFail();
        $this->actingAs($ctx['warehouseJkt'])->post("/procurement/goods-receipts/{$gr2Posted->id}/post")->assertRedirect();

        $this->actingAs($ctx['warehouseJkt'])
            ->post('/procurement/goods-receipts', [
                'purchase_order_id' => $po2->id,
                'received_date' => '2026-12-27',
                'items' => [['purchase_order_item_id' => $po2Item->id, 'quantity' => 2]],
            ])
            ->assertRedirect();
        $gr2Draft = GoodsReceipt::query()->latest('id')->firstOrFail();

        $this->actingAs($ctx['manager'])
            ->postJson("/procurement/purchase-orders/{$po2->id}/close", [
                'close_reason' => 'Remaining stock unavailable',
            ])
            ->assertStatus(422);
        $this->assertSame(PurchaseOrderStatus::PartiallyReceived, $po2->fresh()->status);

        $this->actingAs($ctx['warehouseJkt'])
            ->post("/procurement/goods-receipts/{$gr2Draft->id}/cancel")
            ->assertRedirect();

        $this->actingAs($ctx['manager'])
            ->post("/procurement/purchase-orders/{$po2->id}/close", [
                'close_reason' => 'Remaining stock unavailable',
            ])
            ->assertRedirect();
        $this->assertSame(PurchaseOrderStatus::Closed, $po2->fresh()->status);

        // 3. Deactivating supplier or product after PO Approved still allows posting GR (302)
        $po3 = $this->createApprovedPo(
            $ctx['purchasing'],
            $ctx['manager'],
            $ctx['supplier'],
            $ctx['whJkt'],
            [['product' => $ctx['productB'], 'ordered_qty' => 5, 'unit_price' => '25000.00']],
        );
        $po3Item = $po3->items->firstOrFail();

        $this->actingAs($ctx['warehouseJkt'])
            ->post('/procurement/goods-receipts', [
                'purchase_order_id' => $po3->id,
                'received_date' => '2026-12-27',
                'items' => [['purchase_order_item_id' => $po3Item->id, 'quantity' => 5]],
            ])
            ->assertRedirect();
        $gr3 = GoodsReceipt::query()->latest('id')->firstOrFail();

        $ctx['supplier']->update(['is_active' => false]);
        $ctx['productB']->update(['is_active' => false]);

        $this->actingAs($ctx['warehouseJkt'])
            ->post("/procurement/goods-receipts/{$gr3->id}/post")
            ->assertStatus(302);

        $this->assertSame(GoodsReceiptStatus::Posted, $gr3->fresh()->status);
        $this->assertSame(PurchaseOrderStatus::Received, $po3->fresh()->status);
        $this->assertSame(
            5,
            (int) InventoryStock::query()
                ->where('warehouse_id', $ctx['whJkt']->id)
                ->where('product_id', $ctx['productB']->id)
                ->value('qty_on_hand'),
        );
    }

    public function test_warehouse_scoping_date_validation_and_no_delete_route_on_goods_receipts(): void
    {
        $ctx = $this->seedContext();

        $jktPo = $this->createApprovedPo(
            $ctx['purchasing'],
            $ctx['manager'],
            $ctx['supplier'],
            $ctx['whJkt'],
            [['product' => $ctx['productA'], 'ordered_qty' => 5, 'unit_price' => '100000.00']],
        );
        $sbyPo = $this->createApprovedPo(
            $ctx['purchasing'],
            $ctx['manager'],
            $ctx['supplier'],
            $ctx['whSby'],
            [['product' => $ctx['productA'], 'ordered_qty' => 5, 'unit_price' => '100000.00']],
        );

        $this->actingAs($ctx['manager'])
            ->post('/procurement/goods-receipts', [
                'purchase_order_id' => $jktPo->id,
                'received_date' => '2026-12-27',
                'items' => [['purchase_order_item_id' => $jktPo->items->firstOrFail()->id, 'quantity' => 2]],
            ])
            ->assertRedirect();
        $jktGr = GoodsReceipt::query()->latest('id')->firstOrFail();

        $this->actingAs($ctx['manager'])
            ->post('/procurement/goods-receipts', [
                'purchase_order_id' => $sbyPo->id,
                'received_date' => '2026-12-27',
                'items' => [['purchase_order_item_id' => $sbyPo->items->firstOrFail()->id, 'quantity' => 2]],
            ])
            ->assertRedirect();
        $sbyGr = GoodsReceipt::query()->latest('id')->firstOrFail();

        // Index shows only WH-JKT-01 GRs to WH-JKT-01 staff
        $this->actingAs($ctx['warehouseJkt'])
            ->get('/procurement/goods-receipts')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('procurement/goods-receipts/Index')
                ->has('goodsReceipts.data', 1)
                ->where('goodsReceipts.data.0.id', $jktGr->id));

        // Out-of-scope ?warehouse_id filter -> 403
        $this->actingAs($ctx['warehouseJkt'])
            ->get("/procurement/goods-receipts?warehouse_id={$ctx['whSby']->id}")
            ->assertForbidden();

        // Out-of-scope create prefill -> 403
        $this->actingAs($ctx['warehouseJkt'])
            ->get("/procurement/goods-receipts/create?purchase_order_id={$sbyPo->id}")
            ->assertForbidden();

        // Out-of-scope store -> 403 BEFORE payload validation (422)
        $this->actingAs($ctx['warehouseJkt'])
            ->postJson('/procurement/goods-receipts', [
                'purchase_order_id' => $sbyPo->id,
                'received_date' => 'bad-date',
                'items' => [],
            ])
            ->assertForbidden();

        // Out-of-scope view, edit, update (invalid payload!), cancel, post -> 403
        $this->actingAs($ctx['warehouseJkt'])->get("/procurement/goods-receipts/{$sbyGr->id}")->assertForbidden();
        $this->actingAs($ctx['warehouseJkt'])->get("/procurement/goods-receipts/{$sbyGr->id}/edit")->assertForbidden();
        $this->actingAs($ctx['warehouseJkt'])
            ->putJson("/procurement/goods-receipts/{$sbyGr->id}", [
                'received_date' => 'bad-date',
                'items' => [],
            ])
            ->assertForbidden();
        $this->actingAs($ctx['warehouseJkt'])->postJson("/procurement/goods-receipts/{$sbyGr->id}/cancel")->assertForbidden();
        $this->actingAs($ctx['warehouseJkt'])->postJson("/procurement/goods-receipts/{$sbyGr->id}/post")->assertForbidden();

        // Post SBY GR as all-warehouse manager, then verify WH-JKT-01 manager gets 403 on cancel-posted BEFORE reason validation
        $this->actingAs($ctx['manager'])->post("/procurement/goods-receipts/{$sbyGr->id}/post")->assertRedirect();
        $this->actingAs($ctx['managerJkt'])
            ->postJson("/procurement/goods-receipts/{$sbyGr->id}/cancel-posted", [
                'cancellation_reason' => '',
            ])
            ->assertForbidden();

        // Malformed date_from and inverted date range -> 422
        $this->actingAs($ctx['warehouseJkt'])
            ->getJson('/procurement/goods-receipts?date_from=not-a-date')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['date_from']);

        $this->actingAs($ctx['warehouseJkt'])
            ->getJson('/procurement/goods-receipts?date_from=2026-12-31&date_to=2026-12-01')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['date_to']);

        // No DELETE route
        $deleteResponse = $this->actingAs($ctx['manager'])->delete("/procurement/goods-receipts/{$jktGr->id}");
        $this->assertContains($deleteResponse->getStatusCode(), [404, 405]);
    }
}
