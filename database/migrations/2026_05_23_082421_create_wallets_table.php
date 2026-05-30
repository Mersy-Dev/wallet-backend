<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('wallets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->decimal('balance', 15, 2)->default(0.00);
            $table->decimal('ledger_balance', 15, 2)->default(0.00); // includes pending
            $table->string('currency', 3)->default('NGN');
            $table->decimal('daily_limit', 15, 2)->default(50000.00);
            $table->decimal('single_transfer_limit', 15, 2)->default(200000.00);
            $table->boolean('is_frozen')->default(false);
            $table->string('freeze_reason')->nullable();
            $table->timestamps();

            $table->unique('user_id');
            $table->index('currency');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wallets');
    }
};