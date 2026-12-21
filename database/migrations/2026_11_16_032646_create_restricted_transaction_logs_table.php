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
        Schema::create('restricted_transaction_logs', function (Blueprint $table) {
            $table->id();
            $table->string('transaction_reference')->nullable()->index();
            $table->string('vtpass_transaction_id')->nullable()->index();
            // References the restricted_users table
            $table->unsignedBigInteger('restricted_user_id')->index();
            $table->unsignedBigInteger('wallet_id')->nullable();
            $table->string('type', 30)->index(); // credit, debit
            $table->decimal('amount', 18, 2)->default(0.00);
            $table->decimal('charges', 18, 2)->default(0.00);
            $table->decimal('amount_before', 18, 2)->default(0.00);
            $table->decimal('amount_after', 18, 2)->default(0.00);
            $table->longText('payload')->nullable();
            $table->text('description')->nullable();
            $table->string('image')->nullable();
            $table->string('status', 30)->default('pending')->index(); // successful, failed, pending, etc.
            $table->string('provider', 50)->nullable()->index(); // nomba, vtpass, redbiller, system
            $table->string('channel', 50)->nullable();
            $table->string('category', 50)->nullable()->index();
            $table->string('idempotency_key')->nullable()->index();
            $table->string('service_type', 50)->nullable()->index();
            $table->string('fee_sweep_status', 50)->default('skipped_no_fee');
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('restricted_transaction_logs');
    }
};
