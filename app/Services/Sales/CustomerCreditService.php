<?php

namespace App\Services\Sales;

use App\Enums\DeliveryOrderStatus;
use App\Enums\SalesInvoiceStatus;
use App\Enums\SalesOrderStatus;
use App\Models\Customer;
use App\Models\SalesInvoice;
use App\Models\SalesOrder;
use Illuminate\Support\Facades\DB;

class CustomerCreditService
{
    /**
     * Evaluate customer credit exposure and escalation triggers (Stage 3: Sales Orders + Delivery Orders + Sales Invoices).
     *
     * Callers mutating state must hold a row lock on the customer record before invoking this method.
     *
     * @return array{
     *     credit_limit: string,
     *     payment_terms_days: int,
     *     is_cod: bool,
     *     unpaid_ar: string,
     *     active_unpaid_invoices_count: int,
     *     overdue_invoices_count: int,
     *     overdue_ar: string,
     *     unbilled_active_so: string,
     *     unbilled_closed_so: string,
     *     current_exposure: string,
     *     projected_exposure: string,
     *     triggers: list<string>,
     *     can_auto_confirm: bool
     * }
     */
    public function evaluate(Customer $customer, string $additionalAmount = '0.00', ?int $excludeSalesOrderId = null): array
    {
        $creditLimit = bcadd((string) $customer->credit_limit, '0', 2);
        $paymentTermsDays = (int) $customer->payment_terms_days;
        $isCod = $paymentTermsDays === 0 && bccomp($creditLimit, '0.00', 2) === 0;

        $trimmedAdditional = trim($additionalAmount);
        $normalizedAdditional = $trimmedAdditional === '' ? '0.00' : bcadd($trimmedAdditional, '0', 2);

        $openInvoiceStatuses = [
            SalesInvoiceStatus::Unpaid->value,
            SalesInvoiceStatus::PartiallyPaid->value,
        ];
        $postedInvoiceStatuses = [
            SalesInvoiceStatus::Unpaid->value,
            SalesInvoiceStatus::PartiallyPaid->value,
            SalesInvoiceStatus::Paid->value,
        ];
        $today = now()->toDateString();

        $arRow = SalesInvoice::query()
            ->where('customer_id', $customer->id)
            ->whereIn('status', $openInvoiceStatuses)
            ->selectRaw('COALESCE(SUM(grand_total - paid_amount), 0) AS unpaid_ar')
            ->selectRaw('COUNT(*) AS active_unpaid_invoices_count')
            ->selectRaw('COALESCE(SUM(CASE WHEN due_date < ? THEN 1 ELSE 0 END), 0) AS overdue_invoices_count', [$today])
            ->selectRaw('COALESCE(SUM(CASE WHEN due_date < ? THEN grand_total - paid_amount ELSE 0 END), 0) AS overdue_ar', [$today])
            ->first();

        $unpaidAr = bcadd((string) ($arRow->unpaid_ar ?? '0'), '0', 2);
        $activeUnpaidInvoicesCount = (int) ($arRow->active_unpaid_invoices_count ?? 0);
        $overdueInvoicesCount = (int) ($arRow->overdue_invoices_count ?? 0);
        $overdueAr = bcadd((string) ($arRow->overdue_ar ?? '0'), '0', 2);

        $unbilledActiveSo = $this->calculateUnbilledActiveSo($customer, $excludeSalesOrderId, $postedInvoiceStatuses);
        $unbilledClosedSo = $this->calculateUnbilledClosedSo($customer, $excludeSalesOrderId, $postedInvoiceStatuses);

        $currentExposure = bcadd(bcadd($unpaidAr, $unbilledActiveSo, 2), $unbilledClosedSo, 2);
        $projectedExposure = bcadd($currentExposure, $normalizedAdditional, 2);

        $triggers = [];

        if (bccomp($creditLimit, '0.00', 2) > 0 && $paymentTermsDays > 0) {
            if (bccomp($projectedExposure, $creditLimit, 2) > 0) {
                $triggers[] = 'over_credit_limit';
            }

            if ($overdueInvoicesCount > 0) {
                $triggers[] = 'has_overdue_invoices';
            }
        } elseif ($isCod && $activeUnpaidInvoicesCount > 0) {
            $triggers[] = 'cod_unpaid_balance';
        }

        return [
            'credit_limit' => $creditLimit,
            'payment_terms_days' => $paymentTermsDays,
            'is_cod' => $isCod,
            'unpaid_ar' => $unpaidAr,
            'active_unpaid_invoices_count' => $activeUnpaidInvoicesCount,
            'overdue_invoices_count' => $overdueInvoicesCount,
            'overdue_ar' => $overdueAr,
            'unbilled_active_so' => $unbilledActiveSo,
            'unbilled_closed_so' => $unbilledClosedSo,
            'current_exposure' => $currentExposure,
            'projected_exposure' => $projectedExposure,
            'triggers' => $triggers,
            'can_auto_confirm' => $triggers === [],
        ];
    }

