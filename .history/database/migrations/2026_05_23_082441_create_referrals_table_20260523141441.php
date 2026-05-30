<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('referrals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('referrer_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('referred_id')->constrained('users')->cascadeOnDelete();
            $table->decimal('reward_amount', 15, 2)->default(500.00); // NGN reward
            $table->enum('reward_status', ['pending', 'credited', 'expired'])->default('pending');
            $table->timestamp('credited_at')->nullable();
            $table->timestamps();

            $table->unique('referred_id'); // each user can only be referred once
            $table->index('referrer_id');
            $table->index('reward_status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('referrals');
    }
};