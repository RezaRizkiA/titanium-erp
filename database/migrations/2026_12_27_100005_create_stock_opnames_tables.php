<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_opnames', function (Blueprint $table) {
            $table->id();
            $table->string('opname_number', 40)->unique();
            $table->foreignId('warehouse_id')->constrained('warehouses')->restrictOnDelete();
            $table->string('type', 30)->index();
            $table->string('status', 30)->index();
            $table->date('counted_at');
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('submitted_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('submitted_at')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('rejected_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('rejected_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();

            $table->index('warehouse_id');
            $table->index('counted_at');
        });

        Schema::create('stock_opname_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_opname_id')->constrained('stock_opnames')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->integer('system_qty');
            $table->integer('counted_qty');
            $table->integer('difference_qty');
            $table->decimal('unit_cost', 15, 2)->default(0);
            $table->string('notes', 255)->nullable();
            $table->timestamps();

            $table->unique(['stock_opname_id', 'product_id']);
        });

        DB::statement('ALTER TABLE stock_opname_items ADD CONSTRAINT stock_opname_items_system_qty_check CHECK (system_qty >= 0)');
        DB::statement('ALTER TABLE stock_opname_items ADD CONSTRAINT stock_opname_items_counted_qty_check CHECK (counted_qty >= 0)');
        DB::statement('ALTER TABLE stock_opname_items ADD CONSTRAINT stock_opname_items_difference_qty_check CHECK (difference_qty = counted_qty - system_qty)');
        DB::statement('ALTER TABLE stock_opname_items ADD CONSTRAINT stock_opname_items_unit_cost_check CHECK (unit_cost >= 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_opname_items');
        Schema::dropIfExists('stock_opnames');
    }
};
