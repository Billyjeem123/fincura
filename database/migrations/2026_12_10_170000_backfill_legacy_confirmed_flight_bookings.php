<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('flight_bookings') || !Schema::hasColumn('flight_bookings', 'provider_payment_status')) {
            return;
        }

        // 1. Backfill legacy confirmed flight bookings created before the 4-axis lifecycle columns existed
        DB::table('flight_bookings')
            ->where('status', 'confirmed')
            ->where('provider_payment_status', 'unpaid')
            ->update([
                'provider_payment_status' => 'paid',
                'ticketing_status'        => 'issued',
                'provider_paid_at'        => DB::raw('COALESCE(provider_paid_at, updated_at)'),
                'ticketed_at'             => DB::raw('COALESCE(ticketed_at, updated_at)'),
            ]);

        // 2. Link missing transaction_log_id on legacy flight_bookings using TransactionLog payload/reference
        if (Schema::hasTable('transaction_logs')) {
            $unlinked = DB::table('flight_bookings')
                ->whereNull('transaction_log_id')
                ->whereNotNull('provider_booking_id')
                ->select('id', 'user_id', 'provider_booking_id')
                ->get();

            foreach ($unlinked as $booking) {
                $tx = DB::table('transaction_logs')
                    ->where('user_id', $booking->user_id)
                    ->where('type', 'debit')
                    ->where(function ($q) {
                        $q->where('category', 'flight_payment')
                            ->orWhere('service_type', 'flight_payment');
                    })
                    ->where(function ($q) use ($booking) {
                        $q->where('transaction_reference', $booking->provider_booking_id)
                            ->orWhereRaw("JSON_UNQUOTE(JSON_EXTRACT(payload, '$.transaction_reference')) = ?", [$booking->provider_booking_id]);
                    })
                    ->orderByDesc('id')
                    ->first(['id', 'status']);

                if ($tx) {
                    $update = ['transaction_log_id' => $tx->id];
                    if (in_array(strtolower((string) $tx->status), ['successful', 'success'], true)) {
                        $update['provider_payment_status'] = 'paid';
                    }
                    DB::table('flight_bookings')->where('id', $booking->id)->update($update);
                }
            }
        }
    }

    public function down(): void
    {
        // Non-destructive data backfill; intentionally left empty.
    }
};
