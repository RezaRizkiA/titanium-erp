<?php

namespace App\Services\Sales;

use App\Enums\SalesOrderStatus;
use App\Models\Customer;
use App\Models\SalesOrder;

class CustomerCreditService
{
    /**
     * Evaluate customer credit exposure and escalation triggers (Stage 1: Sales Orders only).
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
        $unbilledClosedSo = '0.00';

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
}
