<?php

namespace App\Http\Controllers\Inventory;

use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class InventoryStockController extends Controller
{
    /** @var list<string> */
    private const STOCK_STATUS_FILTERS = [
        'all',
        'attention',
        'in_stock',
        'low_stock',
        'out_of_stock',
    ];

    public function index(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user();

        $search = $this->queryString($request, 'search');
        $selectedWarehouseId = $this->parsePositiveBigint($this->queryString($request, 'warehouse_id'));
        $selectedCategoryId = $this->parsePositiveBigint($this->queryString($request, 'category_id'));
        $rawStockStatus = $this->queryString($request, 'stock_status', 'all');
        $stockStatus = in_array($rawStockStatus, self::STOCK_STATUS_FILTERS, true) ? $rawStockStatus : 'all';

        if ($selectedWarehouseId !== null && ! $user->canAccessWarehouse($selectedWarehouseId)) {
            abort(403);
        }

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

        $kpiRow = (clone $baseQuery)
            ->selectRaw('
                COALESCE(SUM(COALESCE(inventory_stocks.qty_on_hand, 0) * COALESCE(inventory_stocks.average_cost, 0)), 0) AS total_valuation,
                COALESCE(SUM(CASE WHEN COALESCE(inventory_stocks.qty_on_hand, 0) > 0 AND products.min_stock > 0 AND COALESCE(inventory_stocks.qty_on_hand, 0) <= products.min_stock THEN 1 ELSE 0 END), 0) AS low_stock_count,
                COALESCE(SUM(CASE WHEN COALESCE(inventory_stocks.qty_on_hand, 0) = 0 THEN 1 ELSE 0 END), 0) AS out_of_stock_count
            ')
            ->first();

        $summary = [
            'total_valuation' => bcadd((string) ($kpiRow->total_valuation ?? '0'), '0', 2),
            'low_stock_count' => (int) ($kpiRow->low_stock_count ?? 0),
            'out_of_stock_count' => (int) ($kpiRow->out_of_stock_count ?? 0),
        ];

        $stockQuery = clone $baseQuery;

        if ($search !== '') {
            $needle = '%'.mb_strtolower($search).'%';
            $stockQuery->where(function ($subQuery) use ($needle): void {
                $subQuery->whereRaw('LOWER(products.sku) LIKE ?', [$needle])
                    ->orWhereRaw('LOWER(products.name) LIKE ?', [$needle])
                    ->orWhereRaw('LOWER(warehouses.code) LIKE ?', [$needle])
                    ->orWhereRaw('LOWER(warehouses.name) LIKE ?', [$needle]);
            });
        }

        if ($selectedCategoryId !== null) {
            $stockQuery->where('products.category_id', $selectedCategoryId);
        }

        match ($stockStatus) {
            'out_of_stock' => $stockQuery->whereRaw('COALESCE(inventory_stocks.qty_on_hand, 0) = 0'),
            'low_stock' => $stockQuery->whereRaw('COALESCE(inventory_stocks.qty_on_hand, 0) > 0 AND products.min_stock > 0 AND COALESCE(inventory_stocks.qty_on_hand, 0) <= products.min_stock'),
            'in_stock' => $stockQuery->whereRaw('COALESCE(inventory_stocks.qty_on_hand, 0) > 0 AND (products.min_stock = 0 OR COALESCE(inventory_stocks.qty_on_hand, 0) > products.min_stock)'),
            'attention' => $stockQuery->whereRaw('COALESCE(inventory_stocks.qty_on_hand, 0) = 0 OR (products.min_stock > 0 AND COALESCE(inventory_stocks.qty_on_hand, 0) <= products.min_stock)'),
            default => null,
        };

        $stocks = $stockQuery
            ->select([
                'warehouses.id as warehouse_id',
                'warehouses.code as warehouse_code',
                'warehouses.name as warehouse_name',
                'warehouses.is_active as warehouse_is_active',
                'products.id as product_id',
                'products.sku as sku',
                'products.name as product_name',
                'products.is_active as product_is_active',
                'categories.name as category_name',
                'uoms.code as uom_code',
                'products.min_stock as min_stock',
                DB::raw('COALESCE(inventory_stocks.qty_on_hand, 0) as qty_on_hand'),
                DB::raw('COALESCE(inventory_stocks.average_cost, 0) as average_cost'),
            ])
            ->orderBy('warehouses.code')
            ->orderBy('products.sku')
            ->paginate(15)
            ->withQueryString()
            ->through(function (object $row): array {
                $qtyOnHand = (int) $row->qty_on_hand;
                $minStock = (int) $row->min_stock;
                $averageCost = bcadd((string) $row->average_cost, '0', 2);
                $totalValue = bcmul((string) $qtyOnHand, $averageCost, 2);

                if ($qtyOnHand === 0) {
                    $rowStatus = 'out_of_stock';
                } elseif ($minStock > 0 && $qtyOnHand <= $minStock) {
                    $rowStatus = 'low_stock';
                } else {
                    $rowStatus = 'in_stock';
                }

                return [
                    'warehouse_id' => (int) $row->warehouse_id,
                    'warehouse_code' => (string) $row->warehouse_code,
                    'warehouse_name' => (string) $row->warehouse_name,
                    'warehouse_is_active' => (bool) $row->warehouse_is_active,
                    'product_id' => (int) $row->product_id,
                    'sku' => (string) $row->sku,
                    'product_name' => (string) $row->product_name,
                    'product_is_active' => (bool) $row->product_is_active,
                    'category_name' => (string) $row->category_name,
                    'uom_code' => (string) $row->uom_code,
                    'min_stock' => $minStock,
                    'qty_on_hand' => $qtyOnHand,
                    'average_cost' => $averageCost,
                    'total_value' => $totalValue,
                    'stock_status' => $rowStatus,
                ];
            });

        return Inertia::render('inventory/stocks/Index', [
            'stocks' => $stocks,
            'summary' => $summary,
            'warehouses' => Warehouse::query()
                ->accessibleBy($user)
                ->orderBy('code')
                ->get(['id', 'code', 'name', 'is_active']),
            'categories' => Category::query()
                ->orderBy('name')
                ->get(['id', 'code', 'name']),
            'filters' => [
                'search' => $search,
                'warehouse_id' => $selectedWarehouseId !== null ? (string) $selectedWarehouseId : '',
                'category_id' => $selectedCategoryId !== null ? (string) $selectedCategoryId : '',
                'stock_status' => $stockStatus,
            ],
        ]);
    }

    private function queryString(Request $request, string $key, string $default = ''): string
    {
        $value = $request->query($key, $default);

        return is_string($value) ? trim($value) : $default;
    }

    private function parsePositiveBigint(string $value): ?int
    {
        $trimmed = trim($value);

        if ($trimmed === '' || ! ctype_digit($trimmed)) {
            return null;
        }

        if (bccomp($trimmed, '1', 0) < 0 || bccomp($trimmed, '9223372036854775807', 0) > 0) {
            return null;
        }

        return (int) $trimmed;
    }
}
