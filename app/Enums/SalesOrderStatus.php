<?php

namespace App\Enums;

enum SalesOrderStatus: string
{
    case Draft = 'draft';
    case PendingCreditApproval = 'pending_credit_approval';
    case Confirmed = 'confirmed';
    case PartiallyDelivered = 'partially_delivered';
    case Delivered = 'delivered';
    case Closed = 'closed';
    case Rejected = 'rejected';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draft',
            self::PendingCreditApproval => 'Pending Credit Approval',
            self::Confirmed => 'Confirmed',
            self::PartiallyDelivered => 'Partially Delivered',
            self::Delivered => 'Delivered',
            self::Closed => 'Closed Short',
            self::Rejected => 'Rejected',
            self::Cancelled => 'Cancelled',
        };
    }

    /**
     * Statuses visible to warehouse-scoped users who only hold sales-orders.view.
     *
     * @return list<string>
     */
    public static function warehouseVisibleValues(): array
    {
        return [
            self::Confirmed->value,
            self::PartiallyDelivered->value,
            self::Delivered->value,
            self::Closed->value,
        ];
    }

    /**
     * Statuses eligible for delivery (used by the ready_to_deliver filter alias).
     *
     * @return list<string>
     */
    public static function readyToDeliverValues(): array
    {
        return [
            self::Confirmed->value,
            self::PartiallyDelivered->value,
        ];
    }
}
