<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inventory_stocks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('warehouse_id')->constrained('warehouses')->restrictOnDelete();
            $table->foreignId('product_id')->constrained('products')->restrictOnDelete();
            $table->integer('qty_on_hand')->default(0);
            $table->decimal('average_cost', 15, 2)->default(0);
            $table->timestamps();

            $table->unique(['warehouse_id', 'product_id']);
            $table->index('product_id');
        });

        DB::statement('ALTER TABLE inventory_stocks ADD CONSTRAINT inventory_stocks_qty_on_hand_check CHECK (qty_on_hand >= 0)');
        DB::statement('ALTER TABLE inventory_stocks ADD CONSTRAINT inventory_stocks_average_cost_check CHECK (average_cost >= 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory_stocks');
    }
};
