<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('payment_webhook_events', function (Blueprint $t) {
            $t->id();
            $t->string('provider', 32);                 // nomba, paystack, flutterwave...
            $t->string('event_key', 191);               // provider-specific idempotency key, e.g. "payout_success:<transactionId>"
            $t->string('event_type', 64);
            $t->string('reference', 191)->nullable();   // your best-guess business reference, for searching
            $t->string('request_id', 191)->nullable();  // provider's request/delivery id (audit only, NOT used for dedupe)
            $t->longText('payload');
            $t->string('status', 32)->default('received'); // received | processed | needs_review | failed | dead
            $t->string('result', 64)->nullable();          // success | duplicate_ignored | stale_ignored | manual_review_required ...
            $t->unsignedInteger('attempts')->default(0);
            $t->text('last_error')->nullable();
            $t->timestamp('last_attempt_at')->nullable();
            $t->timestamp('next_retry_at')->nullable();
            $t->timestamp('processed_at')->nullable();
            $t->timestamp('alerted_at')->nullable();
            $t->timestamps();

            $t->unique(['provider', 'event_key'], 'uq_pwe_provider_event_key');
            $t->index(['status', 'next_retry_at'], 'idx_pwe_status_retry');
            $t->index(['provider', 'reference'], 'idx_pwe_provider_reference');
        });

    }

    public function down(): void
    {
        Schema::dropIfExists('payment_webhook_events');
    }
};
