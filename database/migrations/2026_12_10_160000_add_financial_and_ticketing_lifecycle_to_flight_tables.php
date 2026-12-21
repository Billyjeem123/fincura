<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('flight_bookings')) {
            Schema::table('flight_bookings', function (Blueprint $table) {
                if (!Schema::hasColumn('flight_bookings', 'provider_payment_status')) {
                    $table->string('provider_payment_status', 40)->default('unpaid')->index()->after('status');
                }
                if (!Schema::hasColumn('flight_bookings', 'ticketing_status')) {
                    $table->string('ticketing_status', 40)->default('not_started')->index()->after('provider_payment_status');
                }
                if (!Schema::hasColumn('flight_bookings', 'ticket_numbers')) {
                    $table->json('ticket_numbers')->nullable()->after('ticketing_status');
                }
                if (!Schema::hasColumn('flight_bookings', 'transaction_log_id')) {
                    $table->unsignedBigInteger('transaction_log_id')->nullable()->index()->after('ticket_numbers');
                }
                if (!Schema::hasColumn('flight_bookings', 'refund_transaction_log_id')) {
                    $table->unsignedBigInteger('refund_transaction_log_id')->nullable()->unique()->after('transaction_log_id');
                }
                if (!Schema::hasColumn('flight_bookings', 'payment_idempotency_key')) {
                    $table->string('payment_idempotency_key', 128)->nullable()->unique()->after('refund_transaction_log_id');
                }
                if (!Schema::hasColumn('flight_bookings', 'payment_request_fingerprint')) {
                    $table->string('payment_request_fingerprint', 64)->nullable()->after('payment_idempotency_key');
                }
                if (!Schema::hasColumn('flight_bookings', 'payment_claimed_at')) {
                    $table->timestamp('payment_claimed_at')->nullable()->after('payment_request_fingerprint');
                }
                if (!Schema::hasColumn('flight_bookings', 'provider_paid_at')) {
                    $table->timestamp('provider_paid_at')->nullable()->after('payment_claimed_at');
                }
                if (!Schema::hasColumn('flight_bookings', 'ticketed_at')) {
                    $table->timestamp('ticketed_at')->nullable()->after('provider_paid_at');
                }
                if (!Schema::hasColumn('flight_bookings', 'invoice_sent_at')) {
                    $table->timestamp('invoice_sent_at')->nullable()->after('ticketed_at');
                }
                if (!Schema::hasColumn('flight_bookings', 'manual_ticketing_notified_at')) {
                    $table->timestamp('manual_ticketing_notified_at')->nullable()->after('invoice_sent_at');
                }
                if (!Schema::hasColumn('flight_bookings', 'provider_verification_notes')) {
                    $table->text('provider_verification_notes')->nullable()->after('manual_ticketing_notified_at');
                }
            });
        }

        if (!Schema::hasTable('flight_idempotency_records')) {
            Schema::create('flight_idempotency_records', function (Blueprint $table) {
                $table->id();
                $table->string('idempotency_key', 128)->unique();
                $table->unsignedBigInteger('user_id')->index();
                $table->string('provider_booking_id', 100)->index();
                $table->string('request_fingerprint', 64);
                $table->string('status', 40)->default('processing')->index();
                $table->unsignedSmallInteger('http_status')->nullable();
                $table->unsignedBigInteger('transaction_log_id')->nullable()->index();
                $table->json('response_payload')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('flight_idempotency_records');

        if (Schema::hasTable('flight_bookings')) {
            Schema::table('flight_bookings', function (Blueprint $table) {
                $columns = [
                    'provider_payment_status',
                    'ticketing_status',
                    'ticket_numbers',
                    'transaction_log_id',
                    'refund_transaction_log_id',
                    'payment_idempotency_key',
                    'payment_request_fingerprint',
                    'payment_claimed_at',
                    'provider_paid_at',
                    'ticketed_at',
                    'invoice_sent_at',
                    'manual_ticketing_notified_at',
                    'provider_verification_notes',
                ];
                foreach ($columns as $col) {
                    if (Schema::hasColumn('flight_bookings', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }
    }
};
