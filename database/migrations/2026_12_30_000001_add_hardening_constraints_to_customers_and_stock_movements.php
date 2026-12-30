<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE customers ADD CONSTRAINT customers_credit_limit_check CHECK (credit_limit >= 0)');
        DB::statement('ALTER TABLE customers ADD CONSTRAINT customers_payment_terms_days_check CHECK (payment_terms_days >= 0)');
        DB::statement("CREATE UNIQUE INDEX stock_movements_opening_stock_unique ON stock_movements (warehouse_id, product_id) WHERE movement_type = 'opening_stock'");
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS stock_movements_opening_stock_unique');
        DB::statement('ALTER TABLE customers DROP CONSTRAINT IF EXISTS customers_payment_terms_days_check');
        DB::statement('ALTER TABLE customers DROP CONSTRAINT IF EXISTS customers_credit_limit_check');
    }
};
