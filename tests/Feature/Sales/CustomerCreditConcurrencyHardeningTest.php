<?php

namespace Tests\Feature\Sales;

use App\Enums\DeliveryOrderStatus;
use App\Enums\PaymentMethod;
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
use App\Services\Sales\SalesInvoiceService;
use App\Services\Sales\SalesOrderService;
use Database\Seeders\RoleAndPermissionSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class CustomerCreditConcurrencyHardeningTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array{
     *     warehouse: Warehouse,
     *     otherWarehouse: Warehouse,
     *     customer: Customer,
     *     product: Product,
     *     sales: User,
     *     warehouseStaff: User,
     *     finance: User,
     *     manager: User
     * }
     */
    private function seedContext(): array
    {
        $this->seed(RoleAndPermissionSeeder::class);

        $warehouse = Warehouse::factory()->create(['code' => 'WH-JKT-01', 'name' => 'Jakarta Central']);
        $otherWarehouse = Warehouse::factory()->create(['code' => 'WH-SBY-01', 'name' => 'Surabaya Hub']);

        $customer = Customer::factory()->withCredit(50000000.00, 30)->create([
            'code' => 'CUST-CONC-01',
            'name' => 'PT Sentosa Abadi',
            'is_active' => true,
        ]);

        $category = Category::factory()->create();
        $uom = Uom::factory()->create(['code' => 'PCS', 'name' => 'Pieces']);

        $product = Product::factory()->create([
            'sku' => 'SKU-CONC-01',
            'name' => 'Steel Coupling',
            'category_id' => $category->id,
            'uom_id' => $uom->id,
            'purchase_price' => '50000.00',
            'selling_price' => '100000.00',
            'is_active' => true,
        ]);

        $sales = User::factory()->create(['is_active' => true, 'has_all_warehouse_access' => true]);
        $sales->assignRole(SystemRole::Sales->value);

        $warehouseStaff = User::factory()->create(['is_active' => true, 'has_all_warehouse_access' => true]);
        $warehouseStaff->assignRole(SystemRole::Warehouse->value);

        $finance = User::factory()->create(['is_active' => true, 'has_all_warehouse_access' => true]);
        $finance->assignRole(SystemRole::Finance->value);

        $manager = User::factory()->create(['is_active' => true, 'has_all_warehouse_access' => true]);
        $manager->assignRole(SystemRole::OperationalManager->value);

        app(StockLedgerService::class)->record(new StockLedgerEntryData(
            warehouseId: $warehouse->id,
            productId: $product->id,
            movementType: StockMovementType::OpeningStock,
            quantityDelta: 100,
            unitCost: '50000.00',
            referenceType: 'opening_stock',
            referenceId: $product->id,
            referenceNumber: "OS-{$warehouse->code}-{$product->sku}",
            actorId: $warehouseStaff->id,
            notes: 'Initial opening stock',
        ));

        return compact(
            'warehouse',
            'otherWarehouse',
            'customer',
            'product',
            'sales',
            'warehouseStaff',
            'finance',
            'manager',
        );
    }

    private function createConfirmedSalesOrder(array $ctx, int $qty): SalesOrder
    {
        $this->actingAs($ctx['sales'])->post('/sales/sales-orders', [
            'customer_id' => $ctx['customer']->id,
            'warehouse_id' => $ctx['warehouse']->id,
            'order_date' => '2026-12-28',
            'tax_rate' => '11',
            'items' => [
                ['product_id' => $ctx['product']->id, 'ordered_qty' => $qty, 'unit_price' => '100000.00'],
            ],
        ])->assertRedirect();

        $so = SalesOrder::query()->latest('id')->firstOrFail();

        $this->actingAs($ctx['sales'])
            ->post("/sales/sales-orders/{$so->id}/confirm")
            ->assertRedirect("/sales/sales-orders/{$so->id}");

        $so->refresh();
        $this->assertSame(SalesOrderStatus::Confirmed, $so->status);

        return $so;
    }

    private function postDeliveryOrder(array $ctx, SalesOrder $so, int $qty): DeliveryOrder
    {
        $soItem = $so->items()->firstOrFail();

        $this->actingAs($ctx['warehouseStaff'])->post('/sales/delivery-orders', [
            'sales_order_id' => $so->id,
            'delivery_date' => '2026-12-28',
            'recipient_name' => 'Receiving Dock',
            'items' => [
                ['sales_order_item_id' => $soItem->id, 'quantity' => $qty],
            ],
        ])->assertRedirect();

        $do = DeliveryOrder::query()->latest('id')->firstOrFail();

        $this->actingAs($ctx['warehouseStaff'])
            ->post("/sales/delivery-orders/{$do->id}/post")
            ->assertRedirect("/sales/delivery-orders/{$do->id}");

        $do->refresh();
        $this->assertSame(DeliveryOrderStatus::Posted, $do->status);

        return $do;
    }

    private function createDraftSalesInvoice(array $ctx, SalesOrder $so, DeliveryOrder $do): SalesInvoice
    {
        $this->actingAs($ctx['finance'])->post('/sales/sales-invoices', [
            'sales_order_id' => $so->id,
            'delivery_order_ids' => [$do->id],
            'invoice_date' => '2026-12-28',
        ])->assertRedirect();

        $invoice = SalesInvoice::query()->latest('id')->firstOrFail();
        $this->assertSame(SalesInvoiceStatus::Draft, $invoice->status);

        return $invoice;
    }

    public function test_credit_mutating_sales_paths_lock_customer_before_sales_orders_and_sales_invoices(): void
    {
        $ctx = $this->seedContext();
        $invoiceService = app(SalesInvoiceService::class);
        $orderService = app(SalesOrderService::class);

        $soForInvoice = $this->createConfirmedSalesOrder($ctx, 10);
        $doForInvoice = $this->postDeliveryOrder($ctx, $soForInvoice, 10);
        $invoice = $this->createDraftSalesInvoice($ctx, $soForInvoice, $doForInvoice);

        // 1. SalesInvoiceService::post()
        $queries = $this->captureSqlQueries(fn () => $invoiceService->post($ctx['finance'], $invoice));
        $this->assertLockOrder($queries, ['"customers"', '"sales_orders"', '"sales_invoices"'], 'SalesInvoiceService::post()');

        // 2. SalesInvoiceService::recordPayment()
        $payment = null;
        $queries = $this->captureSqlQueries(function () use ($invoiceService, $ctx, $invoice, &$payment): void {
            $payment = $invoiceService->recordPayment($ctx['finance'], $invoice->fresh(), [
                'amount' => '500000.00',
                'payment_date' => '2026-12-29',
                'payment_method' => PaymentMethod::BankTransfer->value,
                'reference_number' => 'TRF-001',
            ]);
        });
        $this->assertNotNull($payment);
        $this->assertLockOrder($queries, ['"customers"', '"sales_orders"', '"sales_invoices"'], 'SalesInvoiceService::recordPayment()');

        // 3. SalesInvoiceService::voidPayment()
        $queries = $this->captureSqlQueries(fn () => $invoiceService->voidPayment($ctx['finance'], $payment, 'Entered in error'));
        $this->assertLockOrder($queries, ['"customers"', '"sales_orders"', '"sales_invoices"', '"customer_payments"'], 'SalesInvoiceService::voidPayment()');

        // 4. SalesInvoiceService::void()
        $queries = $this->captureSqlQueries(fn () => $invoiceService->void($ctx['finance'], $invoice->fresh(), 'Cancelled invoice'));
        $this->assertLockOrder($queries, ['"customers"', '"sales_orders"', '"sales_invoices"'], 'SalesInvoiceService::void()');

        // 5. SalesOrderService::closeShort()
        $soPartial = $this->createConfirmedSalesOrder($ctx, 10);
        $this->postDeliveryOrder($ctx, $soPartial, 4);
        $soPartial->refresh();
        $this->assertSame(SalesOrderStatus::PartiallyDelivered, $soPartial->status);

        $queries = $this->captureSqlQueries(fn () => $orderService->closeShort($ctx['manager'], $soPartial, 'Remaining stock discontinued'));
        $this->assertLockOrder($queries, ['"customers"', '"sales_orders"'], 'SalesOrderService::closeShort()');

        // 6. SalesOrderService::cancel()
        $soCancel = $this->createConfirmedSalesOrder($ctx, 5);
        $queries = $this->captureSqlQueries(fn () => $orderService->cancel($ctx['manager'], $soCancel, 'Customer withdrew order'));
        $this->assertLockOrder($queries, ['"customers"', '"sales_orders"'], 'SalesOrderService::cancel()');
    }

    public function test_customers_check_constraints_reject_negative_credit_limit_and_payment_terms_days(): void
    {
        $now = now();

        // Zero values must be allowed.
        DB::table('customers')->insert([
            'code' => 'CUST-CHK-OK',
            'name' => 'Valid Zero Terms Customer',
            'payment_terms_days' => 0,
            'credit_limit' => '0.00',
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        // Negative credit_limit must fail with SQLSTATE 23514 (check_violation).
        $creditLimitException = null;
        try {
            DB::transaction(function () use ($now): void {
                DB::table('customers')->insert([
                    'code' => 'CUST-CHK-NEG-CREDIT',
                    'name' => 'Negative Credit Customer',
                    'payment_terms_days' => 0,
                    'credit_limit' => '-0.01',
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            });
        } catch (QueryException $e) {
            $creditLimitException = $e;
        }

        $this->assertNotNull($creditLimitException, 'Expected negative credit_limit insert to throw QueryException.');
        $this->assertSame('23514', $creditLimitException->errorInfo[0] ?? $creditLimitException->getCode());

        // Negative payment_terms_days must fail with SQLSTATE 23514 (check_violation).
        $termsException = null;
        try {
            DB::transaction(function () use ($now): void {
                DB::table('customers')->insert([
                    'code' => 'CUST-CHK-NEG-TERMS',
                    'name' => 'Negative Terms Customer',
                    'payment_terms_days' => -1,
                    'credit_limit' => '0.00',
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            });
        } catch (QueryException $e) {
            $termsException = $e;
        }

        $this->assertNotNull($termsException, 'Expected negative payment_terms_days insert to throw QueryException.');
        $this->assertSame('23514', $termsException->errorInfo[0] ?? $termsException->getCode());
    }

    public function test_stock_movements_partial_unique_index_rejects_duplicate_opening_stock(): void
    {
        $ctx = $this->seedContext();
        $now = now();

        // Duplicate opening_stock for same (warehouse_id, product_id) must fail with SQLSTATE 23505 (unique_violation).
        $duplicateException = null;
        try {
            DB::transaction(function () use ($ctx, $now): void {
                DB::table('stock_movements')->insert([
                    'warehouse_id' => $ctx['warehouse']->id,
                    'product_id' => $ctx['product']->id,
                    'movement_type' => StockMovementType::OpeningStock->value,
                    'quantity_delta' => 10,
                    'balance_before' => 100,
                    'balance_after' => 110,
                    'unit_cost' => '50000.00',
                    'average_cost_after' => '50000.00',
                    'reference_type' => 'opening_stock',
                    'reference_id' => $ctx['product']->id,
                    'reference_number' => 'OS-DUP-001',
                    'notes' => 'Duplicate opening stock attempt',
                    'actor_id' => $ctx['warehouseStaff']->id,
                    'occurred_at' => $now,
                    'created_at' => $now,
                ]);
            });
        } catch (QueryException $e) {
            $duplicateException = $e;
        }

        $this->assertNotNull($duplicateException, 'Expected duplicate opening_stock movement to throw QueryException.');
        $this->assertSame('23505', $duplicateException->errorInfo[0] ?? $duplicateException->getCode());

        // Non-opening_stock movement for same (warehouse_id, product_id) must succeed.
        DB::table('stock_movements')->insert([
            'warehouse_id' => $ctx['warehouse']->id,
            'product_id' => $ctx['product']->id,
            'movement_type' => StockMovementType::AdjustmentIn->value,
            'quantity_delta' => 5,
            'balance_before' => 100,
            'balance_after' => 105,
            'unit_cost' => '50000.00',
            'average_cost_after' => '50000.00',
            'reference_type' => 'stock_opname',
            'reference_id' => 999,
            'reference_number' => 'OPN-001',
            'notes' => 'Adjustment allowed alongside opening stock',
            'actor_id' => $ctx['warehouseStaff']->id,
            'occurred_at' => $now,
            'created_at' => $now,
        ]);

        // Opening stock for a different warehouse must succeed.
        DB::table('stock_movements')->insert([
            'warehouse_id' => $ctx['otherWarehouse']->id,
            'product_id' => $ctx['product']->id,
            'movement_type' => StockMovementType::OpeningStock->value,
            'quantity_delta' => 20,
            'balance_before' => 0,
            'balance_after' => 20,
            'unit_cost' => '50000.00',
            'average_cost_after' => '50000.00',
            'reference_type' => 'opening_stock',
            'reference_id' => $ctx['product']->id,
            'reference_number' => 'OS-OTHER-WH-001',
            'notes' => 'Opening stock in another warehouse',
            'actor_id' => $ctx['warehouseStaff']->id,
            'occurred_at' => $now,
            'created_at' => $now,
        ]);
    }

    public function test_customer_toggle_status_acquires_for_update_lock_inside_transaction(): void
    {
        $ctx = $this->seedContext();
        $baselineLevel = DB::transactionLevel();
        $lockTransactionLevel = null;

        DB::enableQueryLog();
        DB::flushQueryLog();
        DB::listen(function ($query) use (&$lockTransactionLevel): void {
            $sql = strtolower($query->sql);
            if ($lockTransactionLevel === null && str_contains($sql, 'for update') && str_contains($sql, '"customers"')) {
                $lockTransactionLevel = DB::transactionLevel();
            }
        });

        try {
            $this->actingAs($ctx['manager'])
                ->patch(route('master.customers.toggle-status', $ctx['customer']))
                ->assertRedirect(route('master.customers.index'));
            $queries = array_map(
                static fn (array $entry): string => strtolower($entry['query']),
                DB::getQueryLog(),
            );
        } finally {
            DB::disableQueryLog();
        }

        $ctx['customer']->refresh();
        $this->assertFalse($ctx['customer']->is_active);
        $this->assertNotNull(
            $this->findLockQueryIndex($queries, '"customers"'),
            'Expected CustomerController::toggleStatus() to acquire a FOR UPDATE lock on customers.',
        );
        $this->assertNotNull($lockTransactionLevel, 'Expected toggleStatus() FOR UPDATE lock to be observed.');
        $this->assertGreaterThan(
            $baselineLevel,
            $lockTransactionLevel,
            'Expected CustomerController::toggleStatus() to execute FOR UPDATE inside its own DB::transaction().',
        );
    }

    /**
     * @return list<string>
     */
    private function captureSqlQueries(callable $callback): array
    {
        DB::enableQueryLog();
        DB::flushQueryLog();

        try {
            $callback();

            return array_map(
                static fn (array $entry): string => strtolower($entry['query']),
                DB::getQueryLog(),
            );
        } finally {
            DB::disableQueryLog();
        }
    }

    /**
     * @param  list<string>  $queries
     * @param  list<string>  $orderedTables
     */
    private function assertLockOrder(array $queries, array $orderedTables, string $context): void
    {
        $previousIndex = -1;
        $previousTable = null;

        foreach ($orderedTables as $table) {
            $index = $this->findLockQueryIndex($queries, $table);
            $this->assertNotNull($index, "Expected {$context} to acquire a FOR UPDATE lock on {$table}.");

            if ($previousTable !== null) {
                $this->assertGreaterThan(
                    $previousIndex,
                    $index,
                    "Expected {$context} to lock {$previousTable} before {$table}.",
                );
            }

            $previousIndex = $index;
            $previousTable = $table;
        }
    }

    /**
     * @param  list<string>  $queries
     */
    private function findLockQueryIndex(array $queries, string $table): ?int
    {
        foreach ($queries as $index => $sql) {
            if (str_contains($sql, 'for update') && str_contains($sql, $table)) {
                return $index;
            }
        }

        return null;
    }
}
