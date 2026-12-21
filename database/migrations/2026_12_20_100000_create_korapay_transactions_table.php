<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('korapay_transactions', function (Blueprint $table) {
            $table->engine = 'InnoDB';

            $table->id();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reference')->unique();
            $table->string('provider_reference')->nullable()->index();
            $table->string('type', 32)->index(); // payin | payout | refund
            $table->string('status', 32)->default('processing')->index(); // processing | success | failed
            $table->decimal('amount', 15, 2);
            $table->decimal('fee', 15, 2)->default(0.00);
            $table->string('currency', 10)->default('NGN');
            $table->string('account_number', 32)->nullable();
            $table->string('account_name')->nullable();
            $table->string('bank_code', 20)->nullable();
            $table->string('narration')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('korapay_transactions');
    }
};
