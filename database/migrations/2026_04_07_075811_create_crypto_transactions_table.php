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
        if (!Schema::hasTable('crypto_transactions')) {

            Schema::create('crypto_transactions', function (Blueprint $table) {
                $table->id();

                $table->foreignId('user_id')->constrained();
                $table->foreignId('provider_id')->constrained('crypto_providers');

                $table->decimal('amount_usd', 18, 2);
                $table->decimal('rate_at_time', 18, 2);
                $table->decimal('expected_naira', 18, 2);

                $table->string('proof_image');
                $table->string('transaction_hash')->nullable();

                $table->enum('status', ['pending', 'approved', 'declined'])->default('pending');

                $table->timestamps();
            });

        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('crypto_transactions');
    }
};
