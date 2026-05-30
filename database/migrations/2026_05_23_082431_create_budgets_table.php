<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('budgets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('title');
            $table->string('category')->nullable(); // food, transport, shopping, etc.
            $table->decimal('amount_limit', 15, 2);
            $table->decimal('spent_amount', 15, 2)->default(0.00);
            $table->enum('period', ['weekly', 'monthly'])->default('monthly');
            $table->date('start_date');
            $table->date('end_date');
            $table->tinyInteger('alert_threshold')->default(80); // alert at 80%
            $table->boolean('alert_sent_80')->default(false);
            $table->boolean('alert_sent_100')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['user_id', 'is_active']);
            $table->index(['user_id', 'period']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('budgets');
    }
};