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
        Schema::create('crypto_providers', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->string('image')->nullable(); // Stores the path to the logo
            $table->string('qr_code')->nullable();
            $table->string('symbol')->nullable();
            $table->string('network')->nullable();
            $table->string('wallet_address')->nullable();
            $table->decimal('rate', 18, 2); // Handles high value crypto rates
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('crypto_providers');
    }
};
