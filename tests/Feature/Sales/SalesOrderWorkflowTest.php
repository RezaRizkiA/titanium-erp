<?php

namespace Tests\Feature\Sales;

use App\Enums\SalesOrderStatus;
use App\Enums\SystemRole;
use App\Models\Category;
use App\Models\Customer;
use App\Models\InventoryStock;
use App\Models\Product;
use App\Models\SalesOrder;
use App\Models\SalesOrderItem;
use App\Models\Uom;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Sales\CustomerCreditService;
use App\Services\Sales\SalesOrderService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class SalesOrderWorkflowTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array{
     *     whJkt: Warehouse,
     *     whSby: Warehouse,
     *     customerCredit: Customer,
     *     customerCod: Customer,
     *     productA: Product,
     *     productB: Product,
     *     sales: User,
     *     manager: User,
     *     finance: User,
     *     warehouseJkt: User
     * }
     */
    private function seedSalesContext(): array
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $whJkt = Warehouse::factory()->create(['code' => 'WH-JKT-01', 'name' => 'Jakarta Central']);
        $whSby = Warehouse::factory()->create(['code' => 'WH-SBY-01', 'name' => 'Surabaya Hub']);

        $customerCredit = Customer::factory()->withCredit(1000000.00, 30)->create([
            'code' => 'CUST-CRD-01',
            'name' => 'PT Mitra Bangun Jaya',
            'is_active' => true,
        ]);

        $customerCod = Customer::factory()->cod()->create([
            'code' => 'CUST-COD-01',
            'name' => 'CV Sinar Abadi',
            'is_active' => true,
        ]);

        $category = Category::factory()->create();
        $uom = Uom::factory()->create(['code' => 'PCS', 'name' => 'Pieces']);

        $productA = Product::factory()->create([
            'sku' => 'SKU-SO-A',
            'name' => 'Hollow Steel Pipe',
            'category_id' => $category->id,
            'uom_id' => $uom->id,
            'purchase_price' => '80000.00',
            'selling_price' => '100000.00',
            'is_active' => true,
        ]);

        $productB = Product::factory()->create([
            'sku' => 'SKU-SO-B',
            'name' => 'Welding Electrode Box',
            'category_id' => $category->id,
            'uom_id' => $uom->id,
            'purchase_price' => '40000.00',
            'selling_price' => '50000.00',
            'is_active' => true,
        ]);

        InventoryStock::query()->create([
            'warehouse_id' => $whJkt->id,
            'product_id' => $productA->id,
            'qty_on_hand' => 10,
            'average_cost' => '80000.00',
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
            'name' => 'Budi Warehouse',
            'is_active' => true,
            'has_all_warehouse_access' => false,
        ]);
        $warehouseJkt->assignRole(SystemRole::Warehouse->value);
        $warehouseJkt->warehouses()->sync([$whJkt->id]);

        return compact(
            'whJkt',
            'whSby',
            'customerCredit',
            'customerCod',
            'productA',
            'productB',
            'sales',
            'manager',
            'finance',
            'warehouseJkt',
        );
    }

    public function test_so_draft_auto_confirm_credit_limit_escalation_override_and_reject(): void
    {
        $ctx = $this->seedSalesContext();

        // Direct unit check on bcmath half-up rounding: 0.50 * 11% = 0.055 -> 0.06
        $rounding = SalesOrderService::calculateTotals(
            [['ordered_qty' => 1, 'unit_price' => '0.50']],
            '11.00',
        );
        $this->assertSame('0.50', $rounding['subtotal']);
        $this->assertSame('0.06', $rounding['tax_amount']);
        $this->assertSame('0.56', $rounding['grand_total']);
        $this->assertSame('0.50', $rounding['lines'][0]['line_total']);

        // SO-1: subtotal = 600,000.00, tax = 11%, grand_total = 666,000.00 (within 1,000,000.00 limit)
        $this->actingAs($ctx['sales'])
            ->withServerVariables(['REMOTE_ADDR' => '10.20.30.40', 'HTTP_USER_AGENT' => 'TitaniumSalesTest/1.0'])
            ->post('/sales/sales-orders', [
                'customer_id' => $ctx['customerCredit']->id,
                'warehouse_id' => $ctx['whJkt']->id,
                'customer_po_number' => 'CPO-2026-001',
                'order_date' => '2026-12-28',
                'expected_delivery_date' => '2026-12-30',
                'tax_rate' => '11.00',
                'notes' => 'First B2B order',
                'items' => [
                    ['product_id' => $ctx['productA']->id, 'ordered_qty' => 5, 'unit_price' => '100000.00', 'notes' => 'Main bundle'],
                    ['product_id' => $ctx['productB']->id, 'ordered_qty' => 2, 'unit_price' => '50000.00', 'notes' => ''],
                ],
            ])
            ->assertRedirect();

        $so1 = SalesOrder::query()->firstOrFail();
        $this->assertMatchesRegularExpression('/^SO-\d{8}-0001$/', $so1->so_number);
        $this->assertSame(SalesOrderStatus::Draft, $so1->status);
        $this->assertSame('CPO-2026-001', $so1->customer_po_number);
        $this->assertSame(30, $so1->payment_terms_days);
        $this->assertSame('600000.00', (string) $so1->subtotal);
        $this->assertSame('66000.00', (string) $so1->tax_amount);
        $this->assertSame('666000.00', (string) $so1->grand_total);
        $this->assertCount(2, $so1->items);

        // Update SO-1 draft to trigger 'updated' audit log while keeping grand_total = 666,000.00
        $this->actingAs($ctx['sales'])
            ->put("/sales/sales-orders/{$so1->id}", [
                'customer_id' => $ctx['customerCredit']->id,
                'warehouse_id' => $ctx['whJkt']->id,
                'customer_po_number' => 'CPO-2026-001-REV',
                'order_date' => '2026-12-28',
                'expected_delivery_date' => '2026-12-31',
                'tax_rate' => '11.00',
                'notes' => 'Updated note',
                'items' => [
                    ['product_id' => $ctx['productA']->id, 'ordered_qty' => 6, 'unit_price' => '100000.00', 'notes' => 'Adjusted qty'],
                ],
            ])
            ->assertRedirect("/sales/sales-orders/{$so1->id}");

        $so1->refresh();
        $this->assertSame('CPO-2026-001-REV', $so1->customer_po_number);
        $this->assertSame('666000.00', (string) $so1->grand_total);

        // Confirm SO-1 -> auto-confirms ('confirmed') and saves snapshots
        $this->actingAs($ctx['sales'])
            ->post("/sales/sales-orders/{$so1->id}/confirm")
            ->assertRedirect("/sales/sales-orders/{$so1->id}");

        $so1->refresh();
        $this->assertSame(SalesOrderStatus::Confirmed, $so1->status);
        $this->assertSame('1000000.00', (string) $so1->credit_limit_snapshot);
        $this->assertSame('666000.00', (string) $so1->credit_exposure_snapshot);
        $this->assertSame([], $so1->credit_check_triggers);
        $this->assertSame($ctx['sales']->id, $so1->submitted_by);
        $this->assertNotNull($so1->submitted_at);
        $this->assertSame($ctx['sales']->id, $so1->confirmed_by);
        $this->assertNotNull($so1->confirmed_at);

        // Confirm excludes self ($excludeSalesOrderId) so re-evaluating SO-1 does not double-count
        $creditService = app(CustomerCreditService::class);
        $evalExcludingSelf = $creditService->evaluate($ctx['customerCredit'], '666000.00', $so1->id);
        $this->assertSame('0.00', $evalExcludingSelf['unbilled_active_so']);
        $this->assertSame('0.00', $evalExcludingSelf['current_exposure']);
        $this->assertSame('666000.00', $evalExcludingSelf['projected_exposure']);
        $this->assertTrue($evalExcludingSelf['can_auto_confirm']);
        $this->assertSame([], $evalExcludingSelf['triggers']);

        // SO-2: subtotal = 500,000.00, tax = 11%, grand_total = 555,000.00
        // Projected exposure = 666,000.00 + 555,000.00 = 1,221,000.00 > 1,000,000.00 -> pending_credit_approval
        $this->actingAs($ctx['sales'])
            ->post('/sales/sales-orders', [
                'customer_id' => $ctx['customerCredit']->id,
                'warehouse_id' => $ctx['whJkt']->id,
                'customer_po_number' => 'CPO-2026-002',
                'order_date' => '2026-12-28',
                'tax_rate' => '11.00',
                'items' => [
                    ['product_id' => $ctx['productA']->id, 'ordered_qty' => 5, 'unit_price' => '100000.00'],
                ],
            ])
            ->assertRedirect();

        $so2 = SalesOrder::query()->whereKeyNot($so1->id)->firstOrFail();
        $this->assertSame('555000.00', (string) $so2->grand_total);

        $this->actingAs($ctx['sales'])
            ->post("/sales/sales-orders/{$so2->id}/confirm")
            ->assertRedirect("/sales/sales-orders/{$so2->id}");

        $so2->refresh();
        $this->assertSame(SalesOrderStatus::PendingCreditApproval, $so2->status);
        $this->assertSame(['over_credit_limit'], $so2->credit_check_triggers);
        $this->assertSame('1000000.00', (string) $so2->credit_limit_snapshot);
        $this->assertSame('1221000.00', (string) $so2->credit_exposure_snapshot);
        $this->assertNull($so2->confirmed_at);

        // Sales POST /approve-credit -> 403
        $this->actingAs($ctx['sales'])
            ->post("/sales/sales-orders/{$so2->id}/approve-credit", ['credit_override_reason' => 'Trust customer'])
            ->assertForbidden();

        // Operational Manager POST /approve-credit without reason -> 422
        $this->actingAs($ctx['manager'])
            ->postJson("/sales/sales-orders/{$so2->id}/approve-credit", ['credit_override_reason' => '   '])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['credit_override_reason']);

        // Finance POST /approve-credit with reason -> confirmed with override reason & updated snapshots
        $this->actingAs($ctx['finance'])
            ->post("/sales/sales-orders/{$so2->id}/approve-credit", ['credit_override_reason' => 'Director approved temporary credit line'])
            ->assertRedirect("/sales/sales-orders/{$so2->id}");

        $so2->refresh();
        $this->assertSame(SalesOrderStatus::Confirmed, $so2->status);
        $this->assertSame($ctx['finance']->id, $so2->credit_approved_by);
        $this->assertNotNull($so2->credit_approved_at);
        $this->assertSame('Director approved temporary credit line', $so2->credit_override_reason);
        $this->assertSame($ctx['finance']->id, $so2->confirmed_by);
        $this->assertNotNull($so2->confirmed_at);
        $this->assertSame('1000000.00', (string) $so2->credit_limit_snapshot);
        $this->assertSame('1221000.00', (string) $so2->credit_exposure_snapshot);
        $this->assertSame(['over_credit_limit'], $so2->credit_check_triggers);

        // SO-3: Confirm escalates (now exposure is 1,221,000.00), then reject credit
        $this->actingAs($ctx['sales'])
            ->post('/sales/sales-orders', [
                'customer_id' => $ctx['customerCredit']->id,
                'warehouse_id' => $ctx['whJkt']->id,
                'order_date' => '2026-12-28',
                'tax_rate' => '11.00',
                'items' => [
                    ['product_id' => $ctx['productB']->id, 'ordered_qty' => 2, 'unit_price' => '50000.00'],
                ],
            ])
            ->assertRedirect();

        $so3 = SalesOrder::query()->latest('id')->firstOrFail();
        $this->actingAs($ctx['sales'])
            ->post("/sales/sales-orders/{$so3->id}/confirm")
            ->assertRedirect("/sales/sales-orders/{$so3->id}");
        $this->assertSame(SalesOrderStatus::PendingCreditApproval, $so3->fresh()->status);

        // Reject credit without reason -> 422
        $this->actingAs($ctx['finance'])
            ->postJson("/sales/sales-orders/{$so3->id}/reject-credit", ['rejection_reason' => '  '])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['rejection_reason']);

        // Reject credit with reason -> terminal 'rejected'
        $this->actingAs($ctx['finance'])
            ->post("/sales/sales-orders/{$so3->id}/reject-credit", ['rejection_reason' => 'Credit limit exhausted'])
            ->assertRedirect("/sales/sales-orders/{$so3->id}");

        $so3->refresh();
        $this->assertSame(SalesOrderStatus::Rejected, $so3->status);
        $this->assertSame($ctx['finance']->id, $so3->rejected_by);
        $this->assertNotNull($so3->rejected_at);
        $this->assertSame('Credit limit exhausted', $so3->rejection_reason);

        // Rejected SO is terminal
        $this->actingAs($ctx['sales'])
            ->postJson("/sales/sales-orders/{$so3->id}/confirm")
            ->assertUnprocessable();
        $this->actingAs($ctx['finance'])
            ->postJson("/sales/sales-orders/{$so3->id}/approve-credit", ['credit_override_reason' => 'Too late'])
            ->assertUnprocessable();

        // SO-4: Cancel draft to verify cancelled_draft event
        $this->actingAs($ctx['sales'])
            ->post('/sales/sales-orders', [
                'customer_id' => $ctx['customerCod']->id,
                'warehouse_id' => $ctx['whJkt']->id,
                'order_date' => '2026-12-28',
                'tax_rate' => '11.00',
                'items' => [
                    ['product_id' => $ctx['productB']->id, 'ordered_qty' => 1, 'unit_price' => '50000.00'],
                ],
            ])
            ->assertRedirect();

        $so4 = SalesOrder::query()->latest('id')->firstOrFail();
        $this->actingAs($ctx['sales'])
            ->post("/sales/sales-orders/{$so4->id}/cancel-draft", ['cancellation_reason' => 'Customer withdrew inquiry'])
            ->assertRedirect("/sales/sales-orders/{$so4->id}");

        $this->assertSame(SalesOrderStatus::Cancelled, $so4->fresh()->status);
        $this->assertSame('Customer withdrew inquiry', $so4->fresh()->cancellation_reason);

        // Forensic SalesOrder audit logs recorded for all lifecycle events
        $events = Activity::query()
            ->where('log_name', 'SalesOrder')
            ->pluck('event')
            ->all();

        foreach (['created', 'updated', 'confirmed', 'pending_credit_approval', 'credit_approved', 'credit_rejected', 'cancelled_draft'] as $expectedEvent) {
            $this->assertContains($expectedEvent, $events, "Missing SalesOrder audit event: {$expectedEvent}");
        }

        $createdLog = Activity::query()
            ->where('log_name', 'SalesOrder')
            ->where('event', 'created')
            ->where('subject_id', $so1->id)
            ->firstOrFail();

        $this->assertSame($ctx['sales']->id, $createdLog->causer_id);
        $this->assertSame('10.20.30.40', $createdLog->properties->get('ip_address'));
        $this->assertSame('TitaniumSalesTest/1.0', $createdLog->properties->get('user_agent'));
    }

    public function test_so_payment_terms_snapshot_positive_pricing_overflow_guard_and_master_deactivation(): void
    {
        $ctx = $this->seedSalesContext();

        // Create Draft with customerCredit (payment_terms_days=30) and optional customer_po_number
        $this->actingAs($ctx['sales'])
            ->post('/sales/sales-orders', [
                'customer_id' => $ctx['customerCredit']->id,
                'warehouse_id' => $ctx['whJkt']->id,
                'customer_po_number' => 'SHARED-CPO-01',
                'order_date' => '2026-12-28',
                'tax_rate' => '11.00',
                'items' => [
                    ['product_id' => $ctx['productA']->id, 'ordered_qty' => 2, 'unit_price' => '100000.00'],
                ],
            ])
            ->assertRedirect();

        $so = SalesOrder::query()->firstOrFail();
        $this->assertSame(30, $so->payment_terms_days);

        // customer_po_number is optional and non-unique across SOs
        $this->actingAs($ctx['sales'])
            ->post('/sales/sales-orders', [
                'customer_id' => $ctx['customerCredit']->id,
                'warehouse_id' => $ctx['whJkt']->id,
                'customer_po_number' => 'SHARED-CPO-01',
                'order_date' => '2026-12-28',
                'tax_rate' => '0.00',
                'items' => [
                    ['product_id' => $ctx['productB']->id, 'ordered_qty' => 1, 'unit_price' => '50000.00'],
                ],
            ])
            ->assertRedirect();

        $this->actingAs($ctx['sales'])
            ->post('/sales/sales-orders', [
                'customer_id' => $ctx['customerCod']->id,
                'warehouse_id' => $ctx['whJkt']->id,
                'order_date' => '2026-12-28',
                'tax_rate' => '0.00',
                'items' => [
                    ['product_id' => $ctx['productB']->id, 'ordered_qty' => 1, 'unit_price' => '50000.00'],
                ],
            ])
            ->assertRedirect();

        $this->assertSame(3, SalesOrder::query()->count());

        // Updating customer.payment_terms_days after Draft creation does NOT mutate existing SO snapshot
        $ctx['customerCredit']->update(['payment_terms_days' => 60]);
        $this->assertSame(30, $so->fresh()->payment_terms_days);

        // Editing Draft with SAME customer_id preserves snapshot (30)
        $this->actingAs($ctx['sales'])
            ->put("/sales/sales-orders/{$so->id}", [
                'customer_id' => $ctx['customerCredit']->id,
                'warehouse_id' => $ctx['whJkt']->id,
                'order_date' => '2026-12-28',
                'tax_rate' => '11.00',
                'items' => [
                    ['product_id' => $ctx['productA']->id, 'ordered_qty' => 3, 'unit_price' => '100000.00'],
                ],
            ])
            ->assertRedirect("/sales/sales-orders/{$so->id}");

        $this->assertSame(30, $so->fresh()->payment_terms_days);

        // Editing Draft with DIFFERENT customer_id refreshes snapshot to customerCod (0)
        $this->actingAs($ctx['sales'])
            ->put("/sales/sales-orders/{$so->id}", [
                'customer_id' => $ctx['customerCod']->id,
                'warehouse_id' => $ctx['whJkt']->id,
                'order_date' => '2026-12-28',
                'tax_rate' => '11.00',
                'items' => [
                    ['product_id' => $ctx['productA']->id, 'ordered_qty' => 3, 'unit_price' => '100000.00'],
                ],
            ])
            ->assertRedirect("/sales/sales-orders/{$so->id}");

        $this->assertSame(0, $so->fresh()->payment_terms_days);

        // Switch back to customerCredit (now 60)
        $this->actingAs($ctx['sales'])
            ->put("/sales/sales-orders/{$so->id}", [
                'customer_id' => $ctx['customerCredit']->id,
                'warehouse_id' => $ctx['whJkt']->id,
                'order_date' => '2026-12-28',
                'tax_rate' => '11.00',
                'items' => [
                    ['product_id' => $ctx['productA']->id, 'ordered_qty' => 3, 'unit_price' => '100000.00'],
                ],
            ])
            ->assertRedirect("/sales/sales-orders/{$so->id}");

        $this->assertSame(60, $so->fresh()->payment_terms_days);

        // unit_price <= 0 -> 422
        foreach (['0.00', '-100.00'] as $badPrice) {
            $this->actingAs($ctx['sales'])
                ->postJson('/sales/sales-orders', [
                    'customer_id' => $ctx['customerCredit']->id,
                    'warehouse_id' => $ctx['whJkt']->id,
                    'order_date' => '2026-12-28',
                    'tax_rate' => '11.00',
                    'items' => [
                        ['product_id' => $ctx['productA']->id, 'ordered_qty' => 1, 'unit_price' => $badPrice],
                    ],
                ])
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['items.0.unit_price']);
        }

        // tax_rate outside 0..100 -> 422
        foreach (['-1', '100.01'] as $badTax) {
            $this->actingAs($ctx['sales'])
                ->postJson('/sales/sales-orders', [
                    'customer_id' => $ctx['customerCredit']->id,
                    'warehouse_id' => $ctx['whJkt']->id,
                    'order_date' => '2026-12-28',
                    'tax_rate' => $badTax,
                    'items' => [
                        ['product_id' => $ctx['productA']->id, 'ordered_qty' => 1, 'unit_price' => '10000.00'],
                    ],
                ])
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['tax_rate']);
        }

        // Duplicate product_id -> 422
        $this->actingAs($ctx['sales'])
            ->postJson('/sales/sales-orders', [
                'customer_id' => $ctx['customerCredit']->id,
                'warehouse_id' => $ctx['whJkt']->id,
                'order_date' => '2026-12-28',
                'tax_rate' => '11.00',
                'items' => [
                    ['product_id' => $ctx['productA']->id, 'ordered_qty' => 1, 'unit_price' => '10000.00'],
                    ['product_id' => $ctx['productA']->id, 'ordered_qty' => 2, 'unit_price' => '10000.00'],
                ],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['items.0.product_id', 'items.1.product_id']);

        // grand_total > 9999999999999.99 -> 422 (via tax_rate = 100%)
        $this->actingAs($ctx['sales'])
            ->postJson('/sales/sales-orders', [
                'customer_id' => $ctx['customerCredit']->id,
                'warehouse_id' => $ctx['whJkt']->id,
                'order_date' => '2026-12-28',
                'tax_rate' => '100.00',
                'items' => [
                    ['product_id' => $ctx['productA']->id, 'ordered_qty' => 1, 'unit_price' => '6000000000000.00'],
                ],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['items']);

        // PostgreSQL CHECK constraint rejects unit_price = 0.00 directly
        $constraintFailed = false;
        try {
            DB::transaction(function () use ($so, $ctx): void {
                SalesOrderItem::query()->create([
                    'sales_order_id' => $so->id,
                    'product_id' => $ctx['productB']->id,
                    'ordered_qty' => 1,
                    'delivered_qty' => 0,
                    'unit_price' => '0.00',
                    'line_total' => '10.00',
                ]);
            });
        } catch (QueryException) {
            $constraintFailed = true;
        }
        $this->assertTrue($constraintFailed, 'Expected PostgreSQL CHECK constraint to reject unit_price = 0.00.');

        // Deactivating customer or product after Draft makes POST /confirm fail 422
        $ctx['customerCredit']->update(['is_active' => false]);
        $this->actingAs($ctx['sales'])
            ->postJson("/sales/sales-orders/{$so->id}/confirm")
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['customer_id']);

        $ctx['customerCredit']->update(['is_active' => true]);
        $ctx['productA']->update(['is_active' => false]);
        $this->actingAs($ctx['sales'])
            ->postJson("/sales/sales-orders/{$so->id}/confirm")
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['items']);

        // Re-activate product, set low credit limit to escalate to pending_credit_approval
        $ctx['productA']->update(['is_active' => true]);
        $ctx['customerCredit']->update(['credit_limit' => '100000.00']);

        $this->actingAs($ctx['sales'])
            ->post("/sales/sales-orders/{$so->id}/confirm")
            ->assertRedirect("/sales/sales-orders/{$so->id}");
        $this->assertSame(SalesOrderStatus::PendingCreditApproval, $so->fresh()->status);

        // Deactivating customer or product after escalation makes POST /approve-credit fail 422
        $ctx['customerCredit']->update(['is_active' => false]);
        $this->actingAs($ctx['finance'])
            ->postJson("/sales/sales-orders/{$so->id}/approve-credit", ['credit_override_reason' => 'Override test'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['customer_id']);

        $ctx['customerCredit']->update(['is_active' => true]);
        $ctx['productA']->update(['is_active' => false]);
        $this->actingAs($ctx['finance'])
            ->postJson("/sales/sales-orders/{$so->id}/approve-credit", ['credit_override_reason' => 'Override test'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['items']);
    }

    public function test_warehouse_scoping_ready_to_deliver_alias_date_validation_and_no_delete_route(): void
    {
        $ctx = $this->seedSalesContext();

        $makeSo = function (Warehouse $warehouse, SalesOrderStatus $status, string $soNumber, ?string $customerPo = null) use ($ctx): SalesOrder {
            $deliveredQty = match ($status) {
                SalesOrderStatus::PartiallyDelivered, SalesOrderStatus::Closed => 1,
                SalesOrderStatus::Delivered => 2,
                default => 0,
            };

            $so = SalesOrder::query()->create([
                'so_number' => $soNumber,
                'customer_id' => $ctx['customerCredit']->id,
                'warehouse_id' => $warehouse->id,
                'customer_po_number' => $customerPo,
                'order_date' => '2026-12-28',
                'payment_terms_days' => 30,
                'tax_rate' => '11.00',
                'subtotal' => '200000.00',
                'tax_amount' => '22000.00',
                'grand_total' => '222000.00',
                'status' => $status,
                'created_by' => $ctx['sales']->id,
            ]);

            SalesOrderItem::query()->create([
                'sales_order_id' => $so->id,
                'product_id' => $ctx['productA']->id,
                'ordered_qty' => 2,
                'delivered_qty' => $deliveredQty,
                'unit_price' => '100000.00',
                'line_total' => '200000.00',
            ]);

            return $so;
        };

        $jktDraft = $makeSo($ctx['whJkt'], SalesOrderStatus::Draft, 'SO-20261228-1001');
        $jktPending = $makeSo($ctx['whJkt'], SalesOrderStatus::PendingCreditApproval, 'SO-20261228-1002');
        $jktRejected = $makeSo($ctx['whJkt'], SalesOrderStatus::Rejected, 'SO-20261228-1003');
        $jktCancelled = $makeSo($ctx['whJkt'], SalesOrderStatus::Cancelled, 'SO-20261228-1004');
        $jktConfirmed = $makeSo($ctx['whJkt'], SalesOrderStatus::Confirmed, 'SO-20261228-1005', 'PO-SEARCH-99');
        $jktPartial = $makeSo($ctx['whJkt'], SalesOrderStatus::PartiallyDelivered, 'SO-20261228-1006');
        $jktDelivered = $makeSo($ctx['whJkt'], SalesOrderStatus::Delivered, 'SO-20261228-1007');
        $jktClosed = $makeSo($ctx['whJkt'], SalesOrderStatus::Closed, 'SO-20261228-1008');
        $sbyConfirmed = $makeSo($ctx['whSby'], SalesOrderStatus::Confirmed, 'SO-20261228-1009');

        // WH-JKT-01-scoped Warehouse user (sales-orders.view only) sees ONLY WH-JKT-01 post-confirm SOs
        $this->actingAs($ctx['warehouseJkt'])
            ->get('/sales/sales-orders')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('sales/sales-orders/Index')
                ->has('salesOrders.data', 4)
                ->where('salesOrders.data', function ($rows) use ($jktConfirmed, $jktPartial, $jktDelivered, $jktClosed): bool {
                    $ids = collect($rows)->pluck('id')->sort()->values()->all();
                    $expected = collect([$jktConfirmed->id, $jktPartial->id, $jktDelivered->id, $jktClosed->id])->sort()->values()->all();

                    return $ids === $expected;
                }));

        // Allowed show page returns 200
        $this->actingAs($ctx['warehouseJkt'])
            ->get("/sales/sales-orders/{$jktConfirmed->id}")
            ->assertOk();

        // Hidden draft / pending_credit_approval / rejected / cancelled / out-of-scope SOs return 403 on show
        foreach ([$jktDraft, $jktPending, $jktRejected, $jktCancelled, $sbyConfirmed] as $hiddenSo) {
            $this->actingAs($ctx['warehouseJkt'])
                ->get("/sales/sales-orders/{$hiddenSo->id}")
                ->assertForbidden();
        }

        // ?status=ready_to_deliver returns confirmed + partially_delivered SOs
        $this->actingAs($ctx['warehouseJkt'])
            ->get('/sales/sales-orders?status=ready_to_deliver')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('sales/sales-orders/Index')
                ->where('filters.status', 'ready_to_deliver')
                ->has('salesOrders.data', 2)
                ->where('salesOrders.data', function ($rows) use ($jktConfirmed, $jktPartial): bool {
                    $ids = collect($rows)->pluck('id')->sort()->values()->all();
                    $expected = collect([$jktConfirmed->id, $jktPartial->id])->sort()->values()->all();

                    return $ids === $expected;
                }));

        // Search by customer_po_number works
        $this->actingAs($ctx['sales'])
            ->get('/sales/sales-orders?search=po-search-99')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('salesOrders.data', 1)
                ->where('salesOrders.data.0.id', $jktConfirmed->id));

        // Out-of-scope ?warehouse_id={whSbyId} returns 403
        $this->actingAs($ctx['warehouseJkt'])
            ->get("/sales/sales-orders?warehouse_id={$ctx['whSby']->id}")
            ->assertForbidden();

        // Invalid date_from values and inverted date range return 422
        foreach (['0000-01-01', '2026-02-31', 'not-a-date'] as $badDate) {
            $this->actingAs($ctx['sales'])
                ->getJson('/sales/sales-orders?date_from='.urlencode($badDate))
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['date_from']);
        }

        $this->actingAs($ctx['sales'])
            ->getJson('/sales/sales-orders?date_from=2026-12-29&date_to=2026-12-20')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['date_to']);

        // DELETE /sales/sales-orders/{so} returns 404/405
        $deleteResponse = $this->actingAs($ctx['sales'])
            ->delete("/sales/sales-orders/{$jktDraft->id}");
        $this->assertContains($deleteResponse->getStatusCode(), [404, 405]);

        // Cancel confirmed SO (delivered_qty = 0) & close short partially delivered SO rules
        $this->actingAs($ctx['sales'])
            ->postJson("/sales/sales-orders/{$jktConfirmed->id}/cancel", ['cancellation_reason' => '  '])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['cancellation_reason']);

        $this->actingAs($ctx['sales'])
            ->post("/sales/sales-orders/{$jktConfirmed->id}/cancel", ['cancellation_reason' => 'Customer cancelled order'])
            ->assertRedirect("/sales/sales-orders/{$jktConfirmed->id}");
        $this->assertSame(SalesOrderStatus::Cancelled, $jktConfirmed->fresh()->status);

        $this->actingAs($ctx['sales'])
            ->postJson("/sales/sales-orders/{$jktPartial->id}/cancel", ['cancellation_reason' => 'Already shipped'])
            ->assertUnprocessable();

        $this->actingAs($ctx['sales'])
            ->postJson("/sales/sales-orders/{$jktPartial->id}/close", ['close_reason' => '  '])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['close_reason']);

        $this->actingAs($ctx['sales'])
            ->post("/sales/sales-orders/{$jktPartial->id}/close", ['close_reason' => 'Balance cancelled by buyer'])
            ->assertRedirect("/sales/sales-orders/{$jktPartial->id}");
        $this->assertSame(SalesOrderStatus::Closed, $jktPartial->fresh()->status);
        $this->assertSame('Balance cancelled by buyer', $jktPartial->fresh()->close_reason);

        $this->actingAs($ctx['sales'])
            ->postJson("/sales/sales-orders/{$jktDelivered->id}/close", ['close_reason' => 'Already delivered'])
            ->assertUnprocessable();
    }
}
