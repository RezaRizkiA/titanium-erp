<?php

namespace App\Services\Inventory;

use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class InventoryStockQueryService
{
    public function baseQuery(User $user, ?int $selectedWarehouseId = null): Builder
    {
        $baseQuery = DB::table('warehouses')
            ->crossJoin('products')
            ->join('categories', 'categories.id', '=', 'products.category_id')
            ->join('uoms', 'uoms.id', '=', 'products.uom_id')
            ->leftJoin('inventory_stocks', function ($join): void {
                $join->on('inventory_stocks.warehouse_id', '=', 'warehouses.id')
                    ->on('inventory_stocks.product_id', '=', 'products.id');
            })
            ->where(function ($query): void {
                $query->where(function ($activePair): void {
                    $activePair->where('warehouses.is_active', true)
                        ->where('products.is_active', true);
                })->orWhereRaw('COALESCE(inventory_stocks.qty_on_hand, 0) > 0');
            });

        $accessibleWarehouseIds = $user->accessibleWarehouseIds();
        if ($accessibleWarehouseIds !== null) {
            $baseQuery->whereIn('warehouses.id', $accessibleWarehouseIds);
        }

        if ($selectedWarehouseId !== null) {
            $baseQuery->where('warehouses.id', $selectedWarehouseId);
        }

        return $baseQuery;
    }

    /**
     * @return array{total_valuation: string, low_stock_count: int, out_of_stock_count: int}
     */
    public function summary(User $user, ?int $selectedWarehouseId = null): array
    {
        $kpiRow = $this->baseQuery($user, $selectedWarehouseId)
            ->selectRaw('
                COALESCE(SUM(COALESCE(inventory_stocks.qty_on_hand, 0) * COALESCE(inventory_stocks.average_cost, 0)), 0) AS total_valuation,
                COALESCE(SUM(CASE WHEN COALESCE(inventory_stocks.qty_on_hand, 0) > 0 AND products.min_stock > 0 AND COALESCE(inventory_stocks.qty_on_hand, 0) <= products.min_stock THEN 1 ELSE 0 END), 0) AS low_stock_count,
                COALESCE(SUM(CASE WHEN COALESCE(inventory_stocks.qty_on_hand, 0) = 0 THEN 1 ELSE 0 END), 0) AS out_of_stock_count
            ')
            ->first();

        return [
            'total_valuation' => bcadd((string) ($kpiRow->total_valuation ?? '0'), '0', 2),
            'low_stock_count' => (int) ($kpiRow->low_stock_count ?? 0),
            'out_of_stock_count' => (int) ($kpiRow->out_of_stock_count ?? 0),
        ];
    }

    /**
     * @return list<array{
     *     warehouse_id: int,
     *     warehouse_code: string,
     *     warehouse_name: string,
     *     product_id: int,
     *     sku: string,
     *     product_name: string,
     *     uom_code: string,
     *     qty_on_hand: int,
     *     min_stock: int,
     *     stock_status: string
     * }>
     */
    public function attentionItems(User $user, int $limit = 8): array
    {
        if ($limit <= 0) {
            return [];
        }

        return $this->baseQuery($user)
            ->whereRaw('(COALESCE(inventory_stocks.qty_on_hand, 0) = 0 OR (products.min_stock > 0 AND COALESCE(inventory_stocks.qty_on_hand, 0) <= products.min_stock))')
            ->select([
                'warehouses.id as warehouse_id',
                'warehouses.code as warehouse_code',
                'warehouses.name as warehouse_name',
                'products.id as product_id',
                'products.sku as sku',
                'products.name as product_name',
                'uoms.code as uom_code',
                'products.min_stock as min_stock',
                DB::raw('COALESCE(inventory_stocks.qty_on_hand, 0) as qty_on_hand'),
            ])
            ->orderByRaw('CASE WHEN COALESCE(inventory_stocks.qty_on_hand, 0) = 0 THEN 0 ELSE 1 END ASC')
            ->orderBy('warehouses.code')
            ->orderBy('products.sku')
            ->limit($limit)
            ->get()
            ->map(static function (object $row): array {
                $qtyOnHand = (int) $row->qty_on_hand;

                return [
                    'warehouse_id' => (int) $row->warehouse_id,
                    'warehouse_code' => (string) $row->warehouse_code,
                    'warehouse_name' => (string) $row->warehouse_name,
                    'product_id' => (int) $row->product_id,
                    'sku' => (string) $row->sku,
                    'product_name' => (string) $row->product_name,
                    'uom_code' => (string) $row->uom_code,
                    'qty_on_hand' => $qtyOnHand,
                    'min_stock' => (int) $row->min_stock,
                    'stock_status' => $qtyOnHand === 0 ? 'out_of_stock' : 'low_stock',
                ];
            })
            ->values()
            ->all();
    }
}
