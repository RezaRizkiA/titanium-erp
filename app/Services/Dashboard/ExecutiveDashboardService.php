<?php

namespace App\Services\Dashboard;

use App\Enums\DeliveryOrderStatus;
use App\Enums\GoodsReceiptStatus;
use App\Enums\PurchaseOrderStatus;
use App\Enums\SalesInvoiceStatus;
use App\Enums\SalesOrderStatus;
use App\Enums\StockOpnameStatus;
use App\Enums\StockTransferStatus;
use App\Enums\SupplierInvoiceStatus;
use App\Enums\SystemPermission;
use App\Models\DeliveryOrder;
use App\Models\GoodsReceipt;
use App\Models\PurchaseOrder;
use App\Models\SalesOrder;
use App\Models\StockOpname;
use App\Models\StockTransfer;
use App\Models\User;
use App\Services\Inventory\InventoryStockQueryService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class ExecutiveDashboardService
{
    public const VALID_PERIODS = [
        'this_month',
        'last_30_days',
        'this_quarter',
        'ytd',
    ];

    /**
     * @var list<string>
     */
    private const POSTED_SALES_STATUSES = [
        SalesInvoiceStatus::Unpaid->value,
        SalesInvoiceStatus::PartiallyPaid->value,
        SalesInvoiceStatus::Paid->value,
    ];

    /**
     * @var list<string>
     */
    private const UNPAID_SALES_STATUSES = [
        SalesInvoiceStatus::Unpaid->value,
        SalesInvoiceStatus::PartiallyPaid->value,
    ];

    /**
     * @var list<string>
     */
    private const POSTED_SUPPLIER_STATUSES = [
        SupplierInvoiceStatus::Unpaid->value,
        SupplierInvoiceStatus::PartiallyPaid->value,
        SupplierInvoiceStatus::Paid->value,
    ];

    /**
     * @var list<string>
     */
    private const UNPAID_SUPPLIER_STATUSES = [
        SupplierInvoiceStatus::Unpaid->value,
        SupplierInvoiceStatus::PartiallyPaid->value,
    ];

    public function __construct(
        private readonly InventoryStockQueryService $inventoryStockQueryService,
    ) {}

    /**
     * @return array{
     *     period: string,
     *     period_range: array{start: string, end: string, label: string},
     *     is_warehouse_scoped: bool,
     *     sales_kpis: array{
     *         net_sales_dpp: string,
     *         invoice_count: int,
     *         outstanding_ar: string,
     *         overdue_ar: string,
     *         overdue_count: int,
     *         margin: array{total_cogs: string, gross_profit: string, gross_margin_percent: string|null}|null
     *     }|null,
     *     procurement_kpis: array{
     *         outstanding_ap: string,
     *         overdue_ap: string,
     *         overdue_count: int
     *     }|null,
     *     inventory_kpis: array{
     *         total_valuation: string,
     *         low_stock_count: int,
     *         out_of_stock_count: int
     *     }|null,
     *     monthly_trend: list<array{
     *         month_key: string,
     *         label: string,
     *         sales_dpp: string|null,
     *         purchases_dpp: string|null,
     *         gross_profit: string|null
     *     }>|null,
     *     top_customers: list<array{
     *         customer_id: int,
     *         customer_name: string,
     *         invoice_count: int,
     *         net_sales_dpp: string
     *     }>|null,
     *     stock_attention: list<array{
     *         warehouse_id: int,
     *         warehouse_code: string,
     *         warehouse_name: string,
     *         product_id: int,
     *         sku: string,
     *         product_name: string,
     *         uom_code: string,
     *         qty_on_hand: int,
     *         min_stock: int,
     *         stock_status: string
     *     }>|null,
     *     pending_actions: list<array{key: string, label: string, count: int, href: string}>,
     *     welcome_shortcuts: list<array{label: string, href: string}>
     * }
     */
    public function buildForUser(User $user, string $period = 'this_month'): array
    {
        $normalizedPeriod = $this->normalizePeriod($period);
        $today = Carbon::today();
        $todayString = $today->toDateString();
        $periodRange = $this->resolvePeriodRange($normalizedPeriod, $today);

        $canViewSalesInvoices = $user->can(SystemPermission::SalesInvoicesView->value);
        $canViewMargin = $canViewSalesInvoices && $user->can(SystemPermission::SalesInvoicesViewMargin->value);
        $canViewSupplierInvoices = $user->can(SystemPermission::SupplierInvoicesView->value);
        $canViewInventoryStocks = $user->can(SystemPermission::InventoryStocksView->value);
        $accessibleWarehouseIds = $user->accessibleWarehouseIds();

        return [
            'period' => $normalizedPeriod,
            'period_range' => $periodRange,
            'is_warehouse_scoped' => $accessibleWarehouseIds !== null,
            'sales_kpis' => $canViewSalesInvoices
                ? $this->buildSalesKpis($periodRange['start'], $periodRange['end'], $todayString, $canViewMargin, $accessibleWarehouseIds)
                : null,
            'procurement_kpis' => $canViewSupplierInvoices
                ? $this->buildProcurementKpis($todayString, $accessibleWarehouseIds)
                : null,
            'inventory_kpis' => $canViewInventoryStocks
                ? $this->inventoryStockQueryService->summary($user)
                : null,
            'monthly_trend' => ($canViewSalesInvoices || $canViewSupplierInvoices)
                ? $this->buildMonthlyTrend($today, $canViewSalesInvoices, $canViewSupplierInvoices, $canViewMargin, $accessibleWarehouseIds)
                : null,
            'top_customers' => $canViewSalesInvoices
                ? $this->buildTopCustomers($periodRange['start'], $periodRange['end'], $accessibleWarehouseIds)
                : null,
            'stock_attention' => $canViewInventoryStocks
                ? $this->inventoryStockQueryService->attentionItems($user, 8)
                : null,
            'pending_actions' => $this->buildPendingActions($user),
            'welcome_shortcuts' => $this->buildWelcomeShortcuts($user),
        ];
    }

    public function normalizePeriod(string $period): string
    {
        return in_array($period, self::VALID_PERIODS, true) ? $period : 'this_month';
    }

    /**
     * @return array{start: string, end: string, label: string}
     */
    private function resolvePeriodRange(string $period, Carbon $today): array
    {
        return match ($period) {
            'last_30_days' => [
                'start' => $today->copy()->subDays(29)->toDateString(),
                'end' => $today->toDateString(),
                'label' => 'Last 30 Days',
            ],
            'this_quarter' => [
                'start' => $today->copy()->firstOfQuarter()->toDateString(),
                'end' => $today->toDateString(),
                'label' => 'This Quarter',
            ],
            'ytd' => [
                'start' => $today->copy()->startOfYear()->toDateString(),
                'end' => $today->toDateString(),
                'label' => 'Year to Date',
            ],
            default => [
                'start' => $today->copy()->startOfMonth()->toDateString(),
                'end' => $today->toDateString(),
                'label' => 'This Month',
            ],
        };
    }

    /**
     * @param  list<int>|null  $accessibleWarehouseIds
     * @return array{
     *     net_sales_dpp: string,
     *     invoice_count: int,
     *     outstanding_ar: string,
     *     overdue_ar: string,
     *     overdue_count: int,
     *     margin: array{total_cogs: string, gross_profit: string, gross_margin_percent: string|null}|null
     * }
     */
    private function buildSalesKpis(
        string $startDate,
        string $endDate,
        string $today,
        bool $canViewMargin,
        ?array $accessibleWarehouseIds,
    ): array {
        if ($accessibleWarehouseIds === []) {
            return [
                'net_sales_dpp' => '0.00',
                'invoice_count' => 0,
                'outstanding_ar' => '0.00',
                'overdue_ar' => '0.00',
                'overdue_count' => 0,
                'margin' => $canViewMargin
                    ? [
                        'total_cogs' => '0.00',
                        'gross_profit' => '0.00',
                        'gross_margin_percent' => null,
                    ]
                    : null,
            ];
        }

        $periodQuery = DB::table('sales_invoices')
            ->whereIn('sales_invoices.status', self::POSTED_SALES_STATUSES)
            ->whereBetween('sales_invoices.invoice_date', [$startDate, $endDate])
            ->selectRaw('COALESCE(SUM(sales_invoices.subtotal), 0) AS net_sales_dpp')
            ->selectRaw('COUNT(*) AS invoice_count');

        if ($accessibleWarehouseIds !== null) {
            $periodQuery->join('sales_orders', 'sales_orders.id', '=', 'sales_invoices.sales_order_id')
                ->whereIn('sales_orders.warehouse_id', $accessibleWarehouseIds);
        }

        if ($canViewMargin) {
            $periodQuery->selectRaw('COALESCE(SUM(sales_invoices.total_cogs), 0) AS total_cogs');
        }

        $periodRow = $periodQuery->first();

        $netSalesDpp = $this->formatMoney($periodRow->net_sales_dpp ?? '0');
        $invoiceCount = (int) ($periodRow->invoice_count ?? 0);

        $arQuery = DB::table('sales_invoices')
            ->whereIn('sales_invoices.status', self::UNPAID_SALES_STATUSES)
            ->selectRaw('COALESCE(SUM(sales_invoices.grand_total - sales_invoices.paid_amount), 0) AS outstanding_ar')
            ->selectRaw('COALESCE(SUM(CASE WHEN sales_invoices.due_date < ? THEN sales_invoices.grand_total - sales_invoices.paid_amount ELSE 0 END), 0) AS overdue_ar', [$today])
            ->selectRaw('COALESCE(SUM(CASE WHEN sales_invoices.due_date < ? THEN 1 ELSE 0 END), 0) AS overdue_count', [$today]);

        if ($accessibleWarehouseIds !== null) {
            $arQuery->join('sales_orders', 'sales_orders.id', '=', 'sales_invoices.sales_order_id')
                ->whereIn('sales_orders.warehouse_id', $accessibleWarehouseIds);
        }

        $arRow = $arQuery->first();

        $margin = null;
        if ($canViewMargin) {
            $totalCogs = $this->formatMoney($periodRow->total_cogs ?? '0');
            $grossProfit = bcsub($netSalesDpp, $totalCogs, 2);

            $margin = [
                'total_cogs' => $totalCogs,
                'gross_profit' => $grossProfit,
                'gross_margin_percent' => $this->calculateMarginPercent($grossProfit, $netSalesDpp),
            ];
        }

        return [
            'net_sales_dpp' => $netSalesDpp,
            'invoice_count' => $invoiceCount,
            'outstanding_ar' => $this->formatMoney($arRow->outstanding_ar ?? '0'),
            'overdue_ar' => $this->formatMoney($arRow->overdue_ar ?? '0'),
            'overdue_count' => (int) ($arRow->overdue_count ?? 0),
            'margin' => $margin,
        ];
    }

    /**
     * @param  list<int>|null  $accessibleWarehouseIds
     * @return array{outstanding_ap: string, overdue_ap: string, overdue_count: int}
     */
    private function buildProcurementKpis(string $today, ?array $accessibleWarehouseIds): array
    {
        if ($accessibleWarehouseIds === []) {
            return [
                'outstanding_ap' => '0.00',
                'overdue_ap' => '0.00',
                'overdue_count' => 0,
            ];
        }

        $apQuery = DB::table('supplier_invoices')
            ->whereIn('supplier_invoices.status', self::UNPAID_SUPPLIER_STATUSES)
            ->selectRaw('COALESCE(SUM(supplier_invoices.grand_total - supplier_invoices.paid_amount), 0) AS outstanding_ap')
            ->selectRaw('COALESCE(SUM(CASE WHEN supplier_invoices.due_date < ? THEN supplier_invoices.grand_total - supplier_invoices.paid_amount ELSE 0 END), 0) AS overdue_ap', [$today])
            ->selectRaw('COALESCE(SUM(CASE WHEN supplier_invoices.due_date < ? THEN 1 ELSE 0 END), 0) AS overdue_count', [$today]);

        if ($accessibleWarehouseIds !== null) {
            $apQuery->join('purchase_orders', 'purchase_orders.id', '=', 'supplier_invoices.purchase_order_id')
                ->whereIn('purchase_orders.warehouse_id', $accessibleWarehouseIds);
        }

        $apRow = $apQuery->first();

        return [
            'outstanding_ap' => $this->formatMoney($apRow->outstanding_ap ?? '0'),
            'overdue_ap' => $this->formatMoney($apRow->overdue_ap ?? '0'),
            'overdue_count' => (int) ($apRow->overdue_count ?? 0),
        ];
    }

    /**
     * @param  list<int>|null  $accessibleWarehouseIds
     * @return list<array{
     *     month_key: string,
     *     label: string,
     *     sales_dpp: string|null,
     *     purchases_dpp: string|null,
     *     gross_profit: string|null
     * }>
     */
    private function buildMonthlyTrend(
        Carbon $today,
        bool $canViewSalesInvoices,
        bool $canViewSupplierInvoices,
        bool $canViewMargin,
        ?array $accessibleWarehouseIds,
    ): array {
        $currentMonthStart = $today->copy()->startOfMonth();
        $trendStartDate = $currentMonthStart->copy()->subMonthsNoOverflow(5)->toDateString();
        $trendEndDate = $currentMonthStart->copy()->endOfMonth()->toDateString();

        $months = [];
        for ($offset = 5; $offset >= 0; $offset--) {
            $month = $currentMonthStart->copy()->subMonthsNoOverflow($offset);
            $monthKey = $month->format('Y-m');

            $months[$monthKey] = [
                'month_key' => $monthKey,
                'label' => $month->format('M Y'),
                'sales_dpp' => $canViewSalesInvoices ? '0.00' : null,
                'purchases_dpp' => $canViewSupplierInvoices ? '0.00' : null,
                'gross_profit' => ($canViewSalesInvoices && $canViewMargin) ? '0.00' : null,
            ];
        }

        if ($accessibleWarehouseIds === []) {
            return array_values($months);
        }

        if ($canViewSalesInvoices) {
            $salesTrendQuery = DB::table('sales_invoices')
                ->whereIn('sales_invoices.status', self::POSTED_SALES_STATUSES)
                ->whereBetween('sales_invoices.invoice_date', [$trendStartDate, $trendEndDate])
                ->selectRaw("TO_CHAR(sales_invoices.invoice_date, 'YYYY-MM') AS month_key")
                ->selectRaw('COALESCE(SUM(sales_invoices.subtotal), 0) AS sales_dpp');

            if ($accessibleWarehouseIds !== null) {
                $salesTrendQuery->join('sales_orders', 'sales_orders.id', '=', 'sales_invoices.sales_order_id')
                    ->whereIn('sales_orders.warehouse_id', $accessibleWarehouseIds);
            }

            if ($canViewMargin) {
                $salesTrendQuery->selectRaw('COALESCE(SUM(sales_invoices.total_cogs), 0) AS total_cogs');
            }

            $salesRows = $salesTrendQuery
                ->groupByRaw("TO_CHAR(sales_invoices.invoice_date, 'YYYY-MM')")
                ->get();

            foreach ($salesRows as $row) {
                $monthKey = (string) $row->month_key;
                if (! isset($months[$monthKey])) {
                    continue;
                }

                $salesDpp = $this->formatMoney($row->sales_dpp ?? '0');
                $months[$monthKey]['sales_dpp'] = $salesDpp;

                if ($canViewMargin) {
                    $totalCogs = $this->formatMoney($row->total_cogs ?? '0');
                    $months[$monthKey]['gross_profit'] = bcsub($salesDpp, $totalCogs, 2);
                }
            }
        }

        if ($canViewSupplierInvoices) {
            $purchaseTrendQuery = DB::table('supplier_invoices')
                ->whereIn('supplier_invoices.status', self::POSTED_SUPPLIER_STATUSES)
                ->whereBetween('supplier_invoices.invoice_date', [$trendStartDate, $trendEndDate])
                ->selectRaw("TO_CHAR(supplier_invoices.invoice_date, 'YYYY-MM') AS month_key")
                ->selectRaw('COALESCE(SUM(supplier_invoices.subtotal), 0) AS purchases_dpp');

            if ($accessibleWarehouseIds !== null) {
                $purchaseTrendQuery->join('purchase_orders', 'purchase_orders.id', '=', 'supplier_invoices.purchase_order_id')
                    ->whereIn('purchase_orders.warehouse_id', $accessibleWarehouseIds);
            }

            $purchaseRows = $purchaseTrendQuery
                ->groupByRaw("TO_CHAR(supplier_invoices.invoice_date, 'YYYY-MM')")
                ->get();

            foreach ($purchaseRows as $row) {
                $monthKey = (string) $row->month_key;
                if (! isset($months[$monthKey])) {
                    continue;
                }

                $months[$monthKey]['purchases_dpp'] = $this->formatMoney($row->purchases_dpp ?? '0');
            }
        }

        return array_values($months);
    }

    /**
     * @param  list<int>|null  $accessibleWarehouseIds
     * @return list<array{
     *     customer_id: int,
     *     customer_name: string,
     *     invoice_count: int,
     *     net_sales_dpp: string
     * }>
     */
    private function buildTopCustomers(string $startDate, string $endDate, ?array $accessibleWarehouseIds): array
    {
        if ($accessibleWarehouseIds === []) {
            return [];
        }

        $query = DB::table('sales_invoices')
            ->join('customers', 'customers.id', '=', 'sales_invoices.customer_id')
            ->whereIn('sales_invoices.status', self::POSTED_SALES_STATUSES)
            ->whereBetween('sales_invoices.invoice_date', [$startDate, $endDate]);

        if ($accessibleWarehouseIds !== null) {
            $query->join('sales_orders', 'sales_orders.id', '=', 'sales_invoices.sales_order_id')
                ->whereIn('sales_orders.warehouse_id', $accessibleWarehouseIds);
        }

        return $query
            ->groupBy('sales_invoices.customer_id', 'customers.name')
            ->select([
                'sales_invoices.customer_id',
                'customers.name as customer_name',
            ])
            ->selectRaw('COUNT(sales_invoices.id) AS invoice_count')
            ->selectRaw('COALESCE(SUM(sales_invoices.subtotal), 0) AS net_sales_dpp')
            ->orderByRaw('COALESCE(SUM(sales_invoices.subtotal), 0) DESC')
            ->orderBy('customers.name')
            ->limit(5)
            ->get()
            ->map(fn (object $row): array => [
                'customer_id' => (int) $row->customer_id,
                'customer_name' => (string) $row->customer_name,
                'invoice_count' => (int) $row->invoice_count,
                'net_sales_dpp' => $this->formatMoney($row->net_sales_dpp ?? '0'),
            ])
            ->values()
            ->all();
    }

    /**
     * @return list<array{key: string, label: string, count: int, href: string}>
     */
    private function buildPendingActions(User $user): array
    {
        $actions = [];
        $accessibleWarehouseIds = null;
        $loadedWarehouseIds = false;

        $getWarehouseIds = static function () use ($user, &$accessibleWarehouseIds, &$loadedWarehouseIds): ?array {
            if (! $loadedWarehouseIds) {
                $accessibleWarehouseIds = $user->accessibleWarehouseIds();
                $loadedWarehouseIds = true;
            }

            return $accessibleWarehouseIds;
        };

        if ($user->can(SystemPermission::SalesOrdersApproveCredit->value)) {
            $actions[] = [
                'key' => 'so_pending_credit_approval',
                'label' => 'SO Pending Credit Approval',
                'count' => SalesOrder::query()
                    ->visibleTo($user)
                    ->where('status', SalesOrderStatus::PendingCreditApproval->value)
                    ->count(),
                'href' => '/sales/sales-orders?status=pending_credit_approval',
            ];
        }

        if ($user->can(SystemPermission::DeliveryOrdersCreate->value)) {
            $warehouseIds = $getWarehouseIds();
            $count = 0;

            if ($warehouseIds !== []) {
                $query = SalesOrder::query()
                    ->whereIn('status', SalesOrderStatus::readyToDeliverValues());

                if ($warehouseIds !== null) {
                    $query->whereIn('warehouse_id', $warehouseIds);
                }

                $count = $query->count();
            }

            $actions[] = [
                'key' => 'so_ready_to_deliver',
                'label' => 'Confirmed SOs Ready to Deliver',
                'count' => $count,
                'href' => '/sales/sales-orders?status=ready_to_deliver',
            ];
        }

        if ($user->can(SystemPermission::SalesInvoicesCreate->value)) {
            $actions[] = [
                'key' => 'unbilled_posted_dos',
                'label' => 'Unbilled Posted DOs',
                'count' => DeliveryOrder::query()
                    ->visibleTo($user)
                    ->where('status', DeliveryOrderStatus::Posted->value)
                    ->whereDoesntHave('salesInvoices', static fn ($q) => $q->where('sales_invoice_delivery_orders.is_active_claim', true))
                    ->count(),
                'href' => '/sales/delivery-orders?status=posted&billing_status=unbilled',
            ];
        }

        if ($user->can(SystemPermission::PurchaseOrdersApprove->value)) {
            $actions[] = [
                'key' => 'po_pending_approval',
                'label' => 'PO Pending Approval',
                'count' => PurchaseOrder::query()
                    ->visibleTo($user)
                    ->where('status', PurchaseOrderStatus::PendingApproval->value)
                    ->count(),
                'href' => '/procurement/purchase-orders?status=pending_approval',
            ];
        }

        if ($user->can(SystemPermission::SupplierInvoicesCreate->value)) {
            $actions[] = [
                'key' => 'unbilled_posted_grs',
                'label' => 'Unbilled Posted GRs',
                'count' => GoodsReceipt::query()
                    ->visibleTo($user)
                    ->where('status', GoodsReceiptStatus::Posted->value)
                    ->whereDoesntHave('supplierInvoices', static fn ($q) => $q->where('supplier_invoice_goods_receipts.is_active_claim', true))
                    ->count(),
                'href' => '/procurement/goods-receipts?status=posted&billing_status=unbilled',
            ];
        }

        if ($user->can(SystemPermission::StockOpnamesApprove->value)) {
            $warehouseIds = $getWarehouseIds();
            $count = 0;

            if ($warehouseIds !== []) {
                $query = StockOpname::query()
                    ->where('status', StockOpnameStatus::PendingApproval->value);

                if ($warehouseIds !== null) {
                    $query->whereIn('warehouse_id', $warehouseIds);
                }

                $count = $query->count();
            }

            $actions[] = [
                'key' => 'stock_opname_pending',
                'label' => 'Stock Opname Pending',
                'count' => $count,
                'href' => '/inventory/stock-opnames?status=pending_approval',
            ];
        }

        if ($user->can(SystemPermission::StockTransfersView->value)) {
            $actions[] = [
                'key' => 'transfers_in_transit',
                'label' => 'Transfers In-Transit',
                'count' => StockTransfer::query()
                    ->visibleTo($user)
                    ->where('status', StockTransferStatus::Shipped->value)
                    ->count(),
                'href' => '/inventory/transfers?status=shipped',
            ];
        }

        return $actions;
    }

    /**
     * @return list<array{label: string, href: string}>
     */
    private function buildWelcomeShortcuts(User $user): array
    {
        $catalog = [
            [SystemPermission::InventoryStocksView->value, 'Stock Balances', '/inventory/stocks'],
            [SystemPermission::StockMovementsView->value, 'Stock Card', '/inventory/stock-movements'],
            [SystemPermission::StockTransfersView->value, 'Stock Transfers', '/inventory/transfers'],
            [SystemPermission::StockOpnamesView->value, 'Stock Opnames', '/inventory/stock-opnames'],
            [SystemPermission::PurchaseOrdersView->value, 'Purchase Orders', '/procurement/purchase-orders'],
            [SystemPermission::GoodsReceiptsView->value, 'Goods Receipts', '/procurement/goods-receipts'],
            [SystemPermission::SupplierInvoicesView->value, 'Supplier Invoices', '/procurement/supplier-invoices'],
            [SystemPermission::SupplierPaymentsView->value, 'Supplier Payments', '/procurement/supplier-payments'],
            [SystemPermission::SalesOrdersView->value, 'Sales Orders', '/sales/sales-orders'],
            [SystemPermission::DeliveryOrdersView->value, 'Delivery Orders', '/sales/delivery-orders'],
            [SystemPermission::SalesInvoicesView->value, 'Sales Invoices', '/sales/sales-invoices'],
            [SystemPermission::CustomerPaymentsView->value, 'Customer Payments', '/sales/customer-payments'],
            [SystemPermission::WarehousesView->value, 'Warehouses', '/master/warehouses'],
            [SystemPermission::CategoriesView->value, 'Categories', '/master/categories'],
            [SystemPermission::UomsView->value, 'Units of Measure', '/master/uoms'],
            [SystemPermission::ProductsView->value, 'Products', '/master/products'],
            [SystemPermission::SuppliersView->value, 'Suppliers', '/master/suppliers'],
            [SystemPermission::CustomersView->value, 'Customers', '/master/customers'],
            [SystemPermission::UsersView->value, 'Staff', '/admin/users'],
            [SystemPermission::RolesView->value, 'Roles', '/admin/roles'],
            [SystemPermission::CompanyProfileView->value, 'Company Profile', '/admin/company-profile'],
            [SystemPermission::AuditLogsView->value, 'Audit Logs', '/admin/audit-logs'],
        ];

        $shortcuts = [];
        foreach ($catalog as [$permission, $label, $href]) {
            if ($permission === SystemPermission::AuditLogsView->value && ! $user->hasAllWarehouseAccess()) {
                continue;
            }

            if ($user->can($permission)) {
                $shortcuts[] = [
                    'label' => $label,
                    'href' => $href,
                ];
            }
        }

        return $shortcuts;
    }

    private function formatMoney(mixed $value): string
    {
        return bcadd((string) ($value ?? '0'), '0', 2);
    }

    private function calculateMarginPercent(string $grossProfit, string $netSalesDpp): ?string
    {
        if (bccomp($netSalesDpp, '0.00', 2) === 0) {
            return null;
        }

        $negative = bccomp($grossProfit, '0.00', 2) < 0;
        $absProfit = $negative ? bcmul($grossProfit, '-1', 2) : $grossProfit;
        $absProfitCents = bcmul($absProfit, '100', 0);
        $netSalesCents = bcmul($netSalesDpp, '100', 0);
        $numerator = bcmul($absProfitCents, '10000', 0);
        $quotient = bcdiv($numerator, $netSalesCents, 0);
        $remainder = bcmod($numerator, $netSalesCents, 0);

        if (bccomp(bcmul($remainder, '2', 0), $netSalesCents, 0) >= 0) {
            $quotient = bcadd($quotient, '1', 0);
        }

        $percentage = bcdiv($quotient, '100', 2);

        return $negative && bccomp($percentage, '0.00', 2) !== 0 ? '-'.$percentage : $percentage;
    }
}
