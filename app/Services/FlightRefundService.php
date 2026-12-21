<?php

namespace App\Services;

use App\Helpers\FlightLogger;
use App\Models\FlightBooking;
use App\Models\FlightTransaction;
use App\Models\TransactionLog;
use App\Models\Wallet;
use Illuminate\Support\Facades\DB;

/**
 * Exactly-once, evidence-gated flight refund service.
 *
 * Strictly enforces:
 * - Never refunds on Wakanow timeout/ambiguity, manual ticketing, or SafeHaven sweep failure.
 * - Pre-settlement refunds require confirmed provider payment failure.
 * - Post-payment cancellation refunds require explicit verified provider refund evidence
 *   and distinguish unsettled vs. already-settled SafeHaven revenue accounting.
 */
class FlightRefundService
{
    /**
     * Refund a customer's wallet ONLY when Wakanow has definitively rejected payment
     * (never on timeout, network error, manual ticketing, or settlement failure).
     */
    public function refundConfirmedPaymentFailure(
        FlightBooking $booking,
        TransactionLog $debitTransaction,
        string $reason
    ): array {
        return DB::transaction(function () use ($booking, $debitTransaction, $reason): array {
            /** @var FlightBooking $lockedBooking */
            $lockedBooking = FlightBooking::whereKey($booking->id)->lockForUpdate()->firstOrFail();
            /** @var TransactionLog $lockedDebit */
            $lockedDebit = TransactionLog::whereKey($debitTransaction->id)->lockForUpdate()->firstOrFail();

            // Fail-closed: never refund if provider payment was confirmed or ambiguous
            if (in_array($lockedBooking->provider_payment_status, [
                FlightBooking::PAYMENT_PAID,
                FlightBooking::PAYMENT_UNKNOWN_TIMEOUT,
            ], true)) {
                FlightLogger::error('[FLIGHT-REFUND-BLOCKED] Refused pre-settlement refund on paid/ambiguous booking.', [
                    'booking_id'              => $lockedBooking->provider_booking_id,
                    'transaction_id'          => $lockedDebit->id,
                    'provider_payment_status' => $lockedBooking->provider_payment_status,
                ]);

                return [
                    'success' => false,
                    'status'  => 'blocked_paid_or_ambiguous',
                    'message' => 'Cannot automatically refund a paid or unverified flight booking.',
                ];
            }

            // Exactly-once guard: already refunded?
            $refundRef = 'FLREF-' . $lockedDebit->id;
            $existingRefund = $lockedBooking->refund_transaction_log_id
                ? TransactionLog::find($lockedBooking->refund_transaction_log_id)
                : TransactionLog::where('transaction_reference', $refundRef)->first();

            if ($existingRefund) {
                return [
                    'success'               => true,
                    'status'                => 'already_refunded',
                    'duplicate'             => true,
                    'refund_transaction_id' => $existingRefund->id,
                    'message'               => 'Flight debit was already refunded.',
                ];
            }

            // Guard against already-settled sweeps (cannot treat as unsettled failure)
            if ($lockedDebit->fee_sweep_status === 'completed') {
                FlightLogger::error('[FLIGHT-REFUND-BLOCKED] Debit already swept to SafeHaven revenue; requires post-settlement refund path.', [
                    'booking_id'     => $lockedBooking->provider_booking_id,
                    'transaction_id' => $lockedDebit->id,
                ]);

                return [
                    'success' => false,
                    'status'  => 'requires_post_settlement_refund',
                    'message' => 'Original payment was already settled; use verified cancellation refund flow.',
                ];
            }

            $refundAmount = bcadd(
                bcadd((string) ($lockedDebit->amount ?? '0'), '0', 2),
                bcadd((string) ($lockedDebit->charges ?? '0'), '0', 2),
                2
            );

            $wallet = Wallet::where('user_id', $lockedDebit->user_id)->lockForUpdate()->firstOrFail();
            $before = bcadd((string) $wallet->amount, '0', 2);
            $after = bcadd($before, $refundAmount, 2);

            $wallet->amount = $after;
            $wallet->save();

            $lockedDebit->update([
                'status'           => 'failed',
                'fee_sweep_status' => 'skipped_refunded',
                'fee_sweep_error'  => "Refunded after confirmed provider payment failure: {$reason}",
            ]);

            $refundLog = TransactionLog::create([
                'user_id'               => $lockedDebit->user_id,
                'wallet_id'             => $wallet->id,
                'type'                  => 'credit',
                'amount'                => $refundAmount,
                'charges'               => '0.00',
                'category'              => 'flight_refund',
                'service_type'          => 'flight_refund',
                'transaction_reference' => $refundRef,
                'amount_before'         => $before,
                'amount_after'          => $after,
                'status'                => 'successful',
                'provider'              => 'wallet',
                'currency'              => 'NGN',
                'fee_sweep_status'      => 'skipped_no_fee',
                'description'           => "Flight payment refund for Booking {$lockedBooking->provider_booking_id}",
                'payload'               => [
                    'source'              => 'flight_confirmed_payment_failure',
                    'original_debit_id'   => $lockedDebit->id,
                    'provider_booking_id' => $lockedBooking->provider_booking_id,
                    'accounting_mode'     => 'pre_settlement_release',
                    'reason'              => $reason,
                ],
            ]);

            $lockedBooking->update([
                'status'                    => FlightBooking::STATUS_FAILED,
                'provider_payment_status'   => FlightBooking::PAYMENT_FAILED,
                'ticketing_status'          => FlightBooking::TICKETING_FAILED,
                'refund_transaction_log_id' => $refundLog->id,
            ]);

            FlightTransaction::where('reference', $lockedBooking->provider_booking_id)
                ->update(['status' => 'failed']);

            FlightLogger::log('[FLIGHT-REFUND] Completed exactly-once pre-settlement refund.', [
                'booking_id'            => $lockedBooking->provider_booking_id,
                'original_debit_id'     => $lockedDebit->id,
                'refund_transaction_id' => $refundLog->id,
                'refund_amount'         => $refundAmount,
            ]);

            return [
                'success'               => true,
                'status'                => 'refunded',
                'duplicate'             => false,
                'refund_transaction_id' => $refundLog->id,
                'accounting_mode'       => 'pre_settlement_release',
                'refund_amount'         => $refundAmount,
                'new_balance'           => $after,
            ];
        });
    }

