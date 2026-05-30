<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('phone')->nullable()->after('email');
            $table->enum('kyc_status', ['unverified', 'pending', 'verified'])->default('unverified')->after('phone');
            $table->tinyInteger('kyc_tier')->default(1)->after('kyc_status');
            $table->string('bvn_hash')->nullable()->after('kyc_tier');
            $table->string('two_factor_secret')->nullable()->after('bvn_hash');
            $table->boolean('two_factor_enabled')->default(false)->after('two_factor_secret');
            $table->string('referral_code')->unique()->nullable()->after('two_factor_enabled');
            $table->foreignId('referred_by')->nullable()->constrained('users')->nullOnDelete()->after('referral_code');
            $table->timestamp('phone_verified_at')->nullable()->after('referred_by');
            $table->boolean('is_active')->default(true)->after('phone_verified_at');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropForeign(['referred_by']);
            $table->dropColumn([
                'phone', 'kyc_status', 'kyc_tier', 'bvn_hash',
                'two_factor_secret', 'two_factor_enabled',
                'referral_code', 'referred_by', 'phone_verified_at', 'is_active',
            ]);
        });
    }
};