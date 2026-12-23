<?php

namespace App\Enums;

enum SystemRole: string
{
    case SuperAdmin = 'Super Admin';
    case OperationalManager = 'Operational Manager';
    case Purchasing = 'Purchasing';
    case Warehouse = 'Warehouse';
    case Sales = 'Sales';
    case Finance = 'Finance';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