    /**
     * Controlled refund for a PAID booking that Wakanow subsequently cancelled and refunded.
     *
     * Handles BOTH:
     *  - Unsettled original payment (SafeHaven VA still holds customer funds -> cancel sweep & credit wallet).
     *  - Already-settled original payment (SafeHaven revenue already received funds -> credit wallet and
     *    record `post_settlement_disbursement_required` obligation from safehaven_revenue_account).
     */
    public function processVerifiedCancellationRefund(
        FlightBooking $booking,
        string $providerRefundReference,
        string $reason,
        ?int $adminId = null
    ): array {
        if (trim($providerRefundReference) === '') {
            throw new \InvalidArgumentException('Verified provider refund reference is required.');
        }

        return DB::transaction(function () use ($booking, $providerRefundReference, $reason, $adminId): array {
            /** @var FlightBooking $lockedBooking */
            $lockedBooking = FlightBooking::whereKey($booking->id)->lockForUpdate()->firstOrFail();

            if (!$lockedBooking->transaction_log_id) {
                return [
                    'success' => false,
                    'status'  => 'missing_debit_transaction',
                    'message' => 'Booking has no linked debit transaction.',
                ];
            }

            /** @var TransactionLog $lockedDebit */
            $lockedDebit = TransactionLog::whereKey($lockedBooking->transaction_log_id)->lockForUpdate()->firstOrFail();

            $refundRef = 'FLREF-' . $lockedDebit->id;
            $existingRefund = $lockedBooking->refund_transaction_log_id
                ? TransactionLog::find($lockedBooking->refund_transaction_log_id)
                : TransactionLog::where('transaction_reference', $refundRef)->first();

            if ($existingRefund) {
                return [
                    'success'               => true,
                    'status'                => 'already_refunded',
                    'duplicate'             => true,
                    'refund_transaction_id' => $existingRefund->id,
                ];
            }

            $wasSettled = $lockedDebit->fee_sweep_status === 'completed';
            $accountingMode = $wasSettled
                ? 'post_settlement_disbursement_required'
                : 'pre_settlement_sweep_cancelled';

            $refundAmount = bcadd(
                bcadd((string) ($lockedDebit->amount ?? '0'), '0', 2),
                bcadd((string) ($lockedDebit->charges ?? '0'), '0', 2),
                2
            );

            $wallet = Wallet::where('user_id', $lockedDebit->user_id)->lockForUpdate()->firstOrFail();
            $before = bcadd((string) $wallet->amount, '0', 2);
            $after = bcadd($before, $refundAmount, 2);

            $wallet->amount = $after;
            $wallet->save();

            if (!$wasSettled) {
                $lockedDebit->update([
                    'fee_sweep_status' => 'skipped_refunded',
                    'fee_sweep_error'  => "Sweep cancelled due to verified Wakanow cancellation refund ({$providerRefundReference}).",
                ]);
            }

            $refundLog = TransactionLog::create([
                'user_id'               => $lockedDebit->user_id,
                'wallet_id'             => $wallet->id,
                'type'                  => 'credit',
                'amount'                => $refundAmount,
                'charges'               => '0.00',
                'category'              => 'flight_refund',
                'service_type'          => 'flight_refund',
                'transaction_reference' => $refundRef,
                'amount_before'         => $before,
                'amount_after'          => $after,
                'status'                => 'successful',
                'provider'              => 'wallet',
                'currency'              => 'NGN',
                'fee_sweep_status'      => 'skipped_no_fee',
                'description'           => "Verified flight cancellation refund for Booking {$lockedBooking->provider_booking_id}",
                'payload'               => [
                    'source'                    => 'flight_verified_cancellation_refund',
                    'original_debit_id'         => $lockedDebit->id,
                    'original_sweep_status'     => $lockedDebit->fee_sweep_status,
                    'provider_booking_id'       => $lockedBooking->provider_booking_id,
                    'provider_refund_reference' => $providerRefundReference,
                    'accounting_mode'           => $accountingMode,
                    'requires_revenue_clawback' => $wasSettled,
                    'admin_id'                  => $adminId,
                    'reason'                    => $reason,
                ],
            ]);

            $lockedBooking->update([
                'status'                      => FlightBooking::STATUS_REFUNDED,
                'provider_payment_status'     => FlightBooking::PAYMENT_REFUNDED,
                'ticketing_status'            => FlightBooking::TICKETING_CANCELLED,
                'refund_transaction_log_id'   => $refundLog->id,
                'provider_verification_notes' => "Verified cancellation refund ({$providerRefundReference}): {$reason}",
            ]);

            FlightTransaction::where('reference', $lockedBooking->provider_booking_id)
                ->update(['status' => 'refunded']);

            FlightLogger::log('[FLIGHT-REFUND] Completed verified post-payment cancellation refund.', [
                'booking_id'                => $lockedBooking->provider_booking_id,
                'original_debit_id'         => $lockedDebit->id,
                'refund_transaction_id'     => $refundLog->id,
                'accounting_mode'           => $accountingMode,
                'requires_revenue_clawback' => $wasSettled,
                'refund_amount'             => $refundAmount,
            ]);

            return [
                'success'                   => true,
                'status'                    => 'refunded',
                'duplicate'                 => false,
                'refund_transaction_id'     => $refundLog->id,
                'accounting_mode'           => $accountingMode,
                'requires_revenue_clawback' => $wasSettled,
                'refund_amount'             => $refundAmount,
                'new_balance'               => $after,
            ];
        });
    }
}
