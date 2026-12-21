<?php

namespace App\Services;

use App\Events\UserNgnDisbursementRequested;
use App\Helpers\VirtualLogger;
use App\Models\CardTransaction;
use App\Models\NairaCard;
use App\Models\Settings;
use App\Models\TransactionLog;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Support\Facades\DB;
use Throwable;


class CardWebhookService
{
    public function handleAuthorization(array $payload): array
    {
        $cardId = $payload['card_Id'] ?? null;
        $authorizationId = $payload['authorization.request'] ?? null;
        $merchantAmount = $payload['merchantAmount'] ?? 0;

        if (!$cardId || !$authorizationId) {
            return ['APPROVE' => 'NO', 'reason' => 'Invalid request data'];
        }

        $nairaCard = NairaCard::where('card_id', $cardId)->first();
        if (!$nairaCard) {
            return ['APPROVE' => 'NO', 'reason' => 'Card not found'];
        }

        if ($nairaCard->status !== 'active') {
            return ['APPROVE' => 'NO', 'reason' => 'Card is not active'];
        }

        $wallet = Wallet::where('user_id', $nairaCard->user_id)->first();
        if (!$wallet) {
            return ['APPROVE' => 'NO', 'reason' => 'Wallet not found'];
        }

        if ($wallet->amount < $merchantAmount) {
            return ['APPROVE' => 'NO', 'reason' => 'Insufficient balance'];
        }

        CardTransaction::create([
            'user_id' => $nairaCard->user_id,
            'card_id' => $cardId,
            'authorization_id' => $authorizationId,
            'amount' => $merchantAmount,
            'currency' => $payload['currency'] ?? 'NGN',
            'merchant_name' => $payload['merchant']['name'] ?? null,
            'merchant_id' => $payload['merchant']['merchantId'] ?? null,
            'channel' => $payload['channel'] ?? null,
            'type' => $payload['type'] ?? 'purchase',
            'status' => 'pending',
            'payload' => $payload,
        ]);

        return ['APPROVE' => 'YES'];
    }

