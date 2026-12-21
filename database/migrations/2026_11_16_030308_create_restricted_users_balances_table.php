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
        Schema::create('restricted_users_balances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restricted_user_id')->constrained('restricted_users')->cascadeOnDelete();
            $table->decimal('amount', 15, 2)->default(0.00);
            $table->decimal('locked_amount', 15, 2)->default(0.00);
            $table->string('status')->default('active');
            $table->boolean('has_exceeded_limit')->default(0);
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('restricted_users_balances');
    }
};
