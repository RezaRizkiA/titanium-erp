<?php

namespace Tests\Feature\Procurement;

use App\Enums\PurchaseOrderStatus;
use App\Enums\SystemRole;
use App\Models\Category;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\Supplier;
use App\Models\Uom;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Procurement\PurchaseOrderService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class PurchaseOrderWorkflowTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array{
     *     whJkt: Warehouse,
     *     whSby: Warehouse,
     *     supplierA: Supplier,
     *     supplierB: Supplier,
     *     productA: Product,
     *     productB: Product,
     *     purchasing: User,
     *     manager: User,
     *     warehouseJkt: User
     * }
     */
    private function seedProcurementContext(): array
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $whJkt = Warehouse::factory()->create(['code' => 'WH-JKT-01', 'name' => 'Jakarta Central']);
        $whSby = Warehouse::factory()->create(['code' => 'WH-SBY-01', 'name' => 'Surabaya Hub']);

        $supplierA = Supplier::factory()->create([
            'code' => 'SUP-A',
            'name' => 'PT Baja Nusantara',
            'payment_terms_days' => 30,
            'is_active' => true,
        ]);
        $supplierB = Supplier::factory()->create([
            'code' => 'SUP-B',
            'name' => 'PT Besi Perkasa',
            'payment_terms_days' => 14,
            'is_active' => true,
        ]);

        $category = Category::factory()->create();
        $uom = Uom::factory()->create(['code' => 'PCS', 'name' => 'Pieces']);

        $productA = Product::factory()->create([
            'sku' => 'SKU-PO-A',
            'name' => 'Steel Angle Bar',
            'category_id' => $category->id,
            'uom_id' => $uom->id,
            'purchase_price' => '100000.00',
            'is_active' => true,
        ]);
        $productB = Product::factory()->create([
            'sku' => 'SKU-PO-B',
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

        $warehouseJkt = User::factory()->create([
            'name' => 'Budi Warehouse',
            'is_active' => true,
            'has_all_warehouse_access' => false,
        ]);
        $warehouseJkt->assignRole(SystemRole::Warehouse->value);
        $warehouseJkt->warehouses()->sync([$whJkt->id]);

        return compact(
            'whJkt',
            'whSby',
            'supplierA',
            'supplierB',
            'productA',
            'productB',
            'purchasing',
            'manager',
            'warehouseJkt',
        );
    }

    public function test_po_draft_submit_approve_reject_and_payment_terms_snapshot_isolation(): void
    {
        $ctx = $this->seedProcurementContext();

        // Direct unit check on bcmath half-up rounding: 0.50 * 11% = 0.055 -> 0.06
        $rounding = PurchaseOrderService::calculateTotals(
            [['ordered_qty' => 1, 'unit_price' => '0.50']],
            '11.00',
        );
        $this->assertSame('0.50', $rounding['subtotal']);
        $this->assertSame('0.06', $rounding['tax_amount']);
        $this->assertSame('0.56', $rounding['grand_total']);
        $this->assertSame('0.50', $rounding['lines'][0]['line_total']);

        // Purchasing creates Draft with supplierA (payment_terms_days=30), tax_rate=11.00, 2 SKUs
        $this->actingAs($ctx['purchasing'])
            ->withServerVariables(['REMOTE_ADDR' => '10.20.30.40', 'HTTP_USER_AGENT' => 'TitaniumTest/1.0'])
            ->post('/procurement/purchase-orders', [
                'supplier_id' => $ctx['supplierA']->id,
                'warehouse_id' => $ctx['whJkt']->id,
                'order_date' => '2026-12-27',
                'expected_delivery_date' => '2026-12-30',
                'tax_rate' => '11.00',
                'notes' => 'Quarterly restock',
                'items' => [
                    ['product_id' => $ctx['productA']->id, 'ordered_qty' => 5, 'unit_price' => '100000.00', 'notes' => 'Bundle 1'],
                    ['product_id' => $ctx['productB']->id, 'ordered_qty' => 4, 'unit_price' => '25000.00', 'notes' => ''],
                ],
            ])
            ->assertRedirect();

        $po = PurchaseOrder::query()->firstOrFail();
        $this->assertMatchesRegularExpression('/^PO-\d{8}-0001$/', $po->po_number);
        $this->assertSame(PurchaseOrderStatus::Draft, $po->status);
        $this->assertSame(30, $po->payment_terms_days);
        $this->assertSame('600000.00', (string) $po->subtotal);
        $this->assertSame('66000.00', (string) $po->tax_amount);
        $this->assertSame('666000.00', (string) $po->grand_total);
        $this->assertCount(2, $po->items);

        // Updating Draft to supplierB (payment_terms_days=14) refreshes po.payment_terms_days=14
        $this->actingAs($ctx['purchasing'])
            ->put("/procurement/purchase-orders/{$po->id}", [
                'supplier_id' => $ctx['supplierB']->id,
                'warehouse_id' => $ctx['whJkt']->id,
                'order_date' => '2026-12-27',
                'expected_delivery_date' => '2027-01-02',
                'tax_rate' => '11.00',
                'notes' => 'Switched supplier',
                'items' => [
                    ['product_id' => $ctx['productA']->id, 'ordered_qty' => 3, 'unit_price' => '99500.50'],
                    ['product_id' => $ctx['productB']->id, 'ordered_qty' => 2, 'unit_price' => '24999.75'],
                ],
            ])
            ->assertRedirect("/procurement/purchase-orders/{$po->id}");

        $po->refresh();
        $this->assertSame($ctx['supplierB']->id, $po->supplier_id);
        $this->assertSame(14, $po->payment_terms_days);
        // 3 * 99500.50 = 298501.50; 2 * 24999.75 = 49999.50; subtotal = 348501.00; tax = 38335.11; grand = 386836.11
        $this->assertSame('348501.00', (string) $po->subtotal);
        $this->assertSame('38335.11', (string) $po->tax_amount);
        $this->assertSame('386836.11', (string) $po->grand_total);

        // Purchasing submits -> pending_approval
        $this->actingAs($ctx['purchasing'])
            ->post("/procurement/purchase-orders/{$po->id}/submit")
            ->assertRedirect("/procurement/purchase-orders/{$po->id}");

        $this->assertSame(PurchaseOrderStatus::PendingApproval, $po->fresh()->status);

        // Updating supplier master to 60 days leaves po.payment_terms_days=14
        $ctx['supplierB']->update(['payment_terms_days' => 60]);
        $this->assertSame(14, $po->fresh()->payment_terms_days);

        // Purchasing POST /approve -> 403
        $this->actingAs($ctx['purchasing'])
            ->post("/procurement/purchase-orders/{$po->id}/approve")
            ->assertForbidden();

        // Manager POST /reject without reason (and whitespace-only) -> 422
        $this->actingAs($ctx['manager'])
            ->postJson("/procurement/purchase-orders/{$po->id}/reject", ['rejection_reason' => '   '])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['rejection_reason']);

        // Manager rejects with reason -> terminal 'rejected'
        $this->actingAs($ctx['manager'])
            ->post("/procurement/purchase-orders/{$po->id}/reject", ['rejection_reason' => 'Budget exceeded for Q4'])
            ->assertRedirect("/procurement/purchase-orders/{$po->id}");

        $po->refresh();
        $this->assertSame(PurchaseOrderStatus::Rejected, $po->status);
        $this->assertSame($ctx['manager']->id, $po->rejected_by);
        $this->assertNotNull($po->rejected_at);
        $this->assertSame('Budget exceeded for Q4', $po->rejection_reason);

        // Rejected PO is terminal: cannot be submitted or approved
        $this->actingAs($ctx['purchasing'])
            ->postJson("/procurement/purchase-orders/{$po->id}/submit")
            ->assertUnprocessable();
        $this->actingAs($ctx['manager'])
            ->postJson("/procurement/purchase-orders/{$po->id}/approve")
            ->assertUnprocessable();

        // Manager creates, submits, and approves own emergency PO -> 'approved'
        $this->actingAs($ctx['manager'])
            ->post('/procurement/purchase-orders', [
                'supplier_id' => $ctx['supplierA']->id,
                'warehouse_id' => $ctx['whJkt']->id,
                'order_date' => '2026-12-27',
                'tax_rate' => '11.00',
                'items' => [
                    ['product_id' => $ctx['productA']->id, 'ordered_qty' => 2, 'unit_price' => '100000.00'],
                ],
            ])
            ->assertRedirect();

        $emergencyPo = PurchaseOrder::query()->whereKeyNot($po->id)->firstOrFail();

        $this->actingAs($ctx['manager'])
            ->post("/procurement/purchase-orders/{$emergencyPo->id}/submit")
            ->assertRedirect("/procurement/purchase-orders/{$emergencyPo->id}");

        $this->actingAs($ctx['manager'])
            ->post("/procurement/purchase-orders/{$emergencyPo->id}/approve")
            ->assertRedirect("/procurement/purchase-orders/{$emergencyPo->id}");

        $emergencyPo->refresh();
        $this->assertSame(PurchaseOrderStatus::Approved, $emergencyPo->status);
        $this->assertSame($ctx['manager']->id, $emergencyPo->approved_by);
        $this->assertNotNull($emergencyPo->approved_at);

        // Cancel a draft PO to verify cancelled_draft audit log
        $this->actingAs($ctx['purchasing'])
            ->post('/procurement/purchase-orders', [
                'supplier_id' => $ctx['supplierA']->id,
                'warehouse_id' => $ctx['whJkt']->id,
                'order_date' => '2026-12-27',
                'tax_rate' => '11.00',
                'items' => [
                    ['product_id' => $ctx['productB']->id, 'ordered_qty' => 1, 'unit_price' => '25000.00'],
                ],
            ])
            ->assertRedirect();

        $draftPo = PurchaseOrder::query()->latest('id')->firstOrFail();

        $this->actingAs($ctx['purchasing'])
            ->post("/procurement/purchase-orders/{$draftPo->id}/cancel-draft")
            ->assertRedirect("/procurement/purchase-orders/{$draftPo->id}");

        $this->assertSame(PurchaseOrderStatus::Cancelled, $draftPo->fresh()->status);

        // Forensic PurchaseOrder audit logs recorded
        $events = Activity::query()
            ->where('log_name', 'PurchaseOrder')
            ->pluck('event')
            ->all();

        foreach (['created', 'updated', 'submitted', 'approved', 'rejected', 'cancelled_draft'] as $expectedEvent) {
            $this->assertContains($expectedEvent, $events, "Missing PurchaseOrder audit event: {$expectedEvent}");
        }

        $createdLog = Activity::query()
            ->where('log_name', 'PurchaseOrder')
            ->where('event', 'created')
            ->where('subject_id', $po->id)
            ->firstOrFail();

        $this->assertSame($ctx['purchasing']->id, $createdLog->causer_id);
        $this->assertSame('10.20.30.40', $createdLog->properties->get('ip_address'));
        $this->assertSame('TitaniumTest/1.0', $createdLog->properties->get('user_agent'));
    }

    public function test_upstream_positive_pricing_and_master_deactivation_guards(): void
    {
        $ctx = $this->seedProcurementContext();

        // unit_price = 0 or negative -> 422
        $this->actingAs($ctx['purchasing'])
            ->postJson('/procurement/purchase-orders', [
                'supplier_id' => $ctx['supplierA']->id,
                'warehouse_id' => $ctx['whJkt']->id,
                'order_date' => '2026-12-27',
                'tax_rate' => '11.00',
                'items' => [
                    ['product_id' => $ctx['productA']->id, 'ordered_qty' => 2, 'unit_price' => '0.00'],
                ],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['items.0.unit_price']);

        $this->actingAs($ctx['purchasing'])
            ->postJson('/procurement/purchase-orders', [
                'supplier_id' => $ctx['supplierA']->id,
                'warehouse_id' => $ctx['whJkt']->id,
                'order_date' => '2026-12-27',
                'tax_rate' => '11.00',
                'items' => [
                    ['product_id' => $ctx['productA']->id, 'ordered_qty' => 2, 'unit_price' => '-500.00'],
                ],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['items.0.unit_price']);

        // tax_rate = 100.01 or -1 -> 422
        $this->actingAs($ctx['purchasing'])
            ->postJson('/procurement/purchase-orders', [
                'supplier_id' => $ctx['supplierA']->id,
                'warehouse_id' => $ctx['whJkt']->id,
                'order_date' => '2026-12-27',
                'tax_rate' => '100.01',
                'items' => [
                    ['product_id' => $ctx['productA']->id, 'ordered_qty' => 1, 'unit_price' => '10000.00'],
                ],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['tax_rate']);

        $this->actingAs($ctx['purchasing'])
            ->postJson('/procurement/purchase-orders', [
                'supplier_id' => $ctx['supplierA']->id,
                'warehouse_id' => $ctx['whJkt']->id,
                'order_date' => '2026-12-27',
                'tax_rate' => '-1',
                'items' => [
                    ['product_id' => $ctx['productA']->id, 'ordered_qty' => 1, 'unit_price' => '10000.00'],
                ],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['tax_rate']);

        // Duplicate product_id rows -> 422
        $this->actingAs($ctx['purchasing'])
            ->postJson('/procurement/purchase-orders', [
                'supplier_id' => $ctx['supplierA']->id,
                'warehouse_id' => $ctx['whJkt']->id,
                'order_date' => '2026-12-27',
                'tax_rate' => '11.00',
                'items' => [
                    ['product_id' => $ctx['productA']->id, 'ordered_qty' => 1, 'unit_price' => '10000.00'],
                    ['product_id' => $ctx['productA']->id, 'ordered_qty' => 2, 'unit_price' => '10000.00'],
                ],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['items.0.product_id', 'items.1.product_id']);

        // tax_rate = 0.00 -> valid tax_amount='0.00'
        $this->actingAs($ctx['purchasing'])
            ->post('/procurement/purchase-orders', [
                'supplier_id' => $ctx['supplierA']->id,
                'warehouse_id' => $ctx['whJkt']->id,
                'order_date' => '2026-12-27',
                'tax_rate' => '0.00',
                'items' => [
                    ['product_id' => $ctx['productA']->id, 'ordered_qty' => 3, 'unit_price' => '50000.00'],
                ],
            ])
            ->assertRedirect();

        $po = PurchaseOrder::query()->firstOrFail();
        $this->assertSame('150000.00', (string) $po->subtotal);
        $this->assertSame('0.00', (string) $po->tax_amount);
        $this->assertSame('150000.00', (string) $po->grand_total);

        // PostgreSQL CHECK constraint rejects unit_price = 0.00 directly
        $constraintFailed = false;
        try {
            DB::transaction(function () use ($po, $ctx): void {
                PurchaseOrderItem::query()->create([
                    'purchase_order_id' => $po->id,
                    'product_id' => $ctx['productB']->id,
                    'ordered_qty' => 1,
                    'received_qty' => 0,
                    'unit_price' => '0.00',
                    'line_total' => '10.00',
                ]);
            });
        } catch (QueryException) {
            $constraintFailed = true;
        }
        $this->assertTrue($constraintFailed, 'Expected PostgreSQL CHECK constraint to reject unit_price = 0.00.');

        // Deactivating supplier after Draft created makes POST /submit fail 422
        $ctx['supplierA']->update(['is_active' => false]);
        $this->actingAs($ctx['purchasing'])
            ->postJson("/procurement/purchase-orders/{$po->id}/submit")
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['supplier_id']);

        // Re-activate supplier and deactivate product -> POST /submit fails 422
        $ctx['supplierA']->update(['is_active' => true]);
        $ctx['productA']->update(['is_active' => false]);
        $this->actingAs($ctx['purchasing'])
            ->postJson("/procurement/purchase-orders/{$po->id}/submit")
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['items']);

        // Re-activate product, submit, then deactivate supplier -> POST /approve fails 422
        $ctx['productA']->update(['is_active' => true]);
        $this->actingAs($ctx['purchasing'])
            ->post("/procurement/purchase-orders/{$po->id}/submit")
            ->assertRedirect("/procurement/purchase-orders/{$po->id}");

        $ctx['supplierA']->update(['is_active' => false]);
        $this->actingAs($ctx['manager'])
            ->postJson("/procurement/purchase-orders/{$po->id}/approve")
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['supplier_id']);

        // Re-activate supplier, deactivate product -> POST /approve fails 422
        $ctx['supplierA']->update(['is_active' => true]);
        $ctx['productA']->update(['is_active' => false]);
        $this->actingAs($ctx['manager'])
            ->postJson("/procurement/purchase-orders/{$po->id}/approve")
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['items']);
    }

    public function test_cancel_draft_cancel_approved_po_and_close_short_rules(): void
    {
        $ctx = $this->seedProcurementContext();

        $createPo = function (int $qty = 10) use ($ctx): PurchaseOrder {
            $this->actingAs($ctx['purchasing'])
                ->post('/procurement/purchase-orders', [
                    'supplier_id' => $ctx['supplierA']->id,
                    'warehouse_id' => $ctx['whJkt']->id,
                    'order_date' => '2026-12-27',
                    'tax_rate' => '11.00',
                    'items' => [
                        ['product_id' => $ctx['productA']->id, 'ordered_qty' => $qty, 'unit_price' => '100000.00'],
                    ],
                ])
                ->assertRedirect();

            return PurchaseOrder::query()->latest('id')->firstOrFail();
        };

        // cancel-draft works on draft (reason optional)
        $draftPo = $createPo();
        $this->actingAs($ctx['purchasing'])
            ->post("/procurement/purchase-orders/{$draftPo->id}/cancel-draft", ['cancellation_reason' => ''])
            ->assertRedirect("/procurement/purchase-orders/{$draftPo->id}");
        $this->assertSame(PurchaseOrderStatus::Cancelled, $draftPo->fresh()->status);

        // cancel-draft fails on pending_approval; cancel fails on draft/pending_approval
        $poPending = $createPo();
        $this->actingAs($ctx['purchasing'])
            ->postJson("/procurement/purchase-orders/{$poPending->id}/cancel", ['cancellation_reason' => 'Wrong status'])
            ->assertUnprocessable();

        $this->actingAs($ctx['purchasing'])
            ->post("/procurement/purchase-orders/{$poPending->id}/submit")
            ->assertRedirect();

        $this->actingAs($ctx['purchasing'])
            ->postJson("/procurement/purchase-orders/{$poPending->id}/cancel-draft")
            ->assertUnprocessable();

        // Approve -> cancel-draft fails; cancel without reason fails 422; close fails 422
        $this->actingAs($ctx['manager'])
            ->post("/procurement/purchase-orders/{$poPending->id}/approve")
            ->assertRedirect();

        $this->actingAs($ctx['purchasing'])
            ->postJson("/procurement/purchase-orders/{$poPending->id}/cancel-draft")
            ->assertUnprocessable();

        $this->actingAs($ctx['purchasing'])
            ->postJson("/procurement/purchase-orders/{$poPending->id}/cancel", ['cancellation_reason' => '   '])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['cancellation_reason']);

        $this->actingAs($ctx['purchasing'])
            ->postJson("/procurement/purchase-orders/{$poPending->id}/close", ['close_reason' => 'Cannot close approved'])
            ->assertUnprocessable();

        // Cancel approved PO with received_qty == 0 and valid reason -> cancelled
        $this->actingAs($ctx['purchasing'])
            ->post("/procurement/purchase-orders/{$poPending->id}/cancel", ['cancellation_reason' => 'Supplier out of stock'])
            ->assertRedirect("/procurement/purchase-orders/{$poPending->id}");
        $poPending->refresh();
        $this->assertSame(PurchaseOrderStatus::Cancelled, $poPending->status);
        $this->assertSame('Supplier out of stock', $poPending->cancellation_reason);

        // Approved PO with received_qty > 0 cannot be cancelled
        $poWithReceipt = $createPo(10);
        $this->actingAs($ctx['purchasing'])->post("/procurement/purchase-orders/{$poWithReceipt->id}/submit")->assertRedirect();
        $this->actingAs($ctx['manager'])->post("/procurement/purchase-orders/{$poWithReceipt->id}/approve")->assertRedirect();
        $poWithReceipt->items()->first()->update(['received_qty' => 2]);

        $this->actingAs($ctx['purchasing'])
            ->postJson("/procurement/purchase-orders/{$poWithReceipt->id}/cancel", ['cancellation_reason' => 'Attempt cancel'])
            ->assertUnprocessable();

        // Received PO cannot be closed short
        $poWithReceipt->items()->first()->update(['received_qty' => 10]);
        $poWithReceipt->update(['status' => PurchaseOrderStatus::Received]);

        $this->actingAs($ctx['purchasing'])
            ->postJson("/procurement/purchase-orders/{$poWithReceipt->id}/close", ['close_reason' => 'Already received'])
            ->assertUnprocessable();

        // Partially received PO: close without reason -> 422; with reason -> closed
        $poPartial = $createPo(10);
        $this->actingAs($ctx['purchasing'])->post("/procurement/purchase-orders/{$poPartial->id}/submit")->assertRedirect();
        $this->actingAs($ctx['manager'])->post("/procurement/purchase-orders/{$poPartial->id}/approve")->assertRedirect();
        $poPartial->items()->first()->update(['received_qty' => 6]);
        $poPartial->update(['status' => PurchaseOrderStatus::PartiallyReceived]);

        $this->actingAs($ctx['purchasing'])
            ->postJson("/procurement/purchase-orders/{$poPartial->id}/close", ['close_reason' => '  '])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['close_reason']);

        $this->actingAs($ctx['purchasing'])
            ->post("/procurement/purchase-orders/{$poPartial->id}/close", ['close_reason' => 'Remaining 4 pcs discontinued'])
            ->assertRedirect("/procurement/purchase-orders/{$poPartial->id}");

        $poPartial->refresh();
        $this->assertSame(PurchaseOrderStatus::Closed, $poPartial->status);
        $this->assertSame('Remaining 4 pcs discontinued', $poPartial->close_reason);
        $this->assertSame($ctx['purchasing']->id, $poPartial->closed_by);
        $this->assertNotNull($poPartial->closed_at);

        $events = Activity::query()
            ->where('log_name', 'PurchaseOrder')
            ->pluck('event')
            ->all();
        $this->assertContains('cancelled_draft', $events);
        $this->assertContains('cancelled', $events);
        $this->assertContains('closed', $events);
    }

    public function test_warehouse_scoping_post_approval_visibility_date_validation_and_no_delete_route(): void
    {
        $ctx = $this->seedProcurementContext();

        $makePo = function (Warehouse $warehouse, PurchaseOrderStatus $status, string $poNumber) use ($ctx): PurchaseOrder {
            $po = PurchaseOrder::query()->create([
                'po_number' => $poNumber,
                'supplier_id' => $ctx['supplierA']->id,
                'warehouse_id' => $warehouse->id,
                'order_date' => '2026-12-27',
                'payment_terms_days' => 30,
                'tax_rate' => '11.00',
                'subtotal' => '100000.00',
                'tax_amount' => '11000.00',
                'grand_total' => '111000.00',
                'status' => $status,
                'created_by' => $ctx['purchasing']->id,
            ]);

            PurchaseOrderItem::query()->create([
                'purchase_order_id' => $po->id,
                'product_id' => $ctx['productA']->id,
                'ordered_qty' => 1,
                'received_qty' => in_array($status, [PurchaseOrderStatus::PartiallyReceived, PurchaseOrderStatus::Closed], true) ? 1 : 0,
                'unit_price' => '100000.00',
                'line_total' => '100000.00',
            ]);

            return $po;
        };

        $jktDraft = $makePo($ctx['whJkt'], PurchaseOrderStatus::Draft, 'PO-20261227-1001');
        $jktPending = $makePo($ctx['whJkt'], PurchaseOrderStatus::PendingApproval, 'PO-20261227-1002');
        $jktRejected = $makePo($ctx['whJkt'], PurchaseOrderStatus::Rejected, 'PO-20261227-1003');
        $jktCancelled = $makePo($ctx['whJkt'], PurchaseOrderStatus::Cancelled, 'PO-20261227-1004');
        $jktApproved = $makePo($ctx['whJkt'], PurchaseOrderStatus::Approved, 'PO-20261227-1005');
        $jktPartial = $makePo($ctx['whJkt'], PurchaseOrderStatus::PartiallyReceived, 'PO-20261227-1006');
        $jktReceived = $makePo($ctx['whJkt'], PurchaseOrderStatus::Received, 'PO-20261227-1007');
        $jktClosed = $makePo($ctx['whJkt'], PurchaseOrderStatus::Closed, 'PO-20261227-1008');
        $sbyApproved = $makePo($ctx['whSby'], PurchaseOrderStatus::Approved, 'PO-20261227-1009');

        // WH-JKT-01 scoped Warehouse staff (purchase-orders.view only) sees ONLY the 4 post-approval WH-JKT-01 POs
        $this->actingAs($ctx['warehouseJkt'])
            ->get('/procurement/purchase-orders')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('procurement/purchase-orders/Index')
                ->has('purchaseOrders.data', 4)
                ->where('purchaseOrders.data', function ($rows) use ($jktApproved, $jktPartial, $jktReceived, $jktClosed): bool {
                    $ids = collect($rows)->pluck('id')->sort()->values()->all();
                    $expected = collect([$jktApproved->id, $jktPartial->id, $jktReceived->id, $jktClosed->id])->sort()->values()->all();

                    return $ids === $expected;
                }));

        // Allowed show pages return 200
        $this->actingAs($ctx['warehouseJkt'])
            ->get("/procurement/purchase-orders/{$jktApproved->id}")
            ->assertOk();

        // Hidden pre-approval / rejected / cancelled / out-of-scope POs return 403 on show
        foreach ([$jktDraft, $jktPending, $jktRejected, $jktCancelled, $sbyApproved] as $hiddenPo) {
            $this->actingAs($ctx['warehouseJkt'])
                ->get("/procurement/purchase-orders/{$hiddenPo->id}")
                ->assertForbidden();
        }

        // Out-of-scope ?warehouse_id={whSbyId} returns 403
        $this->actingAs($ctx['warehouseJkt'])
            ->get("/procurement/purchase-orders?warehouse_id={$ctx['whSby']->id}")
            ->assertForbidden();

        // Invalid date_from values and inverted date range return 422
        foreach (['0000-01-01', '2026-02-31', 'not-a-date'] as $badDate) {
            $this->actingAs($ctx['purchasing'])
                ->getJson('/procurement/purchase-orders?date_from='.urlencode($badDate))
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['date_from']);
        }

        $this->actingAs($ctx['purchasing'])
            ->getJson('/procurement/purchase-orders?date_from=2026-12-28&date_to=2026-12-20')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['date_to']);

        // DELETE /procurement/purchase-orders/{po} returns 404/405
        $deleteResponse = $this->actingAs($ctx['purchasing'])
            ->delete("/procurement/purchase-orders/{$jktDraft->id}");
        $this->assertContains($deleteResponse->getStatusCode(), [404, 405]);
    }

    public function test_decimal_15_2_overflow_guards_on_create_and_update(): void
    {
        $ctx = $this->seedProcurementContext();

        // Single-line line_total overflow (ordered_qty = 2 * 9999999999999.99) -> 422, not 500
        $this->actingAs($ctx['purchasing'])
            ->postJson('/procurement/purchase-orders', [
                'supplier_id' => $ctx['supplierA']->id,
                'warehouse_id' => $ctx['whJkt']->id,
                'order_date' => '2026-12-27',
                'tax_rate' => '0.00',
                'items' => [
                    ['product_id' => $ctx['productA']->id, 'ordered_qty' => 2, 'unit_price' => '9999999999999.99'],
                ],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['items.0.unit_price', 'items']);

        // Multi-line subtotal overflow (6T + 6T = 12T > 9,999,999,999,999.99) -> 422
        $this->actingAs($ctx['purchasing'])
            ->postJson('/procurement/purchase-orders', [
                'supplier_id' => $ctx['supplierA']->id,
                'warehouse_id' => $ctx['whJkt']->id,
                'order_date' => '2026-12-27',
                'tax_rate' => '0.00',
                'items' => [
                    ['product_id' => $ctx['productA']->id, 'ordered_qty' => 1, 'unit_price' => '6000000000000.00'],
                    ['product_id' => $ctx['productB']->id, 'ordered_qty' => 1, 'unit_price' => '6000000000000.00'],
                ],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['items']);

        // Grand total overflow via tax_rate = 100.00 (subtotal = 6T, tax = 6T, grand_total = 12T) -> 422
        $this->actingAs($ctx['purchasing'])
            ->postJson('/procurement/purchase-orders', [
                'supplier_id' => $ctx['supplierA']->id,
                'warehouse_id' => $ctx['whJkt']->id,
                'order_date' => '2026-12-27',
                'tax_rate' => '100.00',
                'items' => [
                    ['product_id' => $ctx['productA']->id, 'ordered_qty' => 1, 'unit_price' => '6000000000000.00'],
                ],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['items']);

        $this->assertSame(0, PurchaseOrder::query()->count());

        // Valid draft PO at exact max boundary succeeds
        $this->actingAs($ctx['purchasing'])
            ->post('/procurement/purchase-orders', [
                'supplier_id' => $ctx['supplierA']->id,
                'warehouse_id' => $ctx['whJkt']->id,
                'order_date' => '2026-12-27',
                'tax_rate' => '0.00',
                'items' => [
                    ['product_id' => $ctx['productA']->id, 'ordered_qty' => 1, 'unit_price' => '9999999999999.99'],
                ],
            ])
            ->assertRedirect();

        $po = PurchaseOrder::query()->firstOrFail();
        $this->assertSame('9999999999999.99', (string) $po->grand_total);

        // Updating draft to overflow grand_total via tax_rate = 100.00 -> 422 and leaves draft unchanged
        $this->actingAs($ctx['purchasing'])
            ->putJson("/procurement/purchase-orders/{$po->id}", [
                'supplier_id' => $ctx['supplierA']->id,
                'warehouse_id' => $ctx['whJkt']->id,
                'order_date' => '2026-12-27',
                'tax_rate' => '100.00',
                'items' => [
                    ['product_id' => $ctx['productA']->id, 'ordered_qty' => 1, 'unit_price' => '6000000000000.00'],
                ],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['items']);

        $this->assertSame('9999999999999.99', (string) $po->fresh()->grand_total);
        $this->assertSame('0.00', (string) $po->fresh()->tax_rate);
    }
}
