<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sales_invoices', function (Blueprint $table) {
            $table->id();
            $table->string('invoice_number', 40)->unique();
            $table->foreignId('sales_order_id')->constrained('sales_orders')->restrictOnDelete();
            $table->foreignId('customer_id')->constrained('customers')->restrictOnDelete();
            $table->date('invoice_date');
            $table->date('due_date');
            $table->decimal('tax_rate', 5, 2);
            $table->decimal('subtotal', 15, 2);
            $table->decimal('tax_amount', 15, 2);
            $table->decimal('grand_total', 15, 2);
            $table->decimal('total_cogs', 15, 2)->default('0.00');
            $table->decimal('paid_amount', 15, 2)->default('0.00');
            $table->string('status', 30)->default('draft');
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('posted_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('posted_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->text('cancellation_reason')->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('voided_at')->nullable();
            $table->text('void_reason')->nullable();
            $table->timestamps();

            $table->index(['status', 'invoice_date']);
            $table->index(['status', 'due_date']);
            $table->index(['customer_id', 'status']);
            $table->index('sales_order_id');
        });

        DB::statement('ALTER TABLE sales_invoices ADD CONSTRAINT sales_invoices_due_date_check CHECK (due_date >= invoice_date)');
        DB::statement('ALTER TABLE sales_invoices ADD CONSTRAINT sales_invoices_tax_rate_check CHECK (tax_rate >= 0 AND tax_rate <= 100)');
        DB::statement('ALTER TABLE sales_invoices ADD CONSTRAINT sales_invoices_subtotal_check CHECK (subtotal >= 0)');
        DB::statement('ALTER TABLE sales_invoices ADD CONSTRAINT sales_invoices_tax_amount_check CHECK (tax_amount >= 0)');
        DB::statement('ALTER TABLE sales_invoices ADD CONSTRAINT sales_invoices_grand_total_check CHECK (grand_total = subtotal + tax_amount)');
        DB::statement('ALTER TABLE sales_invoices ADD CONSTRAINT sales_invoices_total_cogs_check CHECK (total_cogs >= 0)');
        DB::statement('ALTER TABLE sales_invoices ADD CONSTRAINT sales_invoices_paid_amount_check CHECK (paid_amount >= 0 AND paid_amount <= grand_total)');

        Schema::create('sales_invoice_delivery_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sales_invoice_id')->constrained('sales_invoices')->cascadeOnDelete();
            $table->foreignId('delivery_order_id')->constrained('delivery_orders')->restrictOnDelete();
            $table->boolean('is_active_claim')->default(true);
            $table->timestamps();

            $table->unique(['sales_invoice_id', 'delivery_order_id'], 'sinv_do_invoice_delivery_unique');
        });

        DB::statement('CREATE UNIQUE INDEX sales_invoice_delivery_orders_active_do_unique ON sales_invoice_delivery_orders (delivery_order_id) WHERE is_active_claim = true');

        Schema::create('sales_invoice_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sales_invoice_id')->constrained('sales_invoices')->cascadeOnDelete();
            $table->foreignId('sales_order_item_id')->constrained('sales_order_items')->restrictOnDelete();
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->integer('quantity');
            $table->decimal('unit_price', 15, 2);
            $table->decimal('line_total', 15, 2);
            $table->decimal('cogs_total', 15, 2)->default('0.00');
            $table->timestamps();

            $table->unique(['sales_invoice_id', 'sales_order_item_id'], 'sinv_items_invoice_so_item_unique');
        });

        DB::statement('ALTER TABLE sales_invoice_items ADD CONSTRAINT sales_invoice_items_quantity_check CHECK (quantity > 0)');
        DB::statement('ALTER TABLE sales_invoice_items ADD CONSTRAINT sales_invoice_items_unit_price_check CHECK (unit_price > 0)');
        DB::statement('ALTER TABLE sales_invoice_items ADD CONSTRAINT sales_invoice_items_line_total_check CHECK (line_total > 0)');
        DB::statement('ALTER TABLE sales_invoice_items ADD CONSTRAINT sales_invoice_items_cogs_total_check CHECK (cogs_total >= 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('sales_invoice_items');
        Schema::dropIfExists('sales_invoice_delivery_orders');
        Schema::dropIfExists('sales_invoices');
    }
};
