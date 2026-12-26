<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('generations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            // Rows outlive the account, anonymised, so the spend cap stays accurate.
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('idempotency_key', 100)->nullable();
            $table->string('input_hash', 64)->nullable();
            $table->string('status', 20);
            $table->longText('input')->nullable();   // encrypted, purged when finished
            $table->longText('result')->nullable();  // encrypted, purged after delivery
            $table->string('error_code', 40)->nullable();
            $table->string('model')->nullable();
            $table->unsignedInteger('input_tokens')->default(0);
            $table->unsignedInteger('output_tokens')->default(0);
            $table->unsignedBigInteger('cost_microusd')->default(0);
            $table->unsignedBigInteger('reserved_microusd')->default(0);
            $table->timestamp('queued_at')->index();
            $table->timestamp('expires_at')->nullable()->index();
            $table->timestamps();

            $table->unique(['user_id', 'idempotency_key']);
            $table->index(['status', 'queued_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('generations');
    }
};
