<?php

namespace App\Enums;

enum StockOpnameType: string
{
    case OpeningStock = 'opening_stock';
    case PeriodicCount = 'periodic_count';

    public function label(): string
    {
        return match ($this) {
            self::OpeningStock => 'Opening Stock',
            self::PeriodicCount => 'Periodic Count',
        };
    }
}
