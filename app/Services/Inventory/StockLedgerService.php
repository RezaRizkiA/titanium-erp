<?php

namespace App\Services\Inventory;

use App\Enums\StockMovementType;
use App\Models\InventoryStock;
use App\Models\Product;
use App\Models\StockMovement;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;

class StockLedgerService
{
    public function record(StockLedgerEntryData $entry): StockMovement
    {
        return $this->recordMany([$entry])[0];
    }

    /**
     * @param  list<StockLedgerEntryData>  $entries
     * @return list<StockMovement>
     */
    public function recordMany(array $entries): array
    {
        if ($entries === []) {
            return [];
        }

        $this->validateEntries($entries);

        return DB::transaction(function () use ($entries): array {
            $pairs = $this->collectSortedPairs($entries);
            $now = now();

            DB::table('inventory_stocks')->insertOrIgnore(
                array_map(
                    static fn (array $pair): array => [
                        'warehouse_id' => $pair[0],
                        'product_id' => $pair[1],
                        'qty_on_hand' => 0,
                        'average_cost' => '0.00',
                        'created_at' => $now,
                        'updated_at' => $now,
                    ],
                    $pairs,
                ),
            );

            /** @var array<string, InventoryStock> $lockedStocks */
            $lockedStocks = [];

            foreach ($pairs as [$warehouseId, $productId]) {
                $lockedStocks["{$warehouseId}:{$productId}"] = InventoryStock::query()
                    ->where('warehouse_id', $warehouseId)
                    ->where('product_id', $productId)
                    ->lockForUpdate()
                    ->firstOrFail();
            }

            $movements = [];

            foreach ($entries as $entry) {
                $stock = $lockedStocks["{$entry->warehouseId}:{$entry->productId}"];
                $balanceBefore = (int) $stock->qty_on_hand;
                $existingAvgCost = self::normalizeDecimal((string) $stock->average_cost);
                $balanceAfter = $balanceBefore + $entry->quantityDelta;

                if ($balanceAfter < 0) {
                    $requestedQty = abs($entry->quantityDelta);
                    $shortage = abs($balanceAfter);
                    $sku = Product::query()->whereKey($entry->productId)->value('sku') ?? "#{$entry->productId}";

                    throw ValidationException::withMessages([
                        'stock' => [
                            "Insufficient stock for SKU {$sku}: available {$balanceBefore}, requested {$requestedQty} (short by {$shortage}).",
                        ],
                    ]);
                }

                $unitCost = $this->resolveUnitCost($entry, $existingAvgCost);

                if ($entry->movementType->isCostReversalOutbound()) {
                    $averageCostAfter = self::calculateReversedAverage(
                        $balanceBefore,
                        $existingAvgCost,
                        abs($entry->quantityDelta),
                        $unitCost,
                    );
                } elseif ($entry->movementType->recalculatesMovingAverage()) {
                    $averageCostAfter = self::calculateWeightedAverage($balanceBefore, $existingAvgCost, $entry->quantityDelta, $unitCost);
                } else {
                    $averageCostAfter = $existingAvgCost;
                }

                $stock->qty_on_hand = $balanceAfter;
                $stock->average_cost = $averageCostAfter;
                $stock->save();

                $movements[] = StockMovement::query()->create([
                    'warehouse_id' => $entry->warehouseId,
                    'product_id' => $entry->productId,
                    'movement_type' => $entry->movementType,
                    'quantity_delta' => $entry->quantityDelta,
                    'balance_before' => $balanceBefore,
                    'balance_after' => $balanceAfter,
                    'unit_cost' => $unitCost,
                    'average_cost_after' => $averageCostAfter,
                    'reference_type' => $entry->referenceType,
                    'reference_id' => $entry->referenceId,
                    'reference_number' => $entry->referenceNumber,
                    'notes' => $entry->notes,
                    'actor_id' => $entry->actorId,
                    'occurred_at' => $entry->occurredAt ?? $now,
                ]);
            }

            return $movements;
        });
    }

    public static function calculateWeightedAverage(
        int $existingQty,
        string $existingAvgCost,
        int $incomingQty,
        string $incomingUnitCost,
    ): string {
        if ($existingQty < 0) {
            throw new LogicException('Existing stock quantity cannot be negative.');
        }

        if ($incomingQty <= 0) {
            throw new LogicException('Incoming stock quantity must be greater than zero.');
        }

        $normalizedExistingAvg = self::normalizeDecimal($existingAvgCost);
        $normalizedIncomingCost = self::normalizeDecimal($incomingUnitCost);

        if ($existingQty === 0) {
            return $normalizedIncomingCost;
        }

        $existingTotal = bcmul((string) $existingQty, $normalizedExistingAvg, 2);
        $incomingTotal = bcmul((string) $incomingQty, $normalizedIncomingCost, 2);
        $combinedTotal = bcadd($existingTotal, $incomingTotal, 2);

        return self::divideTotalHalfUp($combinedTotal, $existingQty + $incomingQty);
    }

