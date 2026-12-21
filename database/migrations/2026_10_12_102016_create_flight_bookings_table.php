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
        Schema::create('flight_bookings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->onDelete('cascade');
            $table->string('provider_booking_id')->unique();
            $table->string('pnr_number')->nullable()->index();

            // pending (booked, awaiting ticketing), confirmed (ticketed), failed, failed_exception
            $table->string('status')->default('pending')->index();

            // Important trip details (denormalised for fast listing/filtering)
            $table->string('airline_name')->nullable();
            $table->string('departure_code', 10)->nullable()->index();
            $table->string('arrival_code', 10)->nullable()->index();
            $table->string('departure_name')->nullable();
            $table->string('arrival_name')->nullable();
            $table->dateTime('departure_date')->nullable()->index();
            $table->dateTime('return_date')->nullable();

            $table->unsignedInteger('passenger_count')->default(1);
            $table->string('lead_passenger_name')->nullable();
            $table->string('lead_passenger_email')->nullable();

            $table->decimal('amount', 12, 2)->nullable();
            $table->decimal('charges', 12, 2)->nullable();
            $table->decimal('total_amount', 12, 2)->nullable();
            $table->string('currency', 10)->default('NGN');

            // Raw payloads for detail view / debugging
            $table->json('passengers')->nullable();
            $table->json('flight_details')->nullable();
            $table->json('booking_data')->nullable();
            $table->json('ticket_data')->nullable();

            $table->timestamps();

            $table->index(['user_id', 'status']);
            $table->index(['user_id', 'departure_date']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('flight_bookings');
    }
};
