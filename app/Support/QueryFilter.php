<?php

namespace App\Support;

use Illuminate\Http\Request;

class QueryFilter
{
    /**
     * Read a scalar string query parameter safely, falling back to $default for arrays or nulls.
     */
    public static function string(Request $request, string $key, string $default = ''): string
    {
        $value = $request->query($key, $default);

        return is_string($value) ? trim($value) : $default;
    }

    /**
     * Parse a positive signed 64-bit PostgreSQL bigint string, returning null when invalid or out of range.
     */
    public static function positiveBigint(string $value): ?int
    {
        $trimmed = trim($value);

        if ($trimmed === '' || ! ctype_digit($trimmed)) {
            return null;
        }

        if (bccomp($trimmed, '1', 0) < 0 || bccomp($trimmed, '9223372036854775807', 0) > 0) {
            return null;
        }

        return (int) $trimmed;
    }
}
