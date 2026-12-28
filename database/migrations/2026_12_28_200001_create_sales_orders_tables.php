<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sales_orders', function (Blueprint $table) {
            $table->id();
            $table->string('so_number', 40)->unique();
            $table->foreignId('customer_id')->constrained('customers')->restrictOnDelete();
            $table->foreignId('warehouse_id')->constrained('warehouses')->restrictOnDelete();
            $table->string('customer_po_number', 100)->nullable();
            $table->date('order_date');
            $table->date('expected_delivery_date')->nullable();
            $table->integer('payment_terms_days')->default(0);
            $table->decimal('tax_rate', 5, 2)->default('11.00');
            $table->decimal('subtotal', 15, 2)->default('0.00');
            $table->decimal('tax_amount', 15, 2)->default('0.00');
            $table->decimal('grand_total', 15, 2)->default('0.00');
            $table->string('status', 35);
            $table->jsonb('credit_check_triggers')->nullable();
            $table->decimal('credit_limit_snapshot', 15, 2)->nullable();
            $table->decimal('credit_exposure_snapshot', 15, 2)->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('submitted_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('submitted_at')->nullable();
            $table->foreignId('confirmed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('confirmed_at')->nullable();
            $table->foreignId('credit_approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('credit_approved_at')->nullable();
            $table->text('credit_override_reason')->nullable();
            $table->foreignId('rejected_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('rejected_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('closed_at')->nullable();
            $table->text('close_reason')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->text('cancellation_reason')->nullable();
            $table->timestamps();

            $table->index(['customer_id', 'status']);
            $table->index(['warehouse_id', 'status']);
            $table->index('order_date');
        });

        DB::statement('ALTER TABLE sales_orders ADD CONSTRAINT sales_orders_payment_terms_days_check CHECK (payment_terms_days >= 0)');
        DB::statement('ALTER TABLE sales_orders ADD CONSTRAINT sales_orders_tax_rate_check CHECK (tax_rate >= 0 AND tax_rate <= 100)');
        DB::statement('ALTER TABLE sales_orders ADD CONSTRAINT sales_orders_subtotal_check CHECK (subtotal >= 0)');
        DB::statement('ALTER TABLE sales_orders ADD CONSTRAINT sales_orders_tax_amount_check CHECK (tax_amount >= 0)');
        DB::statement('ALTER TABLE sales_orders ADD CONSTRAINT sales_orders_grand_total_check CHECK (grand_total = subtotal + tax_amount)');

        Schema::create('sales_order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sales_order_id')->constrained('sales_orders')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->integer('ordered_qty');
            $table->integer('delivered_qty')->default(0);
            $table->decimal('unit_price', 15, 2);
            $table->decimal('line_total', 15, 2);
            $table->string('notes', 255)->nullable();
            $table->timestamps();

            $table->unique(['sales_order_id', 'product_id']);
        });

        DB::statement('ALTER TABLE sales_order_items ADD CONSTRAINT sales_order_items_ordered_qty_check CHECK (ordered_qty > 0)');
        DB::statement('ALTER TABLE sales_order_items ADD CONSTRAINT sales_order_items_delivered_qty_check CHECK (delivered_qty >= 0 AND delivered_qty <= ordered_qty)');
        DB::statement('ALTER TABLE sales_order_items ADD CONSTRAINT sales_order_items_unit_price_check CHECK (unit_price > 0)');
        DB::statement('ALTER TABLE sales_order_items ADD CONSTRAINT sales_order_items_line_total_check CHECK (line_total > 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('sales_order_items');
        Schema::dropIfExists('sales_orders');
    }
};
