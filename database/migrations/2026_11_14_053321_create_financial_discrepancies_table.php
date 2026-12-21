<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('financial_discrepancies', function (Blueprint $table) {
            $table->id();
            // Relaxed: Removed ->constrained() to prevent strict FK failures during reconciliation/restricted states
            $table->unsignedBigInteger('user_id')->index();
            $table->unsignedBigInteger('transaction_log_id')->nullable()->index();
            $table->string('provider', 50)->default('safehaven')->index();
            $table->string('discrepancy_type', 80)->index();
            $table->string('virtual_account_number', 30)->nullable()->index();
            $table->string('sweep_reference', 100)->default('NO_SWEEP_REF')->index();
            $table->decimal('local_wallet_balance', 18, 2)->default(0);
            $table->decimal('required_amount', 18, 2)->default(0);
            $table->decimal('provider_reported_balance', 18, 2)->nullable();
            $table->string('status', 30)->default('open')->index(); // open, investigating, resolved
            $table->text('provider_error_message')->nullable();
            $table->json('context')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->unsignedBigInteger('resolved_by')->nullable();
            $table->text('resolution_notes')->nullable();
            $table->timestamps();

            $table->unique(
                ['transaction_log_id', 'discrepancy_type', 'sweep_reference'],
                'financial_discrepancy_tx_type_reference_unique'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('financial_discrepancies');
    }
};
