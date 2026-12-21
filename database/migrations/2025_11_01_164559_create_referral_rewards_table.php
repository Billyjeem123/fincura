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
        // Drop constraints safely before recreating
        Schema::disableForeignKeyConstraints();
        Schema::dropIfExists('referral_rewards');
        Schema::enableForeignKeyConstraints();

        Schema::create('referral_rewards', function (Blueprint $table) {
            $table->id();
            $table->foreignId('referrer_id')
                ->constrained('users')
                ->onDelete('cascade');
            $table->foreignId('referee_id')
                ->constrained('users')
                ->onDelete('cascade');
            $table->foreignId('referral_id')
                ->constrained('referrals')
                ->onDelete('cascade');
            $table->foreignId('transaction_id')
                ->constrained('transaction_logs')
                ->onDelete('cascade');
            $table->foreignId('reward_transaction_id')
                ->nullable()
                ->constrained('transaction_logs')
                ->onDelete('set null');
            $table->decimal('reward_amount', 10, 2);
            $table->decimal('referee_deposit_amount', 10, 2);
            $table->enum('status', ['pending', 'paid', 'failed'])->default('paid');
            $table->timestamp('rewarded_at');
            $table->timestamps();

            // Prevent duplicate rewards per referral
            $table->unique('referral_id', 'unique_referral_reward');
        });
    }


    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('referral_rewards');
    }
};
