<?php

namespace App\Services\Sales;

use App\Enums\DeliveryOrderStatus;
use App\Enums\SalesOrderStatus;
use App\Models\Customer;
use App\Models\SalesOrder;
use Illuminate\Support\Facades\DB;

class CustomerCreditService
{
    /**
     * Evaluate customer credit exposure and escalation triggers (Stage 2: Sales Orders + closed SO posted Delivery Orders).
     *
     * Callers mutating state must hold a row lock on the customer record before invoking this method.
     * Task 5 wires sales_invoices for unpaid_ar, unbilled_active_so deductions, and excluding invoiced DOs from unbilled_closed_so.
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

        $unbilledActiveSoRaw = $activeSoQuery
            ->selectRaw('COALESCE(SUM(grand_total), 0) AS total')
            ->value('total');

        $unbilledActiveSo = bcadd((string) ($unbilledActiveSoRaw ?? '0'), '0', 2);

        $unpaidAr = '0.00';
        $activeUnpaidInvoicesCount = 0;
        $overdueInvoicesCount = 0;
        $overdueAr = '0.00';
        $unbilledClosedSo = $this->calculateUnbilledClosedSo($customer, $excludeSalesOrderId);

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
     * Sum gross value (DPP + PPN at so.tax_rate) of posted DO items on closed SOs.
     * Task 5 refines this to exclude DOs claimed by posted sales invoices.
     */
    private function calculateUnbilledClosedSo(Customer $customer, ?int $excludeSalesOrderId): string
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
