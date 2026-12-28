<?php

namespace Tests\Feature\Inventory;

use App\Enums\StockMovementType;
use App\Models\InventoryStock;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Inventory\StockLedgerEntryData;
use App\Services\Inventory\StockLedgerService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;
use Tests\TestCase;

class StockLedgerServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_moving_average_cost_handles_opening_inbound_outbound_zero_retention_and_reinitialization(): void
    {
        $service = app(StockLedgerService::class);
        $warehouse = Warehouse::factory()->create();
        $product = Product::factory()->create(['sku' => 'ELK-CBL-01']);
        $actor = User::factory()->create();

        // 1. OpeningStock +10 @ '100000.00'
        $m1 = $service->record(new StockLedgerEntryData(
            warehouseId: $warehouse->id,
            productId: $product->id,
            movementType: StockMovementType::OpeningStock,
            quantityDelta: 10,
            unitCost: '100000.00',
            referenceType: 'stock_opname',
            referenceId: 1,
            referenceNumber: 'OPN-20261227-0001',
            actorId: $actor->id,
        ));

        $this->assertSame(0, $m1->balance_before);
        $this->assertSame(10, $m1->balance_after);
        $this->assertSame('100000.00', $m1->unit_cost);
        $this->assertSame('100000.00', $m1->average_cost_after);

        // 2. TransferIn +5 @ '110000.00' -> 1550000 / 15 = 103333.3333 -> '103333.33'
        $m2 = $service->record(new StockLedgerEntryData(
            warehouseId: $warehouse->id,
            productId: $product->id,
            movementType: StockMovementType::TransferIn,
            quantityDelta: 5,
            unitCost: '110000.00',
            referenceType: 'stock_transfer',
            referenceId: 10,
            referenceNumber: 'TRF-20261227-0001',
            actorId: $actor->id,
        ));

        $this->assertSame(10, $m2->balance_before);
        $this->assertSame(15, $m2->balance_after);
        $this->assertSame('110000.00', $m2->unit_cost);
        $this->assertSame('103333.33', $m2->average_cost_after);

        // 3. TransferOut -15 (unitCost = null) -> qty=0, retained average_cost='103333.33'
        $m3 = $service->record(new StockLedgerEntryData(
            warehouseId: $warehouse->id,
            productId: $product->id,
            movementType: StockMovementType::TransferOut,
            quantityDelta: -15,
            unitCost: null,
            referenceType: 'stock_transfer',
            referenceId: 11,
            referenceNumber: 'TRF-20261227-0002',
            actorId: $actor->id,
        ));

        $this->assertSame(15, $m3->balance_before);
        $this->assertSame(0, $m3->balance_after);
        $this->assertSame('103333.33', $m3->unit_cost);
        $this->assertSame('103333.33', $m3->average_cost_after);

        $stockAfterOut = InventoryStock::query()
            ->where('warehouse_id', $warehouse->id)
            ->where('product_id', $product->id)
            ->firstOrFail();
        $this->assertSame(0, $stockAfterOut->qty_on_hand);
        $this->assertSame('103333.33', $stockAfterOut->average_cost);

        // 4. TransferIn +4 @ '125000.00' from qty=0 -> resets cleanly to incoming cost
        $m4 = $service->record(new StockLedgerEntryData(
            warehouseId: $warehouse->id,
            productId: $product->id,
            movementType: StockMovementType::TransferIn,
            quantityDelta: 4,
            unitCost: '125000.00',
            referenceType: 'stock_transfer',
            referenceId: 12,
            referenceNumber: 'TRF-20261227-0003',
            actorId: $actor->id,
        ));

        $this->assertSame(0, $m4->balance_before);
        $this->assertSame(4, $m4->balance_after);
        $this->assertSame('125000.00', $m4->unit_cost);
        $this->assertSame('125000.00', $m4->average_cost_after);

        $finalStock = $stockAfterOut->fresh();
        $this->assertSame(4, $finalStock->qty_on_hand);
        $this->assertSame('125000.00', $finalStock->average_cost);
    }

    public function test_transfer_cancel_in_recalculates_weighted_average_after_interim_cost_change(): void
    {
        $service = app(StockLedgerService::class);
        $warehouse = Warehouse::factory()->create();
        $product = Product::factory()->create();
        $actor = User::factory()->create();

        // WH starts 10 @ '100000.00'
        $service->record(new StockLedgerEntryData(
            warehouseId: $warehouse->id,
            productId: $product->id,
            movementType: StockMovementType::OpeningStock,
            quantityDelta: 10,
            unitCost: '100000.00',
            referenceType: 'stock_opname',
            referenceId: 1,
            referenceNumber: 'OPN-20261227-0001',
            actorId: $actor->id,
        ));

        // Ships -6 (leaving 4 @ '100000.00')
        $service->record(new StockLedgerEntryData(
            warehouseId: $warehouse->id,
            productId: $product->id,
            movementType: StockMovementType::TransferOut,
            quantityDelta: -6,
            unitCost: null,
            referenceType: 'stock_transfer',
            referenceId: 20,
            referenceNumber: 'TRF-20261227-0010',
            actorId: $actor->id,
        ));

        // Receives +6 @ '150000.00' -> (4*100000 + 6*150000)/10 = 130000.00
        $service->record(new StockLedgerEntryData(
            warehouseId: $warehouse->id,
            productId: $product->id,
            movementType: StockMovementType::TransferIn,
            quantityDelta: 6,
            unitCost: '150000.00',
            referenceType: 'stock_transfer',
            referenceId: 21,
            referenceNumber: 'TRF-20261227-0011',
            actorId: $actor->id,
        ));

        // TransferCancelIn +6 @ '100000.00' -> (10*130000 + 6*100000)/16 = 118750.00
        $cancelMovement = $service->record(new StockLedgerEntryData(
            warehouseId: $warehouse->id,
            productId: $product->id,
            movementType: StockMovementType::TransferCancelIn,
            quantityDelta: 6,
            unitCost: '100000.00',
            referenceType: 'stock_transfer',
            referenceId: 20,
            referenceNumber: 'TRF-20261227-0010',
            actorId: $actor->id,
        ));

        $this->assertSame(10, $cancelMovement->balance_before);
        $this->assertSame(16, $cancelMovement->balance_after);
        $this->assertSame('100000.00', $cancelMovement->unit_cost);
        $this->assertSame('118750.00', $cancelMovement->average_cost_after);

        $stock = InventoryStock::query()
            ->where('warehouse_id', $warehouse->id)
            ->where('product_id', $product->id)
            ->firstOrFail();
        $this->assertSame(16, $stock->qty_on_hand);
        $this->assertSame('118750.00', $stock->average_cost);
    }

    public function test_adjustment_in_uses_existing_average_cost_or_fallback_purchase_price(): void
    {
        $service = app(StockLedgerService::class);
        $whZero = Warehouse::factory()->create();
        $whExisting = Warehouse::factory()->create();
        $product = Product::factory()->create(['purchase_price' => '685000.00']);
        $actor = User::factory()->create();

        // Zero-history warehouse uses fallbackUnitCost
        $mZero = $service->record(new StockLedgerEntryData(
            warehouseId: $whZero->id,
            productId: $product->id,
            movementType: StockMovementType::AdjustmentIn,
            quantityDelta: 2,
            unitCost: null,
            referenceType: 'stock_opname',
            referenceId: 30,
            referenceNumber: 'OPN-20261227-0030',
            actorId: $actor->id,
            fallbackUnitCost: '685000.00',
        ));

        $this->assertSame('685000.00', $mZero->unit_cost);
        $this->assertSame('685000.00', $mZero->average_cost_after);

        // Warehouse with existing avg='710000.00' ignores fallbackUnitCost
        $service->record(new StockLedgerEntryData(
            warehouseId: $whExisting->id,
            productId: $product->id,
            movementType: StockMovementType::OpeningStock,
            quantityDelta: 5,
            unitCost: '710000.00',
            referenceType: 'stock_opname',
            referenceId: 31,
            referenceNumber: 'OPN-20261227-0031',
            actorId: $actor->id,
        ));

        $mExisting = $service->record(new StockLedgerEntryData(
            warehouseId: $whExisting->id,
            productId: $product->id,
            movementType: StockMovementType::AdjustmentIn,
            quantityDelta: 3,
            unitCost: null,
            referenceType: 'stock_opname',
            referenceId: 32,
            referenceNumber: 'OPN-20261227-0032',
            actorId: $actor->id,
            fallbackUnitCost: '685000.00',
        ));

        $this->assertSame('710000.00', $mExisting->unit_cost);
        $this->assertSame('710000.00', $mExisting->average_cost_after);
    }

    public function test_negative_stock_attempt_throws_422_and_rolls_back_entire_batch_atomically(): void
    {
        $service = app(StockLedgerService::class);
        $warehouse = Warehouse::factory()->create();
        $productA = Product::factory()->create(['sku' => 'SKU-AAA-01']);
        $productB = Product::factory()->create(['sku' => 'SKU-BBB-02']);
        $actor = User::factory()->create();

        // Seed product B with 4 units on hand
        $service->record(new StockLedgerEntryData(
            warehouseId: $warehouse->id,
            productId: $productB->id,
            movementType: StockMovementType::OpeningStock,
            quantityDelta: 4,
            unitCost: '50000.00',
            referenceType: 'stock_opname',
            referenceId: 1,
            referenceNumber: 'OPN-20261227-0001',
            actorId: $actor->id,
        ));

        $initialMovementCount = StockMovement::query()->count();

        // Batch: valid +5 on A, invalid -10 on B (only 4 on hand)
        try {
            $service->recordMany([
                new StockLedgerEntryData(
                    warehouseId: $warehouse->id,
                    productId: $productA->id,
                    movementType: StockMovementType::TransferIn,
                    quantityDelta: 5,
                    unitCost: '25000.00',
                    referenceType: 'stock_transfer',
                    referenceId: 99,
                    referenceNumber: 'TRF-20261227-0099',
                    actorId: $actor->id,
                ),
                new StockLedgerEntryData(
                    warehouseId: $warehouse->id,
                    productId: $productB->id,
                    movementType: StockMovementType::AdjustmentOut,
                    quantityDelta: -10,
                    unitCost: null,
                    referenceType: 'stock_opname',
                    referenceId: 99,
                    referenceNumber: 'OPN-20261227-0099',
                    actorId: $actor->id,
                ),
            ]);

            $this->fail('Expected ValidationException for negative stock was not thrown.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('stock', $e->errors());
            $this->assertStringContainsString('SKU-BBB-02', $e->errors()['stock'][0]);
        }

        // Neither product A nor product B was mutated
        $this->assertDatabaseMissing('inventory_stocks', [
            'warehouse_id' => $warehouse->id,
            'product_id' => $productA->id,
        ]);

        $stockB = InventoryStock::query()
            ->where('warehouse_id', $warehouse->id)
            ->where('product_id', $productB->id)
            ->firstOrFail();
        $this->assertSame(4, $stockB->qty_on_hand);
        $this->assertSame($initialMovementCount, StockMovement::query()->count());

        // Unsorted multi-item batch succeeds cleanly in original caller order
        $movements = $service->recordMany([
            new StockLedgerEntryData(
                warehouseId: $warehouse->id,
                productId: $productB->id,
                movementType: StockMovementType::AdjustmentOut,
                quantityDelta: -2,
                unitCost: null,
                referenceType: 'stock_opname',
                referenceId: 100,
                referenceNumber: 'OPN-20261227-0100',
                actorId: $actor->id,
            ),
            new StockLedgerEntryData(
                warehouseId: $warehouse->id,
                productId: $productA->id,
                movementType: StockMovementType::OpeningStock,
                quantityDelta: 8,
                unitCost: '30000.00',
                referenceType: 'stock_opname',
                referenceId: 100,
                referenceNumber: 'OPN-20261227-0100',
                actorId: $actor->id,
            ),
        ]);

        $this->assertCount(2, $movements);
        $this->assertSame($productB->id, $movements[0]->product_id);
        $this->assertSame($productA->id, $movements[1]->product_id);
        $this->assertSame(2, $movements[0]->balance_after);
        $this->assertSame(8, $movements[1]->balance_after);
    }

    public function test_stock_movements_are_strictly_immutable_and_reject_zero_delta_or_sign_mismatch(): void
    {
        $service = app(StockLedgerService::class);
        $warehouse = Warehouse::factory()->create();
        $product = Product::factory()->create();
        $actor = User::factory()->create();

        $movement = $service->record(new StockLedgerEntryData(
            warehouseId: $warehouse->id,
            productId: $product->id,
            movementType: StockMovementType::OpeningStock,
            quantityDelta: 5,
            unitCost: '10000.00',
            referenceType: 'stock_opname',
            referenceId: 1,
            referenceNumber: 'OPN-20261227-0001',
            actorId: $actor->id,
        ));

        try {
            $movement->update(['notes' => 'hack']);
            $this->fail('Expected LogicException on update was not thrown.');
        } catch (LogicException $e) {
            $this->assertStringContainsString('immutable', $e->getMessage());
        }

        try {
            $movement->delete();
            $this->fail('Expected LogicException on delete was not thrown.');
        } catch (LogicException $e) {
            $this->assertStringContainsString('immutable', $e->getMessage());
        }

        // Zero delta rejected
        try {
            $service->record(new StockLedgerEntryData(
                warehouseId: $warehouse->id,
                productId: $product->id,
                movementType: StockMovementType::AdjustmentIn,
                quantityDelta: 0,
                unitCost: null,
                referenceType: 'stock_opname',
                referenceId: 2,
                referenceNumber: 'OPN-20261227-0002',
                actorId: $actor->id,
            ));
            $this->fail('Expected LogicException for zero delta was not thrown.');
        } catch (LogicException) {
            $this->addToAssertionCount(1);
        }

        // Sign mismatch rejected (+5 with TransferOut)
        try {
            $service->record(new StockLedgerEntryData(
                warehouseId: $warehouse->id,
                productId: $product->id,
                movementType: StockMovementType::TransferOut,
                quantityDelta: 5,
                unitCost: null,
                referenceType: 'stock_transfer',
                referenceId: 2,
                referenceNumber: 'TRF-20261227-0002',
                actorId: $actor->id,
            ));
            $this->fail('Expected LogicException for sign mismatch was not thrown.');
        } catch (LogicException) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_weighted_average_half_up_rounding_and_deterministic_row_lock_order(): void
    {
        // Half-up rounding boundary checks (no truncation, no float drift)
        // (1 * 0.00 + 2 * 100.00) / 3 = 200.00 / 3 = 66.6666... -> 66.67
        $this->assertSame('66.67', StockLedgerService::calculateWeightedAverage(1, '0.00', 2, '100.00'));
        // (199 * 0.00 + 1 * 1.00) / 200 = 1.00 / 200 = 0.005 -> exact half-cent rounds up to 0.01
        $this->assertSame('0.01', StockLedgerService::calculateWeightedAverage(199, '0.00', 1, '1.00'));
        // (10 * 100000.00 + 5 * 110000.00) / 15 = 1550000 / 15 = 103333.3333... -> 103333.33
        $this->assertSame('103333.33', StockLedgerService::calculateWeightedAverage(10, '100000.00', 5, '110000.00'));

        // Deterministic FOR UPDATE row locking in (warehouse_id ASC, product_id ASC) order
        $service = app(StockLedgerService::class);
        $wh1 = Warehouse::factory()->create();
        $wh2 = Warehouse::factory()->create();
        $p1 = Product::factory()->create();
        $p2 = Product::factory()->create();
        $actor = User::factory()->create();

        $lockPairs = [];
        DB::listen(static function (QueryExecuted $query) use (&$lockPairs): void {
            if (str_contains(strtolower($query->sql), 'inventory_stocks') && str_contains(strtolower($query->sql), 'for update')) {
                $lockPairs[] = [(int) $query->bindings[0], (int) $query->bindings[1]];
            }
        });

        // Pass entries in intentionally unsorted reverse order: (wh2,p2), (wh1,p2), (wh2,p1), (wh1,p1)
        $service->recordMany([
            new StockLedgerEntryData($wh2->id, $p2->id, StockMovementType::OpeningStock, 1, '10.00', 'stock_opname', 1, 'OPN-1', $actor->id),
            new StockLedgerEntryData($wh1->id, $p2->id, StockMovementType::OpeningStock, 1, '10.00', 'stock_opname', 1, 'OPN-1', $actor->id),
            new StockLedgerEntryData($wh2->id, $p1->id, StockMovementType::OpeningStock, 1, '10.00', 'stock_opname', 1, 'OPN-1', $actor->id),
            new StockLedgerEntryData($wh1->id, $p1->id, StockMovementType::OpeningStock, 1, '10.00', 'stock_opname', 1, 'OPN-1', $actor->id),
        ]);

        $expectedOrder = [
            [$wh1->id, $p1->id],
            [$wh1->id, $p2->id],
            [$wh2->id, $p1->id],
            [$wh2->id, $p2->id],
        ];
        usort($expectedOrder, static fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

        $this->assertSame($expectedOrder, $lockPairs);
    }

    public function test_record_many_chains_same_pair_entries_and_database_checks_enforce_invariants(): void
    {
        $service = app(StockLedgerService::class);
        $warehouse = Warehouse::factory()->create();
        $product = Product::factory()->create();
        $actor = User::factory()->create();

        $this->assertSame([], $service->recordMany([]));
        $this->assertSame('Opening Stock', StockMovementType::OpeningStock->label());
        $this->assertSame('Transfer Cancel In', StockMovementType::TransferCancelIn->label());

        // Same (warehouse_id, product_id) chained within a single recordMany call
        $movements = $service->recordMany([
            new StockLedgerEntryData($warehouse->id, $product->id, StockMovementType::OpeningStock, 10, '100.00', 'stock_opname', 1, 'OPN-1', $actor->id),
            new StockLedgerEntryData($warehouse->id, $product->id, StockMovementType::TransferIn, 5, '110.00', 'stock_transfer', 2, 'TRF-2', $actor->id),
            new StockLedgerEntryData($warehouse->id, $product->id, StockMovementType::TransferOut, -5, null, 'stock_transfer', 3, 'TRF-3', $actor->id),
        ]);

        $this->assertCount(3, $movements);
        $this->assertSame(0, $movements[0]->balance_before);
        $this->assertSame(10, $movements[0]->balance_after);
        $this->assertSame(10, $movements[1]->balance_before);
        $this->assertSame(15, $movements[1]->balance_after);
        $this->assertSame('103.33', $movements[1]->average_cost_after);
        $this->assertSame(15, $movements[2]->balance_before);
        $this->assertSame(10, $movements[2]->balance_after);
        $this->assertSame('103.33', $movements[2]->unit_cost);
        $this->assertSame('103.33', $movements[2]->average_cost_after);
        $this->assertTrue($movements[0]->warehouse->is($warehouse));
        $this->assertTrue($movements[0]->product->is($product));
        $this->assertTrue($movements[0]->actor->is($actor));

        $stock = InventoryStock::query()
            ->where('warehouse_id', $warehouse->id)
            ->where('product_id', $product->id)
            ->firstOrFail();
        $this->assertTrue($stock->warehouse->is($warehouse));
        $this->assertTrue($stock->product->is($product));

        // PostgreSQL CHECK constraint rejects negative inventory_stocks.qty_on_hand even on raw SQL
        $this->assertPostgresCheckViolation(
            'inventory_stocks_qty_on_hand_check',
            static fn () => DB::table('inventory_stocks')->where('id', $stock->id)->update(['qty_on_hand' => -1]),
        );

        // PostgreSQL CHECK constraint rejects invalid balance_after equation on raw SQL
        $this->assertPostgresCheckViolation(
            'stock_movements_balance_equation_check',
            static fn () => DB::table('stock_movements')->insert([
                'warehouse_id' => $warehouse->id,
                'product_id' => $product->id,
                'movement_type' => StockMovementType::AdjustmentIn->value,
                'quantity_delta' => 5,
                'balance_before' => 10,
                'balance_after' => 99,
                'unit_cost' => '100.00',
                'average_cost_after' => '100.00',
                'reference_type' => 'stock_opname',
                'reference_id' => 9,
                'reference_number' => 'OPN-9',
                'actor_id' => $actor->id,
                'occurred_at' => now(),
                'created_at' => now(),
            ]),
        );
    }

    public function test_goods_receipt_in_recalculates_weighted_average_and_cancel_out_performs_true_cost_reversal(): void
    {
        $service = app(StockLedgerService::class);
        $warehouse = Warehouse::factory()->create();
        $product = Product::factory()->create(['sku' => 'ELK-GR-01']);
        $actor = User::factory()->create();

        // 1. OpeningStock +10 @ '100000.00' -> qty=10, avg='100000.00'
        $service->record(new StockLedgerEntryData(
            warehouseId: $warehouse->id,
            productId: $product->id,
            movementType: StockMovementType::OpeningStock,
            quantityDelta: 10,
            unitCost: '100000.00',
            referenceType: 'stock_opname',
            referenceId: 1,
            referenceNumber: 'OPN-20261227-0001',
            actorId: $actor->id,
        ));

        // 2. GoodsReceiptIn +10 @ '200000.00' -> qty=20, avg='150000.00'
        $grIn = $service->record(new StockLedgerEntryData(
            warehouseId: $warehouse->id,
            productId: $product->id,
            movementType: StockMovementType::GoodsReceiptIn,
            quantityDelta: 10,
            unitCost: '200000.00',
            referenceType: 'goods_receipt',
            referenceId: 50,
            referenceNumber: 'GRN-20261227-0001',
            actorId: $actor->id,
        ));

        $this->assertSame(10, $grIn->balance_before);
        $this->assertSame(20, $grIn->balance_after);
        $this->assertSame('200000.00', $grIn->unit_cost);
        $this->assertSame('150000.00', $grIn->average_cost_after);

        // 3. GoodsReceiptCancelOut -10 @ '200000.00' -> qty=10, avg='100000.00' (True Cost Reversal)
        $grCancel1 = $service->record(new StockLedgerEntryData(
            warehouseId: $warehouse->id,
            productId: $product->id,
            movementType: StockMovementType::GoodsReceiptCancelOut,
            quantityDelta: -10,
            unitCost: '200000.00',
            referenceType: 'goods_receipt',
            referenceId: 50,
            referenceNumber: 'GRN-20261227-0001',
            actorId: $actor->id,
        ));

        $this->assertSame(20, $grCancel1->balance_before);
        $this->assertSame(10, $grCancel1->balance_after);
        $this->assertSame('200000.00', $grCancel1->unit_cost);
        $this->assertSame('100000.00', $grCancel1->average_cost_after);

        // 4. GoodsReceiptCancelOut -10 @ '100000.00' -> qty=0, avg='100000.00' (retained at zero qty)
        $grCancel2 = $service->record(new StockLedgerEntryData(
            warehouseId: $warehouse->id,
            productId: $product->id,
            movementType: StockMovementType::GoodsReceiptCancelOut,
            quantityDelta: -10,
            unitCost: '100000.00',
            referenceType: 'goods_receipt',
            referenceId: 51,
            referenceNumber: 'GRN-20261227-0002',
            actorId: $actor->id,
        ));

        $this->assertSame(10, $grCancel2->balance_before);
        $this->assertSame(0, $grCancel2->balance_after);
        $this->assertSame('100000.00', $grCancel2->unit_cost);
        $this->assertSame('100000.00', $grCancel2->average_cost_after);

        $stock = InventoryStock::query()
            ->where('warehouse_id', $warehouse->id)
            ->where('product_id', $product->id)
            ->firstOrFail();
        $this->assertSame(0, $stock->qty_on_hand);
        $this->assertSame('100000.00', $stock->average_cost);

        // Half-up rounding check on reversed average: (10*100.00 - 4*50.00) / 6 = 800/6 = 133.3333 -> '133.33'
        $this->assertSame('133.33', StockLedgerService::calculateReversedAverage(10, '100.00', 4, '50.00'));
        // (10*100.00 - 7*100.01) / 3 = 299.93 / 3 = 99.9766... -> '99.98'
        $this->assertSame('99.98', StockLedgerService::calculateReversedAverage(10, '100.00', 7, '100.01'));
    }

    public function test_goods_receipt_cancel_out_rejects_negative_remaining_inventory_value_atomically(): void
    {
        $service = app(StockLedgerService::class);
        $warehouse = Warehouse::factory()->create();
        $product = Product::factory()->create(['sku' => 'ELK-REV-01']);
        $actor = User::factory()->create();

        // OpeningStock +10 @ '100000.00' -> 10 @ '100000.00'
        $service->record(new StockLedgerEntryData(
            warehouseId: $warehouse->id,
            productId: $product->id,
            movementType: StockMovementType::OpeningStock,
            quantityDelta: 10,
            unitCost: '100000.00',
            referenceType: 'stock_opname',
            referenceId: 1,
            referenceNumber: 'OPN-20261227-0001',
            actorId: $actor->id,
        ));

        // GoodsReceiptIn +5 @ '500000.00' -> 15 @ '233333.33'
        $grIn = $service->record(new StockLedgerEntryData(
            warehouseId: $warehouse->id,
            productId: $product->id,
            movementType: StockMovementType::GoodsReceiptIn,
            quantityDelta: 5,
            unitCost: '500000.00',
            referenceType: 'goods_receipt',
            referenceId: 60,
            referenceNumber: 'GRN-20261227-0060',
            actorId: $actor->id,
        ));
        $this->assertSame('233333.33', $grIn->average_cost_after);

        // TransferOut -5 -> 10 @ '233333.33' (total value '2333333.30')
        $service->record(new StockLedgerEntryData(
            warehouseId: $warehouse->id,
            productId: $product->id,
            movementType: StockMovementType::TransferOut,
            quantityDelta: -5,
            unitCost: null,
            referenceType: 'stock_transfer',
            referenceId: 61,
            referenceNumber: 'TRF-20261227-0061',
            actorId: $actor->id,
        ));

        $movementCountBefore = StockMovement::query()->count();

        // GoodsReceiptCancelOut -5 @ '500000.00' ('2500000.00') -> new_total_value = '-166666.70' < 0
        try {
            $service->record(new StockLedgerEntryData(
                warehouseId: $warehouse->id,
                productId: $product->id,
                movementType: StockMovementType::GoodsReceiptCancelOut,
                quantityDelta: -5,
                unitCost: '500000.00',
                referenceType: 'goods_receipt',
                referenceId: 60,
                referenceNumber: 'GRN-20261227-0060',
                actorId: $actor->id,
            ));

            $this->fail('Expected ValidationException for negative remaining inventory value was not thrown.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('stock', $e->errors());
        }

        $stock = InventoryStock::query()
            ->where('warehouse_id', $warehouse->id)
            ->where('product_id', $product->id)
            ->firstOrFail();
        $this->assertSame(10, $stock->qty_on_hand);
        $this->assertSame('233333.33', $stock->average_cost);
        $this->assertSame($movementCountBefore, StockMovement::query()->count());

        // Zero-qty remaining with negative remaining value must also be rejected
        try {
            StockLedgerService::calculateReversedAverage(5, '100000.00', 5, '200000.00');
            $this->fail('Expected ValidationException when zero-qty reversal leaves negative total value.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('stock', $e->errors());
        }

        // Null or non-positive unitCost on GoodsReceiptCancelOut is rejected
        try {
            $service->record(new StockLedgerEntryData(
                warehouseId: $warehouse->id,
                productId: $product->id,
                movementType: StockMovementType::GoodsReceiptCancelOut,
                quantityDelta: -1,
                unitCost: '0.00',
                referenceType: 'goods_receipt',
                referenceId: 60,
                referenceNumber: 'GRN-20261227-0060',
                actorId: $actor->id,
            ));
            $this->fail('Expected LogicException for zero unitCost on GoodsReceiptCancelOut.');
        } catch (LogicException) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_delivery_order_out_uses_moving_average_and_cancel_in_allows_zero_unit_cost(): void
    {
        $this->assertSame('Delivery Order Out', StockMovementType::DeliveryOrderOut->label());
        $this->assertFalse(StockMovementType::DeliveryOrderOut->isInbound());
        $this->assertFalse(StockMovementType::DeliveryOrderOut->recalculatesMovingAverage());
        $this->assertFalse(StockMovementType::DeliveryOrderOut->isCostReversalOutbound());

        $this->assertSame('Delivery Order Cancel In', StockMovementType::DeliveryOrderCancelIn->label());
        $this->assertTrue(StockMovementType::DeliveryOrderCancelIn->isInbound());
        $this->assertTrue(StockMovementType::DeliveryOrderCancelIn->recalculatesMovingAverage());
        $this->assertFalse(StockMovementType::DeliveryOrderCancelIn->isCostReversalOutbound());

        $service = app(StockLedgerService::class);
        $warehouse = Warehouse::factory()->create();
        $product = Product::factory()->create(['sku' => 'ELK-DO-01']);
        $actor = User::factory()->create();

        // 1. OpeningStock +10 @ '0.00' -> qty=10, avg='0.00'
        $service->record(new StockLedgerEntryData(
            warehouseId: $warehouse->id,
            productId: $product->id,
            movementType: StockMovementType::OpeningStock,
            quantityDelta: 10,
            unitCost: '0.00',
            referenceType: 'stock_opname',
            referenceId: 1,
            referenceNumber: 'OPN-20261228-0001',
            actorId: $actor->id,
        ));

        // 2. DeliveryOrderOut -4 (unitCost=null, ref 'delivery_order') -> movement.unit_cost='0.00', qty=6, avg='0.00'
        $doOut1 = $service->record(new StockLedgerEntryData(
            warehouseId: $warehouse->id,
            productId: $product->id,
            movementType: StockMovementType::DeliveryOrderOut,
            quantityDelta: -4,
            unitCost: null,
            referenceType: 'delivery_order',
            referenceId: 101,
            referenceNumber: 'DO-20261228-0001',
            actorId: $actor->id,
        ));

        $this->assertSame(10, $doOut1->balance_before);
        $this->assertSame(6, $doOut1->balance_after);
        $this->assertSame('0.00', $doOut1->unit_cost);
        $this->assertSame('0.00', $doOut1->average_cost_after);

        // 3. DeliveryOrderCancelIn +4 with unitCost='0.00' -> succeeds (no LogicException!), qty=10, average_cost_after='0.00'
        $doCancel1 = $service->record(new StockLedgerEntryData(
            warehouseId: $warehouse->id,
            productId: $product->id,
            movementType: StockMovementType::DeliveryOrderCancelIn,
            quantityDelta: 4,
            unitCost: '0.00',
            referenceType: 'delivery_order',
            referenceId: 101,
            referenceNumber: 'DO-20261228-0001',
            actorId: $actor->id,
        ));

        $this->assertSame(6, $doCancel1->balance_before);
        $this->assertSame(10, $doCancel1->balance_after);
        $this->assertSame('0.00', $doCancel1->unit_cost);
        $this->assertSame('0.00', $doCancel1->average_cost_after);

        // 4. GoodsReceiptIn +10 @ '200000.00' -> qty=20, avg='100000.00'
        $grIn = $service->record(new StockLedgerEntryData(
            warehouseId: $warehouse->id,
            productId: $product->id,
            movementType: StockMovementType::GoodsReceiptIn,
            quantityDelta: 10,
            unitCost: '200000.00',
            referenceType: 'goods_receipt',
            referenceId: 201,
            referenceNumber: 'GRN-20261228-0001',
            actorId: $actor->id,
        ));

        $this->assertSame(20, $grIn->balance_after);
        $this->assertSame('100000.00', $grIn->average_cost_after);

        // 5. DeliveryOrderOut -5 -> movement.unit_cost='100000.00', qty=15, avg='100000.00'
        $doOut2 = $service->record(new StockLedgerEntryData(
            warehouseId: $warehouse->id,
            productId: $product->id,
            movementType: StockMovementType::DeliveryOrderOut,
            quantityDelta: -5,
            unitCost: null,
            referenceType: 'delivery_order',
            referenceId: 102,
            referenceNumber: 'DO-20261228-0002',
            actorId: $actor->id,
        ));

        $this->assertSame(15, $doOut2->balance_after);
        $this->assertSame('100000.00', $doOut2->unit_cost);
        $this->assertSame('100000.00', $doOut2->average_cost_after);

        // 6. DeliveryOrderCancelIn +5 with unitCost='100000.00' -> qty=20, weighted avg='100000.00'
        $doCancel2 = $service->record(new StockLedgerEntryData(
            warehouseId: $warehouse->id,
            productId: $product->id,
            movementType: StockMovementType::DeliveryOrderCancelIn,
            quantityDelta: 5,
            unitCost: '100000.00',
            referenceType: 'delivery_order',
            referenceId: 102,
            referenceNumber: 'DO-20261228-0002',
            actorId: $actor->id,
        ));

        $this->assertSame(20, $doCancel2->balance_after);
        $this->assertSame('100000.00', $doCancel2->unit_cost);
        $this->assertSame('100000.00', $doCancel2->average_cost_after);

        // 7. DeliveryOrderOut -25 (exceeds 20) -> throws ValidationException (422), qty remains 20
        try {
            $service->record(new StockLedgerEntryData(
                warehouseId: $warehouse->id,
                productId: $product->id,
                movementType: StockMovementType::DeliveryOrderOut,
                quantityDelta: -25,
                unitCost: null,
                referenceType: 'delivery_order',
                referenceId: 103,
                referenceNumber: 'DO-20261228-0003',
                actorId: $actor->id,
            ));

            $this->fail('Expected ValidationException for insufficient stock on DeliveryOrderOut.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('stock', $e->errors());
        }

        $stock = InventoryStock::query()
            ->where('warehouse_id', $warehouse->id)
            ->where('product_id', $product->id)
            ->firstOrFail();
        $this->assertSame(20, $stock->qty_on_hand);
        $this->assertSame('100000.00', $stock->average_cost);
    }

    private function assertPostgresCheckViolation(string $constraintName, callable $probe): void
    {
        try {
            DB::transaction($probe);
            $this->fail("Expected QueryException for PostgreSQL CHECK constraint [{$constraintName}].");
        } catch (QueryException $e) {
            $this->assertSame('23514', (string) $e->getCode());
            $this->assertStringContainsString($constraintName, $e->getMessage());
        }
    }
}
