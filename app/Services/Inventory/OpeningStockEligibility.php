<?php

namespace App\Services\Inventory;

use App\Enums\StockOpnameStatus;
use App\Enums\StockOpnameType;
use App\Models\StockMovement;
use App\Models\StockOpnameItem;
use Illuminate\Database\Eloquent\Builder;

class OpeningStockEligibility
{
    /**
     * @param  list<int>  $productIds
     * @return list<int>
     */
    public function movedProductIds(int $warehouseId, array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }

        return StockMovement::query()
            ->where('warehouse_id', $warehouseId)
            ->whereIn('product_id', $productIds)
            ->distinct()
            ->pluck('product_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->values()
            ->all();
    }

    /**
     * @param  list<int>  $productIds
     * @return list<int>
     */
    public function pendingProductIds(int $warehouseId, array $productIds, ?int $ignoreOpnameId = null): array
    {
        if ($productIds === []) {
            return [];
        }

        return $this->pendingOpeningStockQuery([$warehouseId], $ignoreOpnameId)
            ->whereIn('stock_opname_items.product_id', $productIds)
            ->distinct()
            ->pluck('stock_opname_items.product_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->values()
            ->all();
    }

    /**
     * @param  list<int>  $warehouseIds
     * @return array<int, list<int>>
     */
    public function initializedProductIdsByWarehouse(array $warehouseIds, ?int $ignoreOpnameId = null): array
    {
        if ($warehouseIds === []) {
            return [];
        }

        $initializedMap = [];

        $movedPairs = StockMovement::query()
            ->whereIn('warehouse_id', $warehouseIds)
            ->select('warehouse_id', 'product_id')
            ->distinct()
            ->get();

        foreach ($movedPairs as $pair) {
            $initializedMap[(int) $pair->warehouse_id][(int) $pair->product_id] = true;
        }

        $pendingPairs = $this->pendingOpeningStockQuery($warehouseIds, $ignoreOpnameId)
            ->select('stock_opnames.warehouse_id', 'stock_opname_items.product_id')
            ->distinct()
            ->get();

        foreach ($pendingPairs as $pair) {
            $initializedMap[(int) $pair->warehouse_id][(int) $pair->product_id] = true;
        }

        $result = [];
        foreach ($warehouseIds as $warehouseId) {
            $ids = array_keys($initializedMap[(int) $warehouseId] ?? []);
            sort($ids);
            $result[(int) $warehouseId] = $ids;
        }

        return $result;
    }

    /**
     * @param  list<int>  $warehouseIds
     * @return Builder<StockOpnameItem>
     */
    private function pendingOpeningStockQuery(array $warehouseIds, ?int $ignoreOpnameId = null): Builder
    {
        return StockOpnameItem::query()
            ->join('stock_opnames', 'stock_opnames.id', '=', 'stock_opname_items.stock_opname_id')
            ->whereIn('stock_opnames.warehouse_id', $warehouseIds)
            ->where('stock_opnames.type', StockOpnameType::OpeningStock->value)
            ->where('stock_opnames.status', StockOpnameStatus::PendingApproval->value)
            ->when(
                $ignoreOpnameId !== null,
                static fn (Builder $query): Builder => $query->where('stock_opnames.id', '!=', $ignoreOpnameId),
            );
    }
}
