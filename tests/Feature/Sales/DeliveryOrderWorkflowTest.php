<?php

namespace Tests\Feature\Sales;

use App\Enums\DeliveryOrderStatus;
use App\Enums\SalesOrderStatus;
use App\Enums\StockMovementType;
use App\Enums\SystemRole;
use App\Models\Category;
use App\Models\Customer;
use App\Models\DeliveryOrder;
use App\Models\InventoryStock;
use App\Models\Product;
use App\Models\SalesOrder;
use App\Models\StockMovement;
use App\Models\Uom;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Inventory\StockLedgerEntryData;
use App\Services\Inventory\StockLedgerService;
use App\Services\Sales\CustomerCreditService;
use App\Services\Sales\DeliveryOrderService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use LogicException;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

class DeliveryOrderWorkflowTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array{
     *     whJkt: Warehouse,
     *     whSby: Warehouse,
     *     customer: Customer,
     *     productA: Product,
     *     productB: Product,
     *     sales: User,
     *     manager: User,
     *     finance: User,
     *     warehouseJkt: User,
     *     warehouseSby: User
     * }
     */
    private function seedDeliveryContext(): array
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $whJkt = Warehouse::factory()->create(['code' => 'WH-JKT-01', 'name' => 'Jakarta Central']);
        $whSby = Warehouse::factory()->create(['code' => 'WH-SBY-01', 'name' => 'Surabaya Hub']);

        $customer = Customer::factory()->withCredit(10000000.00, 30)->create([
            'code' => 'CUST-DO-01',
            'name' => 'PT Nusantara Logistik',
            'address' => 'Jl. Sudirman No. 88, Jakarta Selatan',
            'is_active' => true,
        ]);

        $category = Category::factory()->create();
        $uom = Uom::factory()->create(['code' => 'PCS', 'name' => 'Pieces']);

        $productA = Product::factory()->create([
            'sku' => 'SKU-DO-A',
            'name' => 'Industrial Valve 2"',
            'category_id' => $category->id,
            'uom_id' => $uom->id,
            'purchase_price' => '100000.00',
            'selling_price' => '150000.00',
            'is_active' => true,
        ]);

        $productB = Product::factory()->create([
            'sku' => 'SKU-DO-B',
            'name' => 'Flange Gasket Kit',
            'category_id' => $category->id,
            'uom_id' => $uom->id,
            'purchase_price' => '40000.00',
            'selling_price' => '60000.00',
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

        $warehouseSby = User::factory()->create([
            'name' => 'Rini WH SBY',
            'is_active' => true,
            'has_all_warehouse_access' => false,
        ]);
        $warehouseSby->assignRole(SystemRole::Warehouse->value);
        $warehouseSby->warehouses()->sync([$whSby->id]);

        return compact(
            'whJkt',
            'whSby',
            'customer',
            'productA',
            'productB',
            'sales',
            'manager',
            'finance',
            'warehouseJkt',
            'warehouseSby',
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

    private function seedReplenishmentStock(Warehouse $warehouse, Product $product, int $qty, string $unitCost, User $actor): void
    {
        app(StockLedgerService::class)->record(new StockLedgerEntryData(
            warehouseId: $warehouse->id,
            productId: $product->id,
            movementType: StockMovementType::GoodsReceiptIn,
            quantityDelta: $qty,
            unitCost: $unitCost,
            referenceType: 'goods_receipt',
            referenceId: $product->id,
            referenceNumber: "GR-{$warehouse->code}-{$product->sku}",
            actorId: $actor->id,
            notes: 'Test stock replenishment',
        ));
    }

    private function createConfirmedSo(
        User $sales,
        Customer $customer,
        Warehouse $warehouse,
        Product $product,
        int $qty,
        string $unitPrice,
        string $taxRate = '11.00',
        ?string $customerPoNumber = null,
    ): SalesOrder {
        $this->actingAs($sales)
            ->post('/sales/sales-orders', [
                'customer_id' => $customer->id,
                'warehouse_id' => $warehouse->id,
                'customer_po_number' => $customerPoNumber,
                'order_date' => '2026-12-28',
                'tax_rate' => $taxRate,
                'items' => [
                    ['product_id' => $product->id, 'ordered_qty' => $qty, 'unit_price' => $unitPrice],
                ],
            ])
            ->assertRedirect();

        $so = SalesOrder::query()->latest('id')->firstOrFail();

        $this->actingAs($sales)
            ->post("/sales/sales-orders/{$so->id}/confirm")
            ->assertRedirect("/sales/sales-orders/{$so->id}");

        $so->refresh();
        $this->assertSame(SalesOrderStatus::Confirmed, $so->status);

        return $so->load('items');
    }

    public function test_partial_delivery_orders_post_stock_out_snapshot_cogs_and_anti_minus_guard(): void
    {
        $ctx = $this->seedDeliveryContext();
        $this->seedOpeningStock($ctx['whJkt'], $ctx['productA'], 10, '100000.00', $ctx['manager']);

        $so = $this->createConfirmedSo(
            $ctx['sales'],
            $ctx['customer'],
            $ctx['whJkt'],
            $ctx['productA'],
            12,
            '150000.00',
            '11.00',
            'CPO-DO-001',
        );
        $soItem = $so->items->firstOrFail();

        // Create DO-1 qty=6 (attempting to spoof unit_cost must be ignored)
        $this->actingAs($ctx['warehouseJkt'])
            ->withServerVariables(['REMOTE_ADDR' => '10.11.12.13', 'HTTP_USER_AGENT' => 'TitaniumDOTest/1.0'])
            ->post('/sales/delivery-orders', [
                'sales_order_id' => $so->id,
                'delivery_date' => '2026-12-28',
                'recipient_name' => 'Andi Receiving',
                'shipping_address' => 'Gudang Pelanggan Blok A',
                'vehicle_number' => 'B 1234 XYZ',
                'notes' => 'First shipment',
                'items' => [
                    [
                        'sales_order_item_id' => $soItem->id,
                        'quantity' => 6,
                        'unit_cost' => '1.00',
                        'notes' => 'Pallet 1',
                    ],
                ],
            ])
            ->assertRedirect();

        $do1 = DeliveryOrder::query()->firstOrFail();
        $this->assertMatchesRegularExpression('/^DO-\d{8}-0001$/', $do1->delivery_number);
        $this->assertSame(DeliveryOrderStatus::Draft, $do1->status);
        $this->assertSame($ctx['whJkt']->id, $do1->warehouse_id);
        $this->assertNull($do1->items()->firstOrFail()->unit_cost);

        // Post DO-1 -> stock drops 10 -> 4, unit_cost='100000.00', SO='partially_delivered', delivered_qty=6
        $this->actingAs($ctx['warehouseJkt'])
            ->post("/sales/delivery-orders/{$do1->id}/post")
            ->assertRedirect("/sales/delivery-orders/{$do1->id}");

        $do1->refresh();
        $so->refresh();
        $soItem->refresh();
        $do1Item = $do1->items()->firstOrFail();

        $this->assertSame(DeliveryOrderStatus::Posted, $do1->status);
        $this->assertSame($ctx['warehouseJkt']->id, $do1->posted_by);
        $this->assertNotNull($do1->posted_at);
        $this->assertSame('100000.00', (string) $do1Item->unit_cost);
        $this->assertSame(SalesOrderStatus::PartiallyDelivered, $so->status);
        $this->assertSame(6, $soItem->delivered_qty);

        $stock = InventoryStock::query()
            ->where('warehouse_id', $ctx['whJkt']->id)
            ->where('product_id', $ctx['productA']->id)
            ->firstOrFail();
        $this->assertSame(4, $stock->qty_on_hand);
        $this->assertSame('100000.00', (string) $stock->average_cost);

        $movement = StockMovement::query()
            ->where('reference_type', 'delivery_order')
            ->where('reference_id', $do1->id)
            ->firstOrFail();
        $this->assertSame(StockMovementType::DeliveryOrderOut, $movement->movement_type);
        $this->assertSame(-6, $movement->quantity_delta);
        $this->assertSame(10, $movement->balance_before);
        $this->assertSame(4, $movement->balance_after);
        $this->assertSame('100000.00', (string) $movement->unit_cost);
        $this->assertSame($do1->delivery_number, $movement->reference_number);

        // Over-deliver qty=7 when remaining=6 -> 422
        $this->actingAs($ctx['warehouseJkt'])
            ->postJson('/sales/delivery-orders', [
                'sales_order_id' => $so->id,
                'delivery_date' => '2026-12-28',
                'items' => [
                    ['sales_order_item_id' => $soItem->id, 'quantity' => 7],
                ],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['items.0.quantity']);

        // DO-2 qty=6 (<= remaining 6, but > available stock 4) can be saved as draft, then fails POST with 422 (anti-minus)
        $this->actingAs($ctx['warehouseJkt'])
            ->post('/sales/delivery-orders', [
                'sales_order_id' => $so->id,
                'delivery_date' => '2026-12-28',
                'items' => [
                    ['sales_order_item_id' => $soItem->id, 'quantity' => 6],
                ],
            ])
            ->assertRedirect();

        $do2 = DeliveryOrder::query()->whereKeyNot($do1->id)->firstOrFail();
        $this->assertSame(DeliveryOrderStatus::Draft, $do2->status);

        $this->actingAs($ctx['warehouseJkt'])
            ->postJson("/sales/delivery-orders/{$do2->id}/post")
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['stock']);

        $this->assertSame(DeliveryOrderStatus::Draft, $do2->fresh()->status);
        $this->assertSame(4, $stock->fresh()->qty_on_hand);
        $this->assertSame(6, $soItem->fresh()->delivered_qty);

        // Edit DO-2 to over-deliver (7) -> 422
        $this->actingAs($ctx['warehouseJkt'])
            ->putJson("/sales/delivery-orders/{$do2->id}", [
                'delivery_date' => '2026-12-28',
                'items' => [
                    ['sales_order_item_id' => $soItem->id, 'quantity' => 7],
                ],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['items.0.quantity']);

        // Edit DO-2 to 4 & post -> stock=0, SO='partially_delivered', delivered_qty=10
        $this->actingAs($ctx['warehouseJkt'])
            ->put("/sales/delivery-orders/{$do2->id}", [
                'delivery_date' => '2026-12-28',
                'recipient_name' => 'Andi Receiving',
                'items' => [
                    ['sales_order_item_id' => $soItem->id, 'quantity' => 4],
                ],
            ])
            ->assertRedirect("/sales/delivery-orders/{$do2->id}");

        $this->actingAs($ctx['warehouseJkt'])
            ->post("/sales/delivery-orders/{$do2->id}/post")
            ->assertRedirect("/sales/delivery-orders/{$do2->id}");

        $this->assertSame(DeliveryOrderStatus::Posted, $do2->fresh()->status);
        $this->assertSame(0, $stock->fresh()->qty_on_hand);
        $this->assertSame(SalesOrderStatus::PartiallyDelivered, $so->fresh()->status);
        $this->assertSame(10, $soItem->fresh()->delivered_qty);
        $this->assertSame('100000.00', (string) $do2->items()->firstOrFail()->unit_cost);

        // Final 2 units after stock replenishment transitions SO to 'delivered'
        $this->seedReplenishmentStock($ctx['whJkt'], $ctx['productA'], 2, '120000.00', $ctx['manager']);
        $this->actingAs($ctx['warehouseJkt'])
            ->post('/sales/delivery-orders', [
                'sales_order_id' => $so->id,
                'delivery_date' => '2026-12-29',
                'items' => [
                    ['sales_order_item_id' => $soItem->id, 'quantity' => 2],
                ],
            ])
            ->assertRedirect();

        $do3 = DeliveryOrder::query()->latest('id')->firstOrFail();
        $this->actingAs($ctx['warehouseJkt'])
            ->post("/sales/delivery-orders/{$do3->id}/post")
            ->assertRedirect("/sales/delivery-orders/{$do3->id}");

        $this->assertSame(SalesOrderStatus::Delivered, $so->fresh()->status);
        $this->assertSame(12, $soItem->fresh()->delivered_qty);
        $this->assertSame('120000.00', (string) $do3->items()->firstOrFail()->unit_cost);

        // Audit log events recorded with HTTP metadata
        $events = Activity::query()->where('log_name', 'DeliveryOrder')->pluck('event')->all();
        foreach (['created', 'updated', 'posted'] as $expectedEvent) {
            $this->assertContains($expectedEvent, $events, "Missing DeliveryOrder audit event: {$expectedEvent}");
        }

        $createdLog = Activity::query()
            ->where('log_name', 'DeliveryOrder')
            ->where('event', 'created')
            ->where('subject_id', $do1->id)
            ->firstOrFail();
        $this->assertSame('10.11.12.13', $createdLog->properties->get('ip_address'));
        $this->assertSame('TitaniumDOTest/1.0', $createdLog->properties->get('user_agent'));

        // PostgreSQL CHECK constraints reject quantity <= 0 and unit_cost < 0, allow unit_cost = 0.00
        $qtyConstraintFailed = false;
        try {
            DB::transaction(function () use ($do1Item): void {
                $do1Item->update(['quantity' => 0]);
            });
        } catch (QueryException $e) {
            $qtyConstraintFailed = $e->getCode() === '23514'
                && str_contains($e->getMessage(), 'delivery_order_items_quantity_check');
        }
        $this->assertTrue($qtyConstraintFailed, 'Expected delivery_order_items_quantity_check (SQLSTATE 23514) to reject quantity <= 0.');
        $do1Item->refresh();

        $costConstraintFailed = false;
        try {
            DB::transaction(function () use ($do1Item): void {
                $do1Item->update(['unit_cost' => '-1.00']);
            });
        } catch (QueryException) {
            $costConstraintFailed = true;
        }
        $this->assertTrue($costConstraintFailed, 'Expected CHECK constraint to reject unit_cost < 0.');
    }

    public function test_cancel_posted_do_handles_zero_unit_cost_and_manager_guards(): void
    {
        $ctx = $this->seedDeliveryContext();
        $this->seedOpeningStock($ctx['whJkt'], $ctx['productA'], 10, '0.00', $ctx['manager']);

        // Open SO for 5 units
        $openSo = $this->createConfirmedSo($ctx['sales'], $ctx['customer'], $ctx['whJkt'], $ctx['productA'], 5, '150000.00');
        $openSoItem = $openSo->items->firstOrFail();

        $this->actingAs($ctx['warehouseJkt'])
            ->post('/sales/delivery-orders', [
                'sales_order_id' => $openSo->id,
                'delivery_date' => '2026-12-28',
                'items' => [
                    ['sales_order_item_id' => $openSoItem->id, 'quantity' => 5],
                ],
            ])
            ->assertRedirect();

        $do = DeliveryOrder::query()->firstOrFail();

        // Guard 1: cancel-posted on draft DO fails 422
        $this->actingAs($ctx['manager'])
            ->postJson("/sales/delivery-orders/{$do->id}/cancel-posted", ['cancellation_reason' => 'Not posted yet'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['status']);

        // Post DO -> unit_cost='0.00', stock=5
        $this->actingAs($ctx['warehouseJkt'])
            ->post("/sales/delivery-orders/{$do->id}/post")
            ->assertRedirect("/sales/delivery-orders/{$do->id}");

        $this->assertSame('0.00', (string) $do->items()->firstOrFail()->unit_cost);
        $this->assertSame(SalesOrderStatus::Delivered, $openSo->fresh()->status);

        $stock = InventoryStock::query()
            ->where('warehouse_id', $ctx['whJkt']->id)
            ->where('product_id', $ctx['productA']->id)
            ->firstOrFail();
        $this->assertSame(5, $stock->qty_on_hand);

        // Warehouse staff POST /cancel-posted -> 403
        $this->actingAs($ctx['warehouseJkt'])
            ->post("/sales/delivery-orders/{$do->id}/cancel-posted", ['cancellation_reason' => 'Warehouse try'])
            ->assertForbidden();

        // Manager without cancellation_reason -> 422
        $this->actingAs($ctx['manager'])
            ->postJson("/sales/delivery-orders/{$do->id}/cancel-posted", ['cancellation_reason' => '   '])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['cancellation_reason']);

        // Manager cancels posted DO -> delivery_order_cancel_in with unit_cost='0.00', stock restored to 10, SO reverted to 'confirmed'
        $this->actingAs($ctx['manager'])
            ->post("/sales/delivery-orders/{$do->id}/cancel-posted", ['cancellation_reason' => 'Wrong batch dispatched'])
            ->assertRedirect("/sales/delivery-orders/{$do->id}");

        $do->refresh();
        $this->assertSame(DeliveryOrderStatus::Cancelled, $do->status);
        $this->assertSame($ctx['manager']->id, $do->cancelled_by);
        $this->assertNotNull($do->cancelled_at);
        $this->assertSame('Wrong batch dispatched', $do->cancellation_reason);
        $this->assertSame(10, $stock->fresh()->qty_on_hand);
        $this->assertSame(SalesOrderStatus::Confirmed, $openSo->fresh()->status);
        $this->assertSame(0, $openSoItem->fresh()->delivered_qty);

        $cancelMovement = StockMovement::query()
            ->where('reference_type', 'delivery_order')
            ->where('reference_id', $do->id)
            ->where('movement_type', StockMovementType::DeliveryOrderCancelIn->value)
            ->firstOrFail();
        $this->assertSame(5, $cancelMovement->quantity_delta);
        $this->assertSame('0.00', (string) $cancelMovement->unit_cost);
        $this->assertSame(5, $cancelMovement->balance_before);
        $this->assertSame(10, $cancelMovement->balance_after);

        // Guard 2: On closed SO, Manager POST /cancel-posted fails 422
        $closedSo = $this->createConfirmedSo($ctx['sales'], $ctx['customer'], $ctx['whJkt'], $ctx['productA'], 8, '150000.00');
        $closedSoItem = $closedSo->items->firstOrFail();

        $this->actingAs($ctx['warehouseJkt'])
            ->post('/sales/delivery-orders', [
                'sales_order_id' => $closedSo->id,
                'delivery_date' => '2026-12-28',
                'items' => [
                    ['sales_order_item_id' => $closedSoItem->id, 'quantity' => 5],
                ],
            ])
            ->assertRedirect();
        $closedDo = DeliveryOrder::query()->latest('id')->firstOrFail();

        $this->actingAs($ctx['warehouseJkt'])
            ->post("/sales/delivery-orders/{$closedDo->id}/post")
            ->assertRedirect("/sales/delivery-orders/{$closedDo->id}");

        $this->actingAs($ctx['sales'])
            ->post("/sales/sales-orders/{$closedSo->id}/close", ['close_reason' => 'Remaining cancelled'])
            ->assertRedirect("/sales/sales-orders/{$closedSo->id}");
        $this->assertSame(SalesOrderStatus::Closed, $closedSo->fresh()->status);

        $this->actingAs($ctx['manager'])
            ->postJson("/sales/delivery-orders/{$closedDo->id}/cancel-posted", ['cancellation_reason' => 'Should fail'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['status']);

        $this->assertSame(DeliveryOrderStatus::Posted, $closedDo->fresh()->status);
        $this->assertTrue(Activity::query()->where('log_name', 'DeliveryOrder')->where('event', 'cancelled_posted')->exists());
    }

    public function test_draft_do_blocks_so_cancel_and_close_short_and_closed_so_posted_do_counts_in_credit_exposure(): void
    {
        $ctx = $this->seedDeliveryContext();
        $this->seedOpeningStock($ctx['whJkt'], $ctx['productA'], 20, '80000.00', $ctx['manager']);

        // 1) Draft DO blocks SO cancel (confirmed) until Draft DO is cancelled
        $soCancel = $this->createConfirmedSo($ctx['sales'], $ctx['customer'], $ctx['whJkt'], $ctx['productA'], 5, '100000.00');
        $soCancelItem = $soCancel->items->firstOrFail();

        $this->actingAs($ctx['warehouseJkt'])
            ->post('/sales/delivery-orders', [
                'sales_order_id' => $soCancel->id,
                'delivery_date' => '2026-12-28',
                'items' => [
                    ['sales_order_item_id' => $soCancelItem->id, 'quantity' => 3],
                ],
            ])
            ->assertRedirect();
        $draftDo1 = DeliveryOrder::query()->latest('id')->firstOrFail();

        $this->actingAs($ctx['sales'])
            ->postJson("/sales/sales-orders/{$soCancel->id}/cancel", ['cancellation_reason' => 'Buyer changed mind'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['status']);

        $this->actingAs($ctx['warehouseJkt'])
            ->post("/sales/delivery-orders/{$draftDo1->id}/cancel", ['cancellation_reason' => 'SO cancelled'])
            ->assertRedirect("/sales/delivery-orders/{$draftDo1->id}");

        $this->assertSame(DeliveryOrderStatus::Cancelled, $draftDo1->fresh()->status);
        $this->assertSame(0, StockMovement::query()->where('reference_type', 'delivery_order')->where('reference_id', $draftDo1->id)->count());

        $this->actingAs($ctx['sales'])
            ->post("/sales/sales-orders/{$soCancel->id}/cancel", ['cancellation_reason' => 'Buyer changed mind'])
            ->assertRedirect("/sales/sales-orders/{$soCancel->id}");
        $this->assertSame(SalesOrderStatus::Cancelled, $soCancel->fresh()->status);

        // 2) Draft DO blocks SO close-short (partially_delivered) until Draft DO is cancelled
        // SO (tax_rate=11.00) delivers 5 @ '100000.00' (DPP=500000.00, PPN=55000.00, gross=555000.00) then Close Short
        $soClose = $this->createConfirmedSo($ctx['sales'], $ctx['customer'], $ctx['whJkt'], $ctx['productA'], 10, '100000.00', '11.00');
        $soCloseItem = $soClose->items->firstOrFail();

        $this->actingAs($ctx['warehouseJkt'])
            ->post('/sales/delivery-orders', [
                'sales_order_id' => $soClose->id,
                'delivery_date' => '2026-12-28',
                'items' => [
                    ['sales_order_item_id' => $soCloseItem->id, 'quantity' => 5],
                ],
            ])
            ->assertRedirect();
        $postedDo = DeliveryOrder::query()->latest('id')->firstOrFail();

        // Post DO still succeeds even if customer AND product were deactivated after SO Confirmed (Spec §5.2 #5)
        $ctx['customer']->update(['is_active' => false]);
        $ctx['productA']->update(['is_active' => false]);

        $this->actingAs($ctx['warehouseJkt'])
            ->post("/sales/delivery-orders/{$postedDo->id}/post")
            ->assertRedirect("/sales/delivery-orders/{$postedDo->id}");
        $this->assertSame(DeliveryOrderStatus::Posted, $postedDo->fresh()->status);
        $this->assertSame(SalesOrderStatus::PartiallyDelivered, $soClose->fresh()->status);

        // Restore active flags for next assertions
        $ctx['customer']->update(['is_active' => true]);
        $ctx['productA']->update(['is_active' => true]);

        // Create lingering Draft DO on partially_delivered SO
        $this->actingAs($ctx['warehouseJkt'])
            ->post('/sales/delivery-orders', [
                'sales_order_id' => $soClose->id,
                'delivery_date' => '2026-12-29',
                'items' => [
                    ['sales_order_item_id' => $soCloseItem->id, 'quantity' => 2],
                ],
            ])
            ->assertRedirect();
        $draftDo2 = DeliveryOrder::query()->latest('id')->firstOrFail();

        $this->actingAs($ctx['sales'])
            ->postJson("/sales/sales-orders/{$soClose->id}/close", ['close_reason' => 'No remaining stock'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['status']);

        $this->actingAs($ctx['warehouseJkt'])
            ->post("/sales/delivery-orders/{$draftDo2->id}/cancel")
            ->assertRedirect("/sales/delivery-orders/{$draftDo2->id}");

        $this->actingAs($ctx['sales'])
            ->post("/sales/sales-orders/{$soClose->id}/close", ['close_reason' => 'Short closed by buyer'])
            ->assertRedirect("/sales/sales-orders/{$soClose->id}");
        $this->assertSame(SalesOrderStatus::Closed, $soClose->fresh()->status);

        // 3) CustomerCreditService::evaluate() counts unbilled_closed_so='555000.00' in current_exposure
        $creditService = app(CustomerCreditService::class);
        $evaluation = $creditService->evaluate($ctx['customer']->fresh(), '100000.00');
        $this->assertSame('0.00', $evaluation['unbilled_active_so']);
        $this->assertSame('555000.00', $evaluation['unbilled_closed_so']);
        $this->assertSame('555000.00', $evaluation['current_exposure']);
        $this->assertSame('655000.00', $evaluation['projected_exposure']);

        $excluded = $creditService->evaluate($ctx['customer']->fresh(), '0.00', $soClose->id);
        $this->assertSame('0.00', $excluded['unbilled_closed_so']);
        $this->assertSame('0.00', $excluded['current_exposure']);
    }

    public function test_delivery_order_show_hides_unit_cost_without_view_margin_and_enforces_warehouse_scoping(): void
    {
        $ctx = $this->seedDeliveryContext();
        $this->seedOpeningStock($ctx['whJkt'], $ctx['productA'], 10, '100000.00', $ctx['manager']);
        $this->seedOpeningStock($ctx['whSby'], $ctx['productA'], 10, '100000.00', $ctx['manager']);

        $jktSo = $this->createConfirmedSo($ctx['sales'], $ctx['customer'], $ctx['whJkt'], $ctx['productA'], 6, '150000.00', '11.00', 'CPO-JKT-77');
        $sbySo = $this->createConfirmedSo($ctx['sales'], $ctx['customer'], $ctx['whSby'], $ctx['productA'], 4, '150000.00', '11.00', 'CPO-SBY-88');

        // Prefill ?sales_order_id=... returns customer address and qty_on_hand for WH-JKT-01
        $this->actingAs($ctx['warehouseJkt'])
            ->get("/sales/delivery-orders/create?sales_order_id={$jktSo->id}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('sales/delivery-orders/Create')
                ->where('selectedSalesOrderId', $jktSo->id)
                ->where('salesOrders.0.customer_address', 'Jl. Sudirman No. 88, Jakarta Selatan')
                ->where('salesOrders.0.items.0.qty_on_hand', 10)
                ->where('salesOrders.0.items.0.remaining_qty', 6));

        // WH-JKT-01 staff cannot prefill WH-SBY-01 SO
        $this->actingAs($ctx['warehouseJkt'])
            ->get("/sales/delivery-orders/create?sales_order_id={$sbySo->id}")
            ->assertForbidden();

        // Create and post JKT DO
        $this->actingAs($ctx['warehouseJkt'])
            ->post('/sales/delivery-orders', [
                'sales_order_id' => $jktSo->id,
                'delivery_date' => '2026-12-28',
                'recipient_name' => 'Pak Hendra',
                'items' => [
                    ['sales_order_item_id' => $jktSo->items->firstOrFail()->id, 'quantity' => 3],
                ],
            ])
            ->assertRedirect();
        $jktDo = DeliveryOrder::query()->latest('id')->firstOrFail();

        $this->actingAs($ctx['warehouseJkt'])
            ->post("/sales/delivery-orders/{$jktDo->id}/post")
            ->assertRedirect("/sales/delivery-orders/{$jktDo->id}");

        // Create SBY DO
        $this->actingAs($ctx['warehouseSby'])
            ->post('/sales/delivery-orders', [
                'sales_order_id' => $sbySo->id,
                'delivery_date' => '2026-12-28',
                'recipient_name' => 'Bu Sari',
                'items' => [
                    ['sales_order_item_id' => $sbySo->items->firstOrFail()->id, 'quantity' => 2],
                ],
            ])
            ->assertRedirect();
        $sbyDo = DeliveryOrder::query()->latest('id')->firstOrFail();

        // Sales user (without sales-invoices.view-margin) gets unit_cost=null & derived COGS=null on DO Show Inertia props
        $this->actingAs($ctx['sales'])
            ->get("/sales/delivery-orders/{$jktDo->id}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('sales/delivery-orders/Show')
                ->where('canViewMargin', false)
                ->where('deliveryOrder.items.0.unit_cost', null)
                ->where('deliveryOrder.items.0.line_cogs', null)
                ->where('deliveryOrder.summary.total_cogs', null));

        // Finance & Operational Manager (with sales-invoices.view-margin) get unit_cost='100000.00'
        foreach ([$ctx['finance'], $ctx['manager']] as $privilegedUser) {
            $this->actingAs($privilegedUser)
                ->get("/sales/delivery-orders/{$jktDo->id}")
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->component('sales/delivery-orders/Show')
                    ->where('canViewMargin', true)
                    ->where('deliveryOrder.items.0.unit_cost', '100000.00')
                    ->where('deliveryOrder.items.0.line_cogs', '300000.00')
                    ->where('deliveryOrder.summary.total_cogs', '300000.00'));
        }

        // SalesOrder Show includes linked delivery_orders list
        $this->actingAs($ctx['sales'])
            ->get("/sales/sales-orders/{$jktSo->id}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('sales/sales-orders/Show')
                ->has('salesOrder.delivery_orders', 1)
                ->where('salesOrder.delivery_orders.0.id', $jktDo->id)
                ->where('salesOrder.delivery_orders.0.delivery_number', $jktDo->delivery_number));

        // Warehouse scoping: WH-JKT-01 staff gets 403 viewing/editing/posting/cancelling WH-SBY-01 DO & filtering ?warehouse_id
        $this->actingAs($ctx['warehouseJkt'])
            ->get('/sales/delivery-orders')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('sales/delivery-orders/Index')
                ->has('deliveryOrders.data', 1)
                ->where('deliveryOrders.data.0.id', $jktDo->id));

        $this->actingAs($ctx['warehouseJkt'])->get("/sales/delivery-orders/{$sbyDo->id}")->assertForbidden();
        $this->actingAs($ctx['warehouseJkt'])->get("/sales/delivery-orders/{$sbyDo->id}/edit")->assertForbidden();
        $this->actingAs($ctx['warehouseJkt'])->post("/sales/delivery-orders/{$sbyDo->id}/post")->assertForbidden();
        $this->actingAs($ctx['warehouseJkt'])->post("/sales/delivery-orders/{$sbyDo->id}/cancel")->assertForbidden();
        $this->actingAs($ctx['warehouseJkt'])->get("/sales/delivery-orders?warehouse_id={$ctx['whSby']->id}")->assertForbidden();

        // Search by customer_po_number and recipient_name
        $this->actingAs($ctx['sales'])
            ->get('/sales/delivery-orders?search=cpo-jkt-77')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('deliveryOrders.data', 1)
                ->where('deliveryOrders.data.0.id', $jktDo->id));

        $this->actingAs($ctx['sales'])
            ->get('/sales/delivery-orders?search=bu%20sari')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('deliveryOrders.data', 1)
                ->where('deliveryOrders.data.0.id', $sbyDo->id));

        // Malformed date_from / inverted range -> 422
        foreach (['0000-01-01', '2026-02-31', 'not-a-date'] as $badDate) {
            $this->actingAs($ctx['sales'])
                ->getJson('/sales/delivery-orders?date_from='.urlencode($badDate))
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['date_from']);
        }

        $this->actingAs($ctx['sales'])
            ->getJson('/sales/delivery-orders?date_from=2026-12-29&date_to=2026-12-20')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['date_to']);

        // DELETE /sales/delivery-orders/{do} -> 404/405
        $deleteResponse = $this->actingAs($ctx['manager'])
            ->delete("/sales/delivery-orders/{$sbyDo->id}");
        $this->assertContains($deleteResponse->getStatusCode(), [404, 405]);
    }

    public function test_cancel_posted_do_rejects_null_unit_cost_snapshot(): void
    {
        $ctx = $this->seedDeliveryContext();
        $this->seedOpeningStock($ctx['whJkt'], $ctx['productA'], 10, '50000.00', $ctx['manager']);

        $so = $this->createConfirmedSo($ctx['sales'], $ctx['customer'], $ctx['whJkt'], $ctx['productA'], 5, '150000.00');
        $soItem = $so->items->firstOrFail();

        $this->actingAs($ctx['warehouseJkt'])
            ->post('/sales/delivery-orders', [
                'sales_order_id' => $so->id,
                'delivery_date' => '2026-12-28',
                'items' => [
                    ['sales_order_item_id' => $soItem->id, 'quantity' => 5],
                ],
            ])
            ->assertRedirect();

        $do = DeliveryOrder::query()->firstOrFail();

        $this->actingAs($ctx['warehouseJkt'])
            ->post("/sales/delivery-orders/{$do->id}/post")
            ->assertRedirect("/sales/delivery-orders/{$do->id}");

        $doItemId = (int) $do->items()->firstOrFail()->id;
        DB::table('delivery_order_items')
            ->where('id', $doItemId)
            ->update(['unit_cost' => null]);

        try {
            app(DeliveryOrderService::class)->cancelPosted($ctx['manager'], $do, 'Corrupted snapshot test');
            $this->fail('Expected LogicException when posted delivery order item has null unit_cost.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('unit_cost snapshot', $exception->getMessage());
        }

        $this->assertSame(DeliveryOrderStatus::Posted, $do->fresh()->status);
        $this->assertSame(5, InventoryStock::query()
            ->where('warehouse_id', $ctx['whJkt']->id)
            ->where('product_id', $ctx['productA']->id)
            ->value('qty_on_hand'));
        $this->assertFalse(StockMovement::query()
            ->where('reference_type', 'delivery_order')
            ->where('reference_id', $do->id)
            ->where('movement_type', StockMovementType::DeliveryOrderCancelIn->value)
            ->exists());
    }
}
