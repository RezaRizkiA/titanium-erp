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

    public function label(): string
    {
        return match ($this) {
            self::OpeningStock => 'Opening Stock',
            self::AdjustmentIn => 'Adjustment In',
            self::AdjustmentOut => 'Adjustment Out',
            self::TransferOut => 'Transfer Out',
            self::TransferIn => 'Transfer In',
            self::TransferCancelIn => 'Transfer Cancel In',
        };
    }

    public function isInbound(): bool
    {
        return match ($this) {
            self::OpeningStock,
            self::AdjustmentIn,
            self::TransferIn,
            self::TransferCancelIn => true,
            self::AdjustmentOut,
            self::TransferOut => false,
        };
    }

    public function recalculatesMovingAverage(): bool
    {
        return match ($this) {
            self::OpeningStock,
            self::AdjustmentIn,
            self::TransferIn,
            self::TransferCancelIn => true,
            self::AdjustmentOut,
            self::TransferOut => false,
        };
    }
}
