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
        Schema::create('flight_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->onDelete('cascade');
            $table->string('reference')->unique();
            $table->string('idempotency_key')->nullable()->unique(); // For duplicate request detection
            $table->decimal('amount', 10, 2);
            $table->string('status')->default('pending'); // pending, confirmed, failed, cancelled, failed_exception
            $table->json('flight_details');
            $table->json('response_data')->nullable();
            $table->timestamps();

            $table->index('idempotency_key');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('flight_transactions');
    }
};
