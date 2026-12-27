<?php

namespace Database\Seeders;

use App\Enums\StockMovementType;
use App\Enums\StockOpnameStatus;
use App\Enums\StockOpnameType;
use App\Enums\StockTransferStatus;
use App\Models\InventoryStock;
use App\Models\Product;
use App\Models\StockOpname;
use App\Models\StockOpnameItem;
use App\Models\StockTransfer;
use App\Models\StockTransferItem;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Inventory\StockLedgerEntryData;
use App\Services\Inventory\StockLedgerService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class InventorySeeder extends Seeder
{
    private const PERIOD_KEY = '20261227';

    private const OPNAME_JKT_OPENING = 'OPN-20261227-0001';

    private const OPNAME_SBY_OPENING = 'OPN-20261227-0002';

    private const TRANSFER_RECEIVED = 'TRF-20261227-0001';

    private const TRANSFER_SHIPPED = 'TRF-20261227-0002';

    private const TRANSFER_DRAFT = 'TRF-20261227-0003';

    private const OPNAME_JKT_PERIODIC_APPROVED = 'OPN-20261227-0003';

    private const OPNAME_JKT_PERIODIC_PENDING = 'OPN-20261227-0004';

    public function run(): void
    {
        /** @var StockLedgerService $ledger */
        $ledger = app(StockLedgerService::class);

        $jkt = Warehouse::query()->where('code', 'WH-JKT-01')->firstOrFail();
        $sby = Warehouse::query()->where('code', 'WH-SBY-01')->firstOrFail();
        $manager = User::query()->where('email', 'manager@titanium-erp.test')->firstOrFail();
        $warehouseStaff = User::query()->where('email', 'warehouse@titanium-erp.test')->firstOrFail();

        /** @var Collection<string, Product> $products */
        $products = Product::query()
            ->where('is_active', true)
            ->get()
            ->keyBy('sku');

        $baseDate = CarbonImmutable::create(2026, 12, 27, 8, 0, 0, config('app.timezone'));

        // 1. Opening Stock — Jakarta (8 of 9 active SKUs; PPE-KIT-STD deliberately uninitialized)
        $this->seedOpeningStock(
            ledger: $ledger,
            opnameNumber: self::OPNAME_JKT_OPENING,
            warehouse: $jkt,
            actor: $manager,
            products: $products,
            lines: [
                ['sku' => 'ELK-CBL-NYM315', 'qty' => 80, 'unit_cost' => '685000.00', 'notes' => 'Initial main rack A1 balance.'],
                ['sku' => 'ELK-CBL-NYY425', 'qty' => 32, 'unit_cost' => '1450000.00', 'notes' => 'Initial heavy cable bay balance.'],
                ['sku' => 'ELK-MCB-1P16', 'qty' => 250, 'unit_cost' => '42000.00', 'notes' => 'Initial electrical bin balance.'],
                ['sku' => 'FST-BLT-M12SS', 'qty' => 60, 'unit_cost' => '285000.00', 'notes' => 'Initial fastener shelf B1 balance.'],
                ['sku' => 'FST-ANC-M10ZN', 'qty' => 90, 'unit_cost' => '165000.00', 'notes' => 'Initial fastener shelf B2 balance.'],
                ['sku' => 'LUB-HYD-ISO46', 'qty' => 12, 'unit_cost' => '4850000.00', 'notes' => 'Initial drum bay C1 balance.'],
                ['sku' => 'LUB-GRS-EP2', 'qty' => 4, 'unit_cost' => '5200000.00', 'notes' => 'Initial grease drum stock (below min stock).'],
                ['sku' => 'PPE-HLM-IND', 'qty' => 75, 'unit_cost' => '62000.00', 'notes' => 'Initial PPE aisle stock (below min stock).'],
            ],
            countedAt: $baseDate,
            submittedAt: $baseDate->addMinutes(30),
            approvedAt: $baseDate->addHour(),
            notes: 'Initial go-live opening stock for Jakarta Central Warehouse. PPE-KIT-STD omitted pending first shipment.',
        );

        // 2. Opening Stock — Surabaya (6 active SKUs; different unit_cost on NYM315 & BLT-M12SS)
        $this->seedOpeningStock(
            ledger: $ledger,
            opnameNumber: self::OPNAME_SBY_OPENING,
            warehouse: $sby,
            actor: $manager,
            products: $products,
            lines: [
                ['sku' => 'ELK-CBL-NYM315', 'qty' => 10, 'unit_cost' => '700000.00', 'notes' => 'Regional opening cost includes East Java freight.'],
                ['sku' => 'ELK-CBL-NYY425', 'qty' => 12, 'unit_cost' => '1450000.00', 'notes' => 'Initial Surabaya cable stock.'],
                ['sku' => 'ELK-MCB-1P16', 'qty' => 120, 'unit_cost' => '42000.00', 'notes' => 'Initial Surabaya MCB stock.'],
                ['sku' => 'FST-BLT-M12SS', 'qty' => 20, 'unit_cost' => '295000.00', 'notes' => 'Regional opening cost from local spot purchase.'],
                ['sku' => 'LUB-HYD-ISO46', 'qty' => 6, 'unit_cost' => '4850000.00', 'notes' => 'Initial Surabaya hydraulic oil drums.'],
                ['sku' => 'PPE-HLM-IND', 'qty' => 50, 'unit_cost' => '62000.00', 'notes' => 'Initial Surabaya safety helmet stock.'],
            ],
            countedAt: $baseDate,
            submittedAt: $baseDate->addMinutes(90),
            approvedAt: $baseDate->addHours(2),
            notes: 'Initial go-live opening stock for Surabaya Branch Warehouse.',
        );

        // 3. Received Stock Transfer — Jakarta -> Surabaya (updates Surabaya moving average cost)
        $this->seedTransfer(
            ledger: $ledger,
            transferNumber: self::TRANSFER_RECEIVED,
            source: $jkt,
            destination: $sby,
            creator: $warehouseStaff,
            shipper: $warehouseStaff,
            receiver: $manager,
            products: $products,
            lines: [
                ['sku' => 'ELK-CBL-NYM315', 'qty' => 15, 'notes' => 'Branch replenishment batch for East Java contractors.'],
                ['sku' => 'FST-BLT-M12SS', 'qty' => 12, 'notes' => 'Stainless fastener replenishment.'],
            ],
            status: StockTransferStatus::Received,
            shippedAt: $baseDate->addHours(3),
            receivedAt: $baseDate->addHours(6),
            notes: 'Weekly Jakarta to Surabaya replenishment shipment — received complete.',
        );

        // 4. Shipped (In-Transit) Stock Transfer — Jakarta -> Surabaya
        $this->seedTransfer(
            ledger: $ledger,
            transferNumber: self::TRANSFER_SHIPPED,
            source: $jkt,
            destination: $sby,
            creator: $warehouseStaff,
            shipper: $warehouseStaff,
            receiver: null,
            products: $products,
            lines: [
                ['sku' => 'ELK-CBL-NYY425', 'qty' => 10, 'notes' => 'Dispatched via overland freight carrier.'],
                ['sku' => 'ELK-MCB-1P16', 'qty' => 40, 'notes' => 'Packed in sealed carton #SBY-204.'],
            ],
            status: StockTransferStatus::Shipped,
            shippedAt: $baseDate->addHours(7),
            receivedAt: null,
            notes: 'In-transit shipment awaiting Surabaya receiving confirmation.',
        );

        // 5. Draft Stock Transfer — Jakarta -> Surabaya (no ledger movements)
        $this->seedTransfer(
            ledger: $ledger,
            transferNumber: self::TRANSFER_DRAFT,
            source: $jkt,
            destination: $sby,
            creator: $warehouseStaff,
            shipper: null,
            receiver: null,
            products: $products,
            lines: [
                ['sku' => 'FST-ANC-M10ZN', 'qty' => 10, 'notes' => 'Planned restock allocation.'],
                ['sku' => 'LUB-HYD-ISO46', 'qty' => 2, 'notes' => 'Pending forklift scheduling.'],
            ],
            status: StockTransferStatus::Draft,
            shippedAt: null,
            receivedAt: null,
            notes: 'Draft transfer prepared for next Surabaya dispatch window.',
        );

        // 6. Approved Periodic Count — Jakarta (1 deficit adjustment_out + 1 zero-diff line)
        $this->seedApprovedPeriodicCount(
            ledger: $ledger,
            opnameNumber: self::OPNAME_JKT_PERIODIC_APPROVED,
            warehouse: $jkt,
            submitter: $warehouseStaff,
            approver: $manager,
            products: $products,
            lines: [
                ['sku' => 'LUB-HYD-ISO46', 'delta' => -2, 'notes' => 'Two drums damaged (leaking seal) written off during inspection.'],
                ['sku' => 'PPE-HLM-IND', 'delta' => 0, 'notes' => 'Physical count verified intact with zero variance.'],
            ],
            countedAt: $baseDate,
            submittedAt: $baseDate->addHours(8),
            approvedAt: $baseDate->addMinutes(510),
            notes: 'Quarterly spot check covering lubricant drums and safety helmets.',
        );

        // 7. Pending Approval Periodic Count — Jakarta (seeded LAST using live qty_on_hand, disjoint from shipped transfer)
        $this->seedPendingPeriodicCount(
            opnameNumber: self::OPNAME_JKT_PERIODIC_PENDING,
            warehouse: $jkt,
            submitter: $warehouseStaff,
            products: $products,
            lines: [
                ['sku' => 'ELK-CBL-NYM315', 'delta' => 2, 'notes' => 'Two additional sealed rolls located in rack B2.'],
                ['sku' => 'FST-ANC-M10ZN', 'delta' => -2, 'notes' => 'Two boxes short during afternoon recount.'],
            ],
            countedAt: $baseDate,
            submittedAt: $baseDate->addHours(9),
            notes: 'Cycle count submitted by Jakarta warehouse supervisor awaiting manager approval.',
        );

        $this->syncDocumentSequence('OPN', self::PERIOD_KEY, 4);
        $this->syncDocumentSequence('TRF', self::PERIOD_KEY, 3);
    }

    /**
     * @param  Collection<string, Product>  $products
     * @param  list<array{sku: string, qty: int, unit_cost: string, notes: string}>  $lines
     */
    private function seedOpeningStock(
        StockLedgerService $ledger,
        string $opnameNumber,
        Warehouse $warehouse,
        User $actor,
        Collection $products,
        array $lines,
        CarbonImmutable $countedAt,
        CarbonImmutable $submittedAt,
        CarbonImmutable $approvedAt,
        string $notes,
    ): void {
        DB::transaction(function () use (
            $ledger,
            $opnameNumber,
            $warehouse,
            $actor,
            $products,
            $lines,
            $countedAt,
            $submittedAt,
            $approvedAt,
            $notes,
        ): void {
            if (StockOpname::query()->where('opname_number', $opnameNumber)->exists()) {
                return;
            }

            $opname = StockOpname::query()->create([
                'opname_number' => $opnameNumber,
                'warehouse_id' => $warehouse->id,
                'type' => StockOpnameType::OpeningStock,
                'status' => StockOpnameStatus::Approved,
                'counted_at' => $countedAt->toDateString(),
                'notes' => $notes,
                'created_by' => $actor->id,
                'submitted_by' => $actor->id,
                'submitted_at' => $submittedAt,
                'approved_by' => $actor->id,
                'approved_at' => $approvedAt,
            ]);

            $entries = [];

            foreach ($lines as $line) {
                $product = $products->get($line['sku']);
                $normalizedCost = bcadd($line['unit_cost'], '0', 2);

                StockOpnameItem::query()->create([
                    'stock_opname_id' => $opname->id,
                    'product_id' => $product->id,
                    'system_qty' => 0,
                    'counted_qty' => $line['qty'],
                    'difference_qty' => $line['qty'],
                    'unit_cost' => $normalizedCost,
                    'notes' => $line['notes'],
                ]);

                $entries[] = new StockLedgerEntryData(
                    warehouseId: (int) $warehouse->id,
                    productId: (int) $product->id,
                    movementType: StockMovementType::OpeningStock,
                    quantityDelta: $line['qty'],
                    unitCost: $normalizedCost,
                    referenceType: 'stock_opname',
                    referenceId: (int) $opname->id,
                    referenceNumber: $opname->opname_number,
                    actorId: (int) $actor->id,
                    notes: $line['notes'],
                    occurredAt: $approvedAt,
                );
            }

            $ledger->recordMany($entries);
        });
    }

    /**
     * @param  Collection<string, Product>  $products
     * @param  list<array{sku: string, qty: int, notes: string}>  $lines
     */
    private function seedTransfer(
        StockLedgerService $ledger,
        string $transferNumber,
        Warehouse $source,
        Warehouse $destination,
        User $creator,
        ?User $shipper,
        ?User $receiver,
        Collection $products,
        array $lines,
        StockTransferStatus $status,
        ?CarbonImmutable $shippedAt,
        ?CarbonImmutable $receivedAt,
        string $notes,
    ): void {
        DB::transaction(function () use (
            $ledger,
            $transferNumber,
            $source,
            $destination,
            $creator,
            $shipper,
            $receiver,
            $products,
            $lines,
            $status,
            $shippedAt,
            $receivedAt,
            $notes,
        ): void {
            if (StockTransfer::query()->where('transfer_number', $transferNumber)->exists()) {
                return;
            }

            $transfer = StockTransfer::query()->create([
                'transfer_number' => $transferNumber,
                'source_warehouse_id' => $source->id,
                'destination_warehouse_id' => $destination->id,
                'status' => $status,
                'notes' => $notes,
                'created_by' => $creator->id,
                'shipped_by' => $shipper?->id,
                'shipped_at' => $shippedAt,
                'received_by' => $receiver?->id,
                'received_at' => $receivedAt,
            ]);

            /** @var list<StockTransferItem> $items */
            $items = [];

            foreach ($lines as $line) {
                $product = $products->get($line['sku']);

                $items[] = StockTransferItem::query()->create([
                    'stock_transfer_id' => $transfer->id,
                    'product_id' => $product->id,
                    'quantity' => $line['qty'],
                    'unit_cost' => null,
                    'notes' => $line['notes'],
                ]);
            }

            if ($status === StockTransferStatus::Draft) {
                return;
            }

            $outEntries = array_map(
                static fn (StockTransferItem $item): StockLedgerEntryData => new StockLedgerEntryData(
                    warehouseId: (int) $source->id,
                    productId: (int) $item->product_id,
                    movementType: StockMovementType::TransferOut,
                    quantityDelta: -((int) $item->quantity),
                    unitCost: null,
                    referenceType: 'stock_transfer',
                    referenceId: (int) $transfer->id,
                    referenceNumber: $transfer->transfer_number,
                    actorId: (int) $shipper->id,
                    notes: $item->notes,
                    occurredAt: $shippedAt,
                ),
                $items,
            );

            $outMovements = $ledger->recordMany($outEntries);

            foreach ($items as $index => $item) {
                $item->update([
                    'unit_cost' => bcadd((string) $outMovements[$index]->unit_cost, '0', 2),
                ]);
            }

            if ($status !== StockTransferStatus::Received) {
                return;
            }

            $inEntries = array_map(
                static fn (StockTransferItem $item): StockLedgerEntryData => new StockLedgerEntryData(
                    warehouseId: (int) $destination->id,
                    productId: (int) $item->product_id,
                    movementType: StockMovementType::TransferIn,
                    quantityDelta: (int) $item->quantity,
                    unitCost: bcadd((string) $item->unit_cost, '0', 2),
                    referenceType: 'stock_transfer',
                    referenceId: (int) $transfer->id,
                    referenceNumber: $transfer->transfer_number,
                    actorId: (int) $receiver->id,
                    notes: $item->notes,
                    occurredAt: $receivedAt,
                ),
                $items,
            );

            $ledger->recordMany($inEntries);
        });
    }

    /**
     * @param  Collection<string, Product>  $products
     * @param  list<array{sku: string, delta: int, notes: string}>  $lines
     */
    private function seedApprovedPeriodicCount(
        StockLedgerService $ledger,
        string $opnameNumber,
        Warehouse $warehouse,
        User $submitter,
        User $approver,
        Collection $products,
        array $lines,
        CarbonImmutable $countedAt,
        CarbonImmutable $submittedAt,
        CarbonImmutable $approvedAt,
        string $notes,
    ): void {
        DB::transaction(function () use (
            $ledger,
            $opnameNumber,
            $warehouse,
            $submitter,
            $approver,
            $products,
            $lines,
            $countedAt,
            $submittedAt,
            $approvedAt,
            $notes,
        ): void {
            if (StockOpname::query()->where('opname_number', $opnameNumber)->exists()) {
                return;
            }

            $opname = StockOpname::query()->create([
                'opname_number' => $opnameNumber,
                'warehouse_id' => $warehouse->id,
                'type' => StockOpnameType::PeriodicCount,
                'status' => StockOpnameStatus::Approved,
                'counted_at' => $countedAt->toDateString(),
                'notes' => $notes,
                'created_by' => $submitter->id,
                'submitted_by' => $submitter->id,
                'submitted_at' => $submittedAt,
                'approved_by' => $approver->id,
                'approved_at' => $approvedAt,
            ]);

            /** @var list<StockOpnameItem> $adjustedItems */
            $adjustedItems = [];
            /** @var list<StockLedgerEntryData> $entries */
            $entries = [];

            foreach ($lines as $line) {
                $product = $products->get($line['sku']);
                $stock = InventoryStock::query()
                    ->where('warehouse_id', $warehouse->id)
                    ->where('product_id', $product->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $systemQty = (int) $stock->qty_on_hand;
                $countedQty = $systemQty + $line['delta'];
                $avgCost = bcadd((string) $stock->average_cost, '0', 2);

                $item = StockOpnameItem::query()->create([
                    'stock_opname_id' => $opname->id,
                    'product_id' => $product->id,
                    'system_qty' => $systemQty,
                    'counted_qty' => $countedQty,
                    'difference_qty' => $line['delta'],
                    'unit_cost' => $line['delta'] === 0 ? '0.00' : $avgCost,
                    'notes' => $line['notes'],
                ]);

                if ($line['delta'] !== 0) {
                    $isSurplus = $line['delta'] > 0;
                    $adjustedItems[] = $item;
                    $entries[] = new StockLedgerEntryData(
                        warehouseId: (int) $warehouse->id,
                        productId: (int) $product->id,
                        movementType: $isSurplus ? StockMovementType::AdjustmentIn : StockMovementType::AdjustmentOut,
                        quantityDelta: $line['delta'],
                        unitCost: null,
                        referenceType: 'stock_opname',
                        referenceId: (int) $opname->id,
                        referenceNumber: $opname->opname_number,
                        actorId: (int) $approver->id,
                        notes: $line['notes'],
                        fallbackUnitCost: $isSurplus ? bcadd((string) $product->purchase_price, '0', 2) : null,
                        occurredAt: $approvedAt,
                    );
                }
            }

            if ($entries === []) {
                return;
            }

            $movements = $ledger->recordMany($entries);

            foreach ($adjustedItems as $index => $item) {
                $item->update([
                    'unit_cost' => bcadd((string) $movements[$index]->unit_cost, '0', 2),
                ]);
            }
        });
    }

    /**
     * @param  Collection<string, Product>  $products
     * @param  list<array{sku: string, delta: int, notes: string}>  $lines
     */
    private function seedPendingPeriodicCount(
        string $opnameNumber,
        Warehouse $warehouse,
        User $submitter,
        Collection $products,
        array $lines,
        CarbonImmutable $countedAt,
        CarbonImmutable $submittedAt,
        string $notes,
    ): void {
        DB::transaction(function () use (
            $opnameNumber,
            $warehouse,
            $submitter,
            $products,
            $lines,
            $countedAt,
            $submittedAt,
            $notes,
        ): void {
            if (StockOpname::query()->where('opname_number', $opnameNumber)->exists()) {
                return;
            }

            $opname = StockOpname::query()->create([
                'opname_number' => $opnameNumber,
                'warehouse_id' => $warehouse->id,
                'type' => StockOpnameType::PeriodicCount,
                'status' => StockOpnameStatus::PendingApproval,
                'counted_at' => $countedAt->toDateString(),
                'notes' => $notes,
                'created_by' => $submitter->id,
                'submitted_by' => $submitter->id,
                'submitted_at' => $submittedAt,
            ]);

            foreach ($lines as $line) {
                $product = $products->get($line['sku']);
                $systemQty = (int) InventoryStock::query()
                    ->where('warehouse_id', $warehouse->id)
                    ->where('product_id', $product->id)
                    ->value('qty_on_hand');

                StockOpnameItem::query()->create([
                    'stock_opname_id' => $opname->id,
                    'product_id' => $product->id,
                    'system_qty' => $systemQty,
                    'counted_qty' => $systemQty + $line['delta'],
                    'difference_qty' => $line['delta'],
                    'unit_cost' => '0.00',
                    'notes' => $line['notes'],
                ]);
            }
        });
    }

    private function syncDocumentSequence(string $prefix, string $periodKey, int $minLastNumber): void
    {
        DB::transaction(function () use ($prefix, $periodKey, $minLastNumber): void {
            $now = now();

            DB::table('document_sequences')->insertOrIgnore([
                'prefix' => $prefix,
                'period_key' => $periodKey,
                'last_number' => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $sequence = DB::table('document_sequences')
                ->where('prefix', $prefix)
                ->where('period_key', $periodKey)
                ->lockForUpdate()
                ->first();

            if ($sequence !== null && (int) $sequence->last_number < $minLastNumber) {
                DB::table('document_sequences')
                    ->where('id', $sequence->id)
                    ->update([
                        'last_number' => $minLastNumber,
                        'updated_at' => $now,
                    ]);
            }
        });
    }
}
