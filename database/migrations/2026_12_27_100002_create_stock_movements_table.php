<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('warehouse_id')->constrained('warehouses')->restrictOnDelete();
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->string('movement_type', 40);
            $table->integer('quantity_delta');
            $table->integer('balance_before');
            $table->integer('balance_after');
            $table->decimal('unit_cost', 15, 2);
            $table->decimal('average_cost_after', 15, 2);
            $table->string('reference_type', 60);
            $table->unsignedBigInteger('reference_id');
            $table->string('reference_number', 50);
            $table->text('notes')->nullable();
            $table->foreignId('actor_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('occurred_at');
            $table->timestamp('created_at')->useCurrent();

            $table->index(['warehouse_id', 'product_id', 'id']);
            $table->index(['reference_type', 'reference_id']);
            $table->index('occurred_at');
            $table->index('movement_type');
        });

        DB::statement('ALTER TABLE stock_movements ADD CONSTRAINT stock_movements_quantity_delta_check CHECK (quantity_delta <> 0)');
        DB::statement('ALTER TABLE stock_movements ADD CONSTRAINT stock_movements_balance_before_check CHECK (balance_before >= 0)');
        DB::statement('ALTER TABLE stock_movements ADD CONSTRAINT stock_movements_balance_after_check CHECK (balance_after >= 0)');
        DB::statement('ALTER TABLE stock_movements ADD CONSTRAINT stock_movements_balance_equation_check CHECK (balance_after = balance_before + quantity_delta)');
        DB::statement('ALTER TABLE stock_movements ADD CONSTRAINT stock_movements_unit_cost_check CHECK (unit_cost >= 0)');
        DB::statement('ALTER TABLE stock_movements ADD CONSTRAINT stock_movements_average_cost_after_check CHECK (average_cost_after >= 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_movements');
    }
};
