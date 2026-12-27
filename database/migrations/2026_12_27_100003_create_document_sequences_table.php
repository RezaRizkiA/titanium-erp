<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('document_sequences', function (Blueprint $table) {
            $table->id();
            $table->string('prefix', 16);
            $table->string('period_key', 16);
            $table->unsignedInteger('last_number')->default(0);
            $table->timestamps();

            $table->unique(['prefix', 'period_key']);
        });

        DB::statement('ALTER TABLE document_sequences ADD CONSTRAINT document_sequences_last_number_check CHECK (last_number >= 0)');
    }

    public function down(): void
    {
        Schema::dropIfExists('document_sequences');
    }
};
