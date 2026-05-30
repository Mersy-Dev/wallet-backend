<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('insights', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->enum('type', [
                'spending_summary',
                'warning',
                'suggestion',
                'achievement',
                'comparison',
            ]);
            $table->string('title');
            $table->text('message');
            $table->string('period')->nullable(); // e.g. "2024-01"
            $table->json('data')->nullable(); // chart data, amounts, etc.
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'type']);
            $table->index(['user_id', 'period']);
            $table->index('expires_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('insights');
    }
};