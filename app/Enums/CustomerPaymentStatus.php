<?php

namespace App\Enums;

enum CustomerPaymentStatus: string
{
    case Posted = 'posted';
    case Void = 'void';

    public function label(): string
    {
        return match ($this) {
            self::Posted => 'Posted',
            self::Void => 'Void',
        };
    }
}