    public function handleTransactionCreated(array $payload): array
    {
        $transactionId = $payload['transaction.created'] ?? null;
        $cardId = $payload['card_Id'] ?? null;
        $merchantAmount = bcadd((string) ($payload['merchantAmount'] ?? '0'), '0', 2);
        $fee = bcadd((string) ($payload['fee'] ?? '0'), '0', 2);
        $totalAmount = bcadd($merchantAmount, $fee, 2);
        $currency = strtoupper((string) ($payload['currency'] ?? 'NGN'));

        if (!$transactionId || !$cardId) {
            return ['success' => false, 'message' => 'Invalid data'];
        }

        $nairaCard = NairaCard::where('card_id', $cardId)->first();
        if (!$nairaCard) {
            return ['success' => false, 'message' => 'Card not found'];
        }

        $createdLog = null;

        DB::transaction(function () use ($nairaCard, $transactionId, $totalAmount, $merchantAmount, $fee, $currency, $payload, $cardId, &$createdLog) {
            // Idempotency guard before touching wallet
            $existing = CardTransaction::where('transaction_id', $transactionId)->lockForUpdate()->first();
            if ($existing && $existing->status === 'completed') {
                return;
            }

            $wallet = Wallet::where('user_id', $nairaCard->user_id)->lockForUpdate()->first();

            if ($wallet && bccomp((string) $wallet->amount, $totalAmount, 2) >= 0) {
                $before = bcadd((string) $wallet->amount, '0', 2);
                $after = bcsub($before, $totalAmount, 2);
                $wallet->amount = $after;
                $wallet->save();

                CardTransaction::updateOrCreate(
                    ['transaction_id' => $transactionId],
                    [
                        'user_id' => $nairaCard->user_id,
                        'card_id' => $cardId,
                        'transaction_id' => $transactionId,
                        'amount' => $merchantAmount,
                        'fee' => $fee,
                        'total_amount' => $totalAmount,
                        'currency' => $currency,
                        'merchant_name' => $payload['merchant']['name'] ?? null,
                        'merchant_id' => $payload['merchant']['merchantId'] ?? null,
                        'channel' => $payload['channel'] ?? null,
                        'type' => $payload['type'] ?? 'purchase',
                        'status' => 'completed',
                        'amount_before' => $before,
                        'amount_after' => $after,
                        'payload' => $payload,
                    ]
                );

                $createdLog = TransactionLog::create([
                    'user_id' => $nairaCard->user_id,
                    'wallet_id' => $wallet->id,
                    'type' => 'debit',
                    'category' => 'naira_card_purchase',
                    'service_type' => 'virtual_card',
                    'amount' => $merchantAmount,
                    'charges' => $fee,
                    'amount_before' => $before,
                    'amount_after' => $after,
                    'transaction_reference' => 'NCARD-' . $transactionId,
                    'status' => 'successful',
                    'provider' => 'strowallet',
                    'channel' => 'webhook',
                    'currency' => $currency,
                    'description' => 'Naira card purchase: ' . ($payload['merchant']['name'] ?? $cardId),
                    'payload' => $payload,
                ]);
            }
        });

        // Post-commit SafeHaven revenue sweep to safehaven_revenue_account (only when SafeHaven isolated mode is active)
        if (
            $createdLog &&
            $currency === 'NGN' &&
            bccomp($totalAmount, '0.00', 2) > 0 &&
            strtolower(trim((string) Settings::get('preferred_provider', ''))) === 'safehaven' &&
            !filter_var(Settings::get('should_sweep', false), FILTER_VALIDATE_BOOLEAN)
        ) {
            try {
                $user = User::find($nairaCard->user_id);
                if ($user) {
                    app(SafeHavenRevenueSweepService::class)->executeTransfer(
                        fee: $totalAmount,
                        data: [
                            'service_type' => 'virtual_card',
                            'narration' => "Naira Card Purchase Sweep - {$transactionId}",
                            'reference_prefix' => 'VCSWP',
                        ],
                        user: $user,
                        transaction: $createdLog
                    );
                }
            } catch (Throwable $e) {
                VirtualLogger::error('[NAIRA-CARD-WEBHOOK] Post-commit SafeHaven sweep failed', [
                    'transaction_id' => $createdLog->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return ['success' => true];
    }

    public function handleTransactionRefund(array $payload): array
    {
        $refundTransactionId = $payload['transaction.refund'] ?? null;
        $cardId = $payload['card_Id'] ?? null;
        $merchantAmount = bcadd((string) ($payload['merchantAmount'] ?? '0'), '0', 2);
        $fee = bcadd((string) ($payload['fee'] ?? '0'), '0', 2);
        $totalAmount = bcadd($merchantAmount, $fee, 2);
        $currency = strtoupper((string) ($payload['currency'] ?? 'NGN'));

        if (!$refundTransactionId || !$cardId) {
            return ['success' => false, 'message' => 'Invalid data'];
        }

        $nairaCard = NairaCard::where('card_id', $cardId)->first();
        if (!$nairaCard) {
            return ['success' => false, 'message' => 'Card not found'];
        }

        $refundLog = null;

        DB::transaction(function () use ($nairaCard, $refundTransactionId, $totalAmount, $merchantAmount, $fee, $currency, $payload, $cardId, &$refundLog) {
            // Idempotency guard: prevent duplicate refund credits
            $existing = CardTransaction::where('transaction_id', $refundTransactionId)->lockForUpdate()->first();
            if ($existing) {
                return;
            }

            $wallet = Wallet::where('user_id', $nairaCard->user_id)->lockForUpdate()->first();

            if ($wallet && bccomp($totalAmount, '0.00', 2) > 0) {
                $before = bcadd((string) $wallet->amount, '0', 2);
                $after = bcadd($before, $totalAmount, 2);
                $wallet->amount = $after;
                $wallet->save();

                CardTransaction::create([
                    'user_id' => $nairaCard->user_id,
                    'card_id' => $cardId,
                    'transaction_id' => $refundTransactionId,
                    'amount' => $merchantAmount,
                    'fee' => $fee,
                    'total_amount' => $totalAmount,
                    'currency' => $currency,
                    'merchant_name' => $payload['merchant']['name'] ?? null,
                    'merchant_id' => $payload['merchant']['merchantId'] ?? null,
                    'channel' => $payload['channel'] ?? null,
                    'type' => 'refund',
                    'status' => 'completed',
                    'amount_before' => $before,
                    'amount_after' => $after,
                    'payload' => $payload,
                ]);

                $refundLog = TransactionLog::create([
                    'user_id' => $nairaCard->user_id,
                    'wallet_id' => $wallet->id,
                    'type' => 'credit',
                    'category' => 'naira_card_refund',
                    'service_type' => 'virtual_card_refund',
                    'amount' => $totalAmount,
                    'charges' => '0.00',
                    'amount_before' => $before,
                    'amount_after' => $after,
                    'transaction_reference' => 'NCREF-' . $refundTransactionId,
                    'status' => 'successful',
                    'provider' => 'strowallet',
                    'channel' => 'webhook',
                    'currency' => $currency,
                    'fee_sweep_status' => 'skipped_no_fee',
                    'description' => 'Naira card refund: ' . ($payload['merchant']['name'] ?? $cardId),
                    'payload' => $payload,
                ]);
            }
        });

        // Post-commit SafeHaven disbursement from safehaven_revenue_account -> User VA
        if (
            $refundLog &&
            $currency === 'NGN' &&
            bccomp($totalAmount, '0.00', 2) > 0 &&
            strtolower(trim((string) Settings::get('preferred_provider', ''))) === 'safehaven' &&
            !filter_var(Settings::get('should_sweep', false), FILTER_VALIDATE_BOOLEAN)
        ) {
            try {
                $user = User::find($nairaCard->user_id);
                if ($user) {
                    UserNgnDisbursementRequested::dispatch(
                        $user,
                        $refundLog,
                        $totalAmount,
                        'refund',
                        "Naira Card Refund - {$refundTransactionId}"
                    );
                }
            } catch (Throwable $e) {
                VirtualLogger::error('[NAIRA-CARD-WEBHOOK] Post-commit SafeHaven refund disbursement failed', [
                    'transaction_id' => $refundLog->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return ['success' => true];
    }
}
