<?php

namespace App\Enums;

enum StockTransferStatus: string
{
    case Draft = 'draft';
    case Shipped = 'shipped';
    case Received = 'received';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draft',
            self::Shipped => 'Shipped (In-Transit)',
            self::Received => 'Received',
            self::Cancelled => 'Cancelled',
        };
    }
}
