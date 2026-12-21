<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('restricted_users', function (Blueprint $table) {
            $table->id();
            $table->string('first_name')->nullable();
            $table->string('last_name')->nullable();
            $table->string('maiden')->nullable();
            $table->string('email')->unique();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('password');
            $table->string('phone')->nullable();
            $table->string('pin')->nullable();
            $table->string('referral_code')->nullable();
            $table->decimal('referral_bonus', 15, 2)->default(0.00);
            $table->string('account_level')->default('tier_1');
            $table->string('username')->nullable();
            $table->string('otp')->nullable();
            $table->string('role')->default('user');
            $table->string('kyc_status')->default('pending');
            $table->string('kyc_type')->default('none');
            $table->string('device_token')->nullable();
            $table->string('device_type')->nullable();
            $table->boolean('is_account_restricted')->default(0);
            $table->boolean('is_ban')->default(0);
            $table->integer('view')->default(1);
            $table->text('reason_restriction')->nullable();
            $table->timestamp('restriction_date')->nullable();
            $table->string('image')->nullable();
            $table->boolean('is_active')->default(1);
            $table->boolean('has_received_migration_transfer')->default(0);
            $table->rememberToken();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('restricted_users');
    }
};
