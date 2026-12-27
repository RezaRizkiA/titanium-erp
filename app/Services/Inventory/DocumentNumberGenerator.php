<?php

namespace App\Services\Inventory;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class DocumentNumberGenerator
{
    public function generate(string $prefix, ?CarbonInterface $date = null): string
    {
        $normalizedPrefix = mb_strtoupper(trim($prefix));

        if ($normalizedPrefix === '' || mb_strlen($normalizedPrefix) > 16) {
            throw new InvalidArgumentException('Document number prefix must be between 1 and 16 characters.');
        }

        $periodKey = ($date ?? now())->format('Ymd');

        return DB::transaction(function () use ($normalizedPrefix, $periodKey): string {
            $now = now();

            DB::table('document_sequences')->insertOrIgnore([
                'prefix' => $normalizedPrefix,
                'period_key' => $periodKey,
                'last_number' => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $sequence = DB::table('document_sequences')
                ->where('prefix', $normalizedPrefix)
                ->where('period_key', $periodKey)
                ->lockForUpdate()
                ->first();

            $nextNumber = (int) $sequence->last_number + 1;

            DB::table('document_sequences')
                ->where('id', $sequence->id)
                ->update([
                    'last_number' => $nextNumber,
                    'updated_at' => $now,
                ]);

            return sprintf('%s-%s-%04d', $normalizedPrefix, $periodKey, $nextNumber);
        });
    }
}
