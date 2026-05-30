<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('savings_goals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('title');
            $table->text('description')->nullable();
            $table->decimal('target_amount', 15, 2);
            $table->decimal('current_amount', 15, 2)->default(0.00);
            $table->enum('lock_status', ['locked', 'unlocked'])->default('unlocked');
            $table->boolean('auto_save')->default(false);
            $table->decimal('auto_save_amount', 15, 2)->nullable();
            $table->enum('auto_save_frequency', ['daily', 'weekly', 'monthly'])->nullable();
            $table->date('deadline')->nullable();
            $table->boolean('is_completed')->default(false);
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'is_completed']);
            $table->index(['auto_save', 'auto_save_frequency']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('savings_goals');
    }
};