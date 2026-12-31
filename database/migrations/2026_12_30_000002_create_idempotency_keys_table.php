<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('idempotency_keys', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->string('route_name', 120);
            $table->string('key', 64);
            $table->char('request_hash', 64);
            $table->string('status', 20);
            $table->smallInteger('response_status')->nullable();
            $table->text('redirect_url')->nullable();
            $table->text('flash_success')->nullable();
            $table->text('flash_error')->nullable();
            $table->timestamp('expires_at');
            $table->timestamps();

            $table->unique(['user_id', 'route_name', 'key']);
            $table->index('expires_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('idempotency_keys');
    }
};