    /**
     * Sum max(0, so.grand_total - total_posted_invoices_for_so) across active SOs.
     *
     * @param  list<string>  $postedInvoiceStatuses
     */
    private function calculateUnbilledActiveSo(Customer $customer, ?int $excludeSalesOrderId, array $postedInvoiceStatuses): string
    {
        $activeSoQuery = SalesOrder::query()
            ->where('customer_id', $customer->id)
            ->whereIn('status', [
                SalesOrderStatus::Confirmed->value,
                SalesOrderStatus::PartiallyDelivered->value,
                SalesOrderStatus::Delivered->value,
            ]);

        if ($excludeSalesOrderId !== null) {
            $activeSoQuery->whereKeyNot($excludeSalesOrderId);
        }

        $activeOrders = $activeSoQuery->get(['id', 'grand_total']);
        if ($activeOrders->isEmpty()) {
            return '0.00';
        }

        $postedTotalsBySo = SalesInvoice::query()
            ->whereIn('sales_order_id', $activeOrders->pluck('id')->all())
            ->whereIn('status', $postedInvoiceStatuses)
            ->groupBy('sales_order_id')
            ->selectRaw('sales_order_id, COALESCE(SUM(grand_total), 0) AS total_posted')
            ->pluck('total_posted', 'sales_order_id');

        $total = '0.00';

        foreach ($activeOrders as $activeOrder) {
            $soGrandTotal = bcadd((string) $activeOrder->grand_total, '0', 2);
            $postedForSo = bcadd((string) ($postedTotalsBySo[$activeOrder->id] ?? '0'), '0', 2);
            $unbilled = bcsub($soGrandTotal, $postedForSo, 2);

            if (bccomp($unbilled, '0.00', 2) > 0) {
                $total = bcadd($total, $unbilled, 2);
            }
        }

        return $total;
    }

    /**
     * Sum gross value (DPP + PPN at so.tax_rate) of posted DO items on closed SOs not actively claimed by posted invoices.
     * DOs claimed only by draft invoices remain in unbilled_closed_so until posted (zero gap, zero double-counting).
     *
     * @param  list<string>  $postedInvoiceStatuses
     */
    private function calculateUnbilledClosedSo(Customer $customer, ?int $excludeSalesOrderId, array $postedInvoiceStatuses): string
    {
        $closedSoQuery = SalesOrder::query()
            ->where('customer_id', $customer->id)
            ->where('status', SalesOrderStatus::Closed->value);

        if ($excludeSalesOrderId !== null) {
            $closedSoQuery->whereKeyNot($excludeSalesOrderId);
        }

        $closedOrders = $closedSoQuery->get(['id', 'tax_rate']);
        if ($closedOrders->isEmpty()) {
            return '0.00';
        }

        $closedOrderIds = $closedOrders->pluck('id')->all();

        $deliveredRows = DB::table('delivery_order_items')
            ->join('delivery_orders', 'delivery_orders.id', '=', 'delivery_order_items.delivery_order_id')
            ->join('sales_order_items', 'sales_order_items.id', '=', 'delivery_order_items.sales_order_item_id')
            ->whereIn('delivery_orders.sales_order_id', $closedOrderIds)
            ->where('delivery_orders.status', DeliveryOrderStatus::Posted->value)
            ->whereNotExists(function ($subQuery) use ($postedInvoiceStatuses): void {
                $subQuery->selectRaw('1')
                    ->from('sales_invoice_delivery_orders')
                    ->join('sales_invoices', 'sales_invoices.id', '=', 'sales_invoice_delivery_orders.sales_invoice_id')
                    ->whereColumn('sales_invoice_delivery_orders.delivery_order_id', 'delivery_orders.id')
                    ->where('sales_invoice_delivery_orders.is_active_claim', true)
                    ->whereIn('sales_invoices.status', $postedInvoiceStatuses);
            })
            ->get([
                'delivery_orders.sales_order_id',
                'delivery_order_items.quantity',
                'sales_order_items.unit_price',
            ]);

        if ($deliveredRows->isEmpty()) {
            return '0.00';
        }

        /** @var array<int, string> $dppBySoId */
        $dppBySoId = [];

        foreach ($deliveredRows as $row) {
            $soId = (int) $row->sales_order_id;
            $unitPrice = bcadd((string) $row->unit_price, '0', 2);
            $lineDpp = bcmul((string) (int) $row->quantity, $unitPrice, 2);
            $dppBySoId[$soId] = bcadd($dppBySoId[$soId] ?? '0.00', $lineDpp, 2);
        }

        $total = '0.00';

        foreach ($closedOrders as $closedOrder) {
            $dpp = $dppBySoId[(int) $closedOrder->id] ?? '0.00';
            if (bccomp($dpp, '0.00', 2) <= 0) {
                continue;
            }

            $tax = SalesOrderService::calculateTaxAmount($dpp, (string) $closedOrder->tax_rate);
            $gross = bcadd($dpp, $tax, 2);
            $total = bcadd($total, $gross, 2);
        }

        return $total;
    }
}
