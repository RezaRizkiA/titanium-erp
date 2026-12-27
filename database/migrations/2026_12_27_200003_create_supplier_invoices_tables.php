<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('supplier_invoices', function (Blueprint $table) {
            $table->id();
            $table->string('invoice_number', 40)->unique();
            $table->string('supplier_invoice_number', 100);
            $table->foreignId('purchase_order_id')->constrained('purchase_orders')->restrictOnDelete();
            $table->foreignId('supplier_id')->constrained('suppliers')->restrictOnDelete();
            $table->date('invoice_date');
            $table->date('due_date');
            $table->decimal('tax_rate', 5, 2);
            $table->decimal('subtotal', 15, 2);
            $table->decimal('tax_amount', 15, 2);
            $table->decimal('grand_total', 15, 2);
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

            $table->index(['status', 'due_date']);
            $table->index('purchase_order_id');
            $table->index('invoice_date');
        });

        DB::statement("CREATE UNIQUE INDEX supplier_invoices_active_supplier_number_unique ON supplier_invoices (supplier_id, LOWER(supplier_invoice_number)) WHERE status NOT IN ('cancelled', 'void')");
        DB::statement('ALTER TABLE supplier_invoices ADD CONSTRAINT supplier_invoices_due_date_check CHECK (due_date >= invoice_date)');
        DB::statement('ALTER TABLE supplier_invoices ADD CONSTRAINT supplier_invoices_tax_rate_check CHECK (tax_rate >= 0 AND tax_rate <= 100)');
        DB::statement('ALTER TABLE supplier_invoices ADD CONSTRAINT supplier_invoices_subtotal_check CHECK (subtotal >= 0)');
        DB::statement('ALTER TABLE supplier_invoices ADD CONSTRAINT supplier_invoices_tax_amount_check CHECK (tax_amount >= 0)');
        DB::statement('ALTER TABLE supplier_invoices ADD CONSTRAINT supplier_invoices_grand_total_check CHECK (grand_total = subtotal + tax_amount)');
        DB::statement('ALTER TABLE supplier_invoices ADD CONSTRAINT supplier_invoices_paid_amount_check CHECK (paid_amount >= 0 AND paid_amount <= grand_total)');

        Schema::create('supplier_invoice_goods_receipts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_invoice_id')->constrained('supplier_invoices')->cascadeOnDelete();
            $table->foreignId('goods_receipt_id')->constrained('goods_receipts')->restrictOnDelete();
            $table->boolean('is_active_claim')->default(true);
            $table->timestamps();

            $table->unique(['supplier_invoice_id', 'goods_receipt_id'], 'sinv_gr_invoice_receipt_unique');
        });

        DB::statement('CREATE UNIQUE INDEX supplier_invoice_goods_receipts_active_gr_unique ON supplier_invoice_goods_receipts (goods_receipt_id) WHERE is_active_claim = true');

        Schema::create('supplier_invoice_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supplier_invoice_id')->constrained('supplier_invoices')->cascadeOnDelete();
            $table->foreignId('purchase_order_item_id')->constrained('purchase_order_items')->restrictOnDelete();
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->integer('quantity');
            $table->decimal('unit_price', 15, 2);
            $table->decimal('line_total', 15, 2);
            $table->timestamps();

            $table->unique(['supplier_invoice_id', 'purchase_order_item_id'], 'sinv_items_invoice_po_item_unique');
        });

        DB::statement('ALTER TABLE supplier_invoice_items ADD CONSTRAINT supplier_invoice_items_quantity_check CHECK (quantity > 0)');
        DB::statement('ALTER TABLE supplier_invoice_items ADD CONSTRAINT supplier_invoice_items_unit_price_check CHECK (unit_price > 0)');
        DB::statement('ALTER TABLE supplier_invoice_items ADD CONSTRAINT supplier_invoice_items_line_total_check CHECK (line_total > 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_invoice_items');
        Schema::dropIfExists('supplier_invoice_goods_receipts');
        Schema::dropIfExists('supplier_invoices');
    }
};
