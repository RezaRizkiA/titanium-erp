<?php

namespace App\Enums;

enum StockMovementType: string
{
    case OpeningStock = 'opening_stock';
    case AdjustmentIn = 'adjustment_in';
    case AdjustmentOut = 'adjustment_out';
    case TransferOut = 'transfer_out';
    case TransferIn = 'transfer_in';
    case TransferCancelIn = 'transfer_cancel_in';
    case GoodsReceiptIn = 'goods_receipt_in';
    case GoodsReceiptCancelOut = 'goods_receipt_cancel_out';
    case DeliveryOrderOut = 'delivery_order_out';
    case DeliveryOrderCancelIn = 'delivery_order_cancel_in';

    public function label(): string
    {
        return match ($this) {
            self::OpeningStock => 'Opening Stock',
            self::AdjustmentIn => 'Adjustment In',
            self::AdjustmentOut => 'Adjustment Out',
            self::TransferOut => 'Transfer Out',
            self::TransferIn => 'Transfer In',
            self::TransferCancelIn => 'Transfer Cancel In',
            self::GoodsReceiptIn => 'Goods Receipt In',
            self::GoodsReceiptCancelOut => 'Goods Receipt Cancel Out',
            self::DeliveryOrderOut => 'Delivery Order Out',
            self::DeliveryOrderCancelIn => 'Delivery Order Cancel In',
        };
    }

    public function isInbound(): bool
    {
        return match ($this) {
            self::OpeningStock,
            self::AdjustmentIn,
            self::TransferIn,
            self::TransferCancelIn,
            self::GoodsReceiptIn,
            self::DeliveryOrderCancelIn => true,
            self::AdjustmentOut,
            self::TransferOut,
            self::GoodsReceiptCancelOut,
            self::DeliveryOrderOut => false,
        };
    }

    public function recalculatesMovingAverage(): bool
    {
        return match ($this) {
            self::OpeningStock,
            self::AdjustmentIn,
            self::TransferIn,
            self::TransferCancelIn,
            self::GoodsReceiptIn,
            self::DeliveryOrderCancelIn => true,
            self::AdjustmentOut,
            self::TransferOut,
            self::GoodsReceiptCancelOut,
            self::DeliveryOrderOut => false,
        };
    }

    public function isCostReversalOutbound(): bool
    {
        return match ($this) {
            self::GoodsReceiptCancelOut => true,
            self::OpeningStock,
            self::AdjustmentIn,
            self::AdjustmentOut,
            self::TransferOut,
            self::TransferIn,
            self::TransferCancelIn,
            self::GoodsReceiptIn,
            self::DeliveryOrderOut,
            self::DeliveryOrderCancelIn => false,
        };
    }
}