    /**
     * Reverse a specific inbound cost layer from moving-average valuation without leaving negative valuation.
     */
    public static function calculateReversedAverage(
        int $existingQty,
        string $existingAvgCost,
        int $cancelledQty,
        string $cancelledUnitCost,
    ): string {
        if ($existingQty < 0) {
            throw new LogicException('Existing stock quantity cannot be negative.');
        }

        if ($cancelledQty <= 0) {
            throw new LogicException('Cancelled stock quantity must be greater than zero.');
        }

        $normalizedExistingAvg = self::normalizeDecimal($existingAvgCost);
        $normalizedCancelledCost = self::normalizeDecimal($cancelledUnitCost);

        if (bccomp($normalizedCancelledCost, '0.00', 2) <= 0) {
            throw new LogicException('Cancelled unit cost must be greater than zero.');
        }

        $newQty = $existingQty - $cancelledQty;
        if ($newQty < 0) {
            throw ValidationException::withMessages([
                'stock' => [
                    "Insufficient stock to reverse goods receipt: available {$existingQty}, cancelled {$cancelledQty}.",
                ],
            ]);
        }

        $existingTotal = bcmul((string) $existingQty, $normalizedExistingAvg, 8);
        $cancelledTotal = bcmul((string) $cancelledQty, $normalizedCancelledCost, 8);
        $newTotalValue = bcsub($existingTotal, $cancelledTotal, 8);

        if (bccomp($newTotalValue, '0', 8) < 0) {
            $formattedNegativeValue = bcadd($newTotalValue, '0', 2);

            throw ValidationException::withMessages([
                'stock' => [
                    "Reversing this goods receipt would leave negative remaining inventory valuation ({$formattedNegativeValue}). Perform a Stock Opname adjustment before cancelling.",
                ],
            ]);
        }

        if ($newQty === 0) {
            return $normalizedExistingAvg;
        }

        return self::divideTotalHalfUp($newTotalValue, $newQty);
    }

    /**
     * @param  list<StockLedgerEntryData>  $entries
     */
    private function validateEntries(array $entries): void
    {
        foreach ($entries as $entry) {
            if ($entry->quantityDelta === 0) {
                throw new LogicException('Stock movement quantity delta cannot be zero.');
            }

            if ($entry->movementType->isInbound() && $entry->quantityDelta < 0) {
                throw new LogicException("Inbound movement [{$entry->movementType->value}] requires a positive quantity delta.");
            }

            if (! $entry->movementType->isInbound() && $entry->quantityDelta > 0) {
                throw new LogicException("Outbound movement [{$entry->movementType->value}] requires a negative quantity delta.");
            }

            if ($this->requiresExplicitUnitCost($entry->movementType)) {
                if ($entry->unitCost === null) {
                    throw new LogicException("Movement [{$entry->movementType->value}] requires an explicit unit cost.");
                }

                $normalizedUnitCost = self::normalizeDecimal($entry->unitCost);

                if ($entry->movementType->isCostReversalOutbound() && bccomp($normalizedUnitCost, '0.00', 2) <= 0) {
                    throw new LogicException("Cost reversal movement [{$entry->movementType->value}] requires a positive unit cost.");
                }
            }

            if ($entry->movementType === StockMovementType::AdjustmentIn && $entry->fallbackUnitCost !== null) {
                self::normalizeDecimal($entry->fallbackUnitCost);
            }
        }
    }

    /**
     * @param  list<StockLedgerEntryData>  $entries
     * @return list<array{0: int, 1: int}>
     */
    private function collectSortedPairs(array $entries): array
    {
        $unique = [];

        foreach ($entries as $entry) {
            $unique["{$entry->warehouseId}:{$entry->productId}"] = [
                $entry->warehouseId,
                $entry->productId,
            ];
        }

        $pairs = array_values($unique);

        usort(
            $pairs,
            static fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]],
        );

        return $pairs;
    }

    private function resolveUnitCost(StockLedgerEntryData $entry, string $existingAvgCost): string
    {
        if ($this->requiresExplicitUnitCost($entry->movementType)) {
            return self::normalizeDecimal((string) $entry->unitCost);
        }

        if ($entry->movementType === StockMovementType::AdjustmentIn) {
            return bccomp($existingAvgCost, '0.00', 2) > 0
                ? $existingAvgCost
                : self::normalizeDecimal($entry->fallbackUnitCost ?? '0.00');
        }

        return $existingAvgCost;
    }

    private function requiresExplicitUnitCost(StockMovementType $type): bool
    {
        return match ($type) {
            StockMovementType::OpeningStock,
            StockMovementType::TransferIn,
            StockMovementType::TransferCancelIn,
            StockMovementType::GoodsReceiptIn,
            StockMovementType::GoodsReceiptCancelOut,
            StockMovementType::DeliveryOrderCancelIn => true,
            StockMovementType::AdjustmentIn,
            StockMovementType::AdjustmentOut,
            StockMovementType::TransferOut,
            StockMovementType::DeliveryOrderOut => false,
        };
    }

    private static function divideTotalHalfUp(string $totalValue, int $qty): string
    {
        $totalCents = bcmul($totalValue, '100', 0);
        $divisor = (string) $qty;

        $cents = bcdiv($totalCents, $divisor, 0);
        $rem = bcmod($totalCents, $divisor);

        if (bccomp(bcmul($rem, '2', 0), $divisor, 0) >= 0) {
            $cents = bcadd($cents, '1', 0);
        }

        return bcdiv($cents, '100', 2);
    }

    private static function normalizeDecimal(string $value): string
    {
        $trimmed = trim($value);

        if ($trimmed === '' || preg_match('/^\d+(?:\.\d+)?$/', $trimmed) !== 1) {
            throw new LogicException("Invalid non-negative decimal value [{$value}].");
        }

        return bcadd($trimmed, '0', 2);
    }
}
