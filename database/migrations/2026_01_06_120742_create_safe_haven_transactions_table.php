<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('safe_haven_transactions', function (Blueprint $table) {
            $table->id();

            /*
            |--------------------------------------------------------------------------
            | Relations / Identifiers
            |--------------------------------------------------------------------------
            */
            $table->unsignedBigInteger('transaction_log_id')->nullable()->index();
            $table->unsignedBigInteger('user_id')->nullable()->index();

            $table->string('safe_haven_transaction_id')->index(); // SafeHaven transaction _id
            $table->string('reference')->unique();     // paymentReference / internal ref
            $table->string('merchant_tx_ref')->nullable();
            $table->string('order_id')->nullable();

            $table->string('session_id')->nullable();
            $table->string('payment_reference')->nullable();
            $table->string('name_enquiry_reference')->nullable();
            $table->string('virtual_account_id')->nullable();

            /*
            |--------------------------------------------------------------------------
            | Financials
            |--------------------------------------------------------------------------
            */
            $table->decimal('amount', 15, 2);
            $table->decimal('fees', 15, 2)->default(0);
            $table->decimal('vat', 15, 2)->default(0);
            $table->decimal('stamp_duty', 15, 2)->default(0);
            $table->string('currency', 3)->default('NGN');

            /*
            |--------------------------------------------------------------------------
            | Transfer / Channel Info
            |--------------------------------------------------------------------------
            */
            $table->string('transfer_type')->nullable();      // Inwards / Outwards
            $table->string('provider')->nullable();           // safehaven
            $table->string('provider_channel')->nullable();   // NIP, INTERNAL, etc

            /*
            |--------------------------------------------------------------------------
            | Account Details
            |--------------------------------------------------------------------------
            */
            $table->string('credit_account_name')->nullable();
            $table->string('credit_account_number')->nullable();
            $table->string('debit_account_name')->nullable();
            $table->string('debit_account_number')->nullable();

            /*
            |--------------------------------------------------------------------------
            | Response / Status
            |--------------------------------------------------------------------------
            */
            $table->string('response_code')->nullable();
            $table->string('response_message')->nullable();
            $table->string('status')->index();                // success, pending, failed
            $table->boolean('is_reversed')->default(false);
            $table->string('reversal_reference')->nullable();

            /*
            |--------------------------------------------------------------------------
            | Misc
            |--------------------------------------------------------------------------
            */
            $table->string('narration')->nullable();
            $table->string('webhook_type')->nullable();

            /*
            |--------------------------------------------------------------------------
            | Metadata / Raw Payload
            |--------------------------------------------------------------------------
            */
            $table->json('metadata')->nullable();

            /*
            |--------------------------------------------------------------------------
            | Timestamps
            |--------------------------------------------------------------------------
            */
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();

            /*
            |--------------------------------------------------------------------------
            | Optional FKs
            |--------------------------------------------------------------------------
            */
            // $table->foreign('transaction_log_id')->references('id')->on('transaction_logs');
            // $table->foreign('user_id')->references('id')->on('users');
        });

    }

    public function down(): void
    {
        Schema::dropIfExists('safe_haven_transactions');
    }
};
