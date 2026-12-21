<?php

namespace App\Services;

use App\Events\PushNotificationEvent;
use App\Helpers\BillLogger;
use App\Helpers\Utility;
use App\Models\TransactionLog;
use App\Notifications\VtPassTransactionFailed;
use App\Notifications\VtPassTransactionSuccessful;
use Illuminate\Support\Facades\DB;

class VTpassWebhookService
{
    private const TERMINAL_STATUSES = ['successful', 'success', 'failed', 'refunded'];

    protected $tracker;

    public function __construct(ActivityTracker $tracker)
    {
        $this->tracker = $tracker;
    }

    public function handleTransactionUpdate(array $data)
    {
        $txPayload    = $data['content']['transactions'] ?? [];
        $vtpassTxId   = $txPayload['transactionId'] ?? null;
        $requestId    = $data['requestId'] ?? $vtpassTxId;
        $responseCode = (string) ($data['code'] ?? '');
        $transactionData = $data;

        if (!$requestId && !$vtpassTxId) {
            BillLogger::log('VTpass webhook missing transaction identifiers', ['data' => $data]);
            return null;
        }

        $afterCommit = null;

        try {
            $outcome = DB::transaction(function () use ($vtpassTxId, $requestId, $responseCode, $data, $transactionData, &$afterCommit) {
                # Lock matching transaction row inside DB transaction (prevents race with ProcessPendingBillTransaction)
                $transaction = TransactionLog::query()
                    ->where(function ($q) use ($vtpassTxId, $requestId) {
                        if ($vtpassTxId) {
                            $q->where('vtpass_transaction_id', $vtpassTxId);
                        }
                        if ($requestId) {
                            $q->orWhere('transaction_reference', $requestId);
                        }
                    })
                    ->lockForUpdate()
                    ->first();

                if (!$transaction) {
                    BillLogger::log('Transaction not found for VTpass webhook', [
                        'requestId'    => $requestId,
                        'vtpassTxId'   => $vtpassTxId,
                    ]);
                    return null;
                }

                # Idempotency guard inside the lock (allows 040 reversal on a previously successful tx,
                # but blocks duplicate terminal webhooks even if settled earlier by ProcessPendingBillTransaction)
                if (
                    in_array($transaction->status, ['failed', 'refunded'], true) ||
                    ($responseCode !== '040' && in_array($transaction->status, ['successful', 'success'], true) && !empty($transaction->vtpass_webhook_data))
                ) {
                    BillLogger::log('VTpass webhook already processed', [
                        'transaction_id' => $transaction->id,
                        'status'         => $transaction->status,
                        'code'           => $responseCode,
                    ]);
                    return ['success' => true, 'message' => 'Already processed'];
                }

                switch ($responseCode) {
                    case '000':
                        if (in_array($transaction->status, ['failed', 'refunded'], true)) {
                            BillLogger::warning('VTpass 000 webhook received for already failed/refunded transaction', [
                                'transaction_id' => $transaction->id,
                            ]);
                            return ['success' => true, 'message' => 'Ignored conflicting success webhook'];
                        }
                        $afterCommit = $this->handleSuccessfulTransaction($transaction, $data, $transactionData);
                        break;

                    case '040':
                        $afterCommit = $this->handleReversedTransaction($transaction, $data, $transactionData);
                        break;

                    case '016':
                        $afterCommit = $this->handleFailedTransaction($transaction, $data, $transactionData);
                        break;

                    default:
                        $this->handleOtherStatusUpdate($transaction, $data, $transactionData);
                        break;
                }

                return ['success' => true, 'message' => 'Processed'];
            });

            # Execute post-commit SafeHaven sweep/reversal & notifications outside DB lock
            if (is_callable($afterCommit)) {
                $afterCommit();
            }

            return $outcome;
        } catch (\Throwable $e) {
            BillLogger::error('VTpass webhook transaction update failed', [
                'requestId' => $requestId,
                'error'     => $e->getMessage(),
            ]);
            throw $e;
        }
    }

    private function handleSuccessfulTransaction(TransactionLog $transaction, array $data, array $transactionData): callable
    {
        $wasAlreadySuccessful = in_array($transaction->status, ['successful', 'success'], true);

        $transaction->update([
            'status'                => 'successful',
            'vtpass_transaction_id' => $transactionData['content']['transactions']['transactionId'] ?? $transaction->vtpass_transaction_id,
            'description'           => "Payment for: " . ($transactionData['content']['transactions']['product_name'] ?? 'Unknown'),
            'vtpass_webhook_data'   => $data,
        ]);

        BillLogger::log('VTpass webhook marked transaction successful', [
            'transaction_id' => $transaction->id,
            'vtpass_tx_id'   => $transaction->vtpass_transaction_id,
        ]);

        $freshTx = $transaction->fresh();
        $totalSweep = bcadd((string) $freshTx->amount, (string) ($freshTx->charges ?? '0'), 2);

        return function () use ($freshTx, $totalSweep, $data, $transactionData, $wasAlreadySuccessful) {
            # Settle to SafeHaven revenue account (strictly checks should_sweep & preferred_provider === 'safehaven')
            VtPassService::settleVtPassToSafeHaven($freshTx, $totalSweep);

            if ($wasAlreadySuccessful) {
                return;
            }

            $this->trackBillPaymentEvent(
                'bill_payment_completed_and_verified',
                $freshTx,
                $transactionData,
                [
                    'product_name'          => $transactionData['content']['transactions']['product_name'] ?? 'Unknown',
                    'service_type'          => $freshTx->service_type,
                    'provider'              => 'vtpass',
                    'webhook_response_code' => $data['code'] ?? null,
                ]
            );

            $user = $freshTx->user;
            $this->sendSafePushNotification(
                $user,
                'Transaction Notification',
                "Payment for: " . ($transactionData['content']['transactions']['product_name'] ?? '_') . " was successful."
            );

            if ($user) {
                $user->notify(new VtPassTransactionSuccessful($transactionData, 'success'));
            }
        };
    }

    private function handleReversedTransaction(TransactionLog $transaction, array $data, array $transactionData): ?callable
    {
        return $this->processWebhookRefund($transaction, $data, $transactionData, allowReversalOfSuccessful: true);
    }

    private function handleFailedTransaction(TransactionLog $transaction, array $data, array $transactionData): ?callable
    {
        return $this->processWebhookRefund($transaction, $data, $transactionData, allowReversalOfSuccessful: false);
    }

    private function processWebhookRefund(
        TransactionLog $transaction,
        array $data,
        array $transactionData,
        bool $allowReversalOfSuccessful = false
    ): ?callable {
        $blockedStatuses = $allowReversalOfSuccessful
            ? ['failed', 'refunded']
            : self::TERMINAL_STATUSES;

        # Guard against double-refunding (and prevent a late 016 failed webhook from refunding an already successful bill)
        if (in_array($transaction->status, $blockedStatuses, true)) {
            BillLogger::log('VTpass webhook refund skipped: terminal status guard', [
                'transaction_id' => $transaction->id,
                'status'         => $transaction->status,
                'code'           => $data['code'] ?? null,
            ]);
            return null;
        }

        $wasSwept = ($transaction->fee_sweep_status === 'completed');
        $hasUncertainSweep = in_array($transaction->fee_sweep_status, ['processing', 'needs_review'], true)
            && !empty($transaction->fee_sweep_reference);

        # Always refund OUR recorded amount + charges (never trust missing root $data['amount'])
        $reversalAmount = bcadd((string) $transaction->amount, (string) ($transaction->charges ?? '0'), 2);

        $user   = $transaction->user;
        $wallet = $user?->wallet()->lockForUpdate()->first();

        if (!$user || !$wallet) {
            throw new \RuntimeException("Wallet or user missing for VTpass webhook refund TX #{$transaction->id}");
        }

        $oldBalance = bcadd((string) $wallet->amount, '0', 2);
        $newBalance = bcadd($oldBalance, $reversalAmount, 2);

        $wallet->amount = $newBalance;
        $wallet->save();

        $bankReversalStatus = $wasSwept
            ? 'pending_reversal'
            : ($hasUncertainSweep ? 'needs_manual_sweep_check' : 'not_applicable_unswept');

        $existingProviderResp = is_array($transaction->provider_response) ? $transaction->provider_response : [];
        $updates = [
            'status'              => 'failed',
            'vtpass_webhook_data' => $data,
            'provider_response'   => array_merge($existingProviderResp, [
                'refunded'              => true,
                'bank_reversal_status'  => $bankReversalStatus,
                'processed_by_webhook'  => true,
                'processed_at'          => now()->toDateTimeString(),
                'webhook_code'          => $data['code'] ?? null,
                'reversed_sweep_volume' => $wasSwept ? $reversalAmount : '0.00',
            ]),
        ];

        if ($transaction->fee_sweep_status === null) {
            $updates['fee_sweep_status'] = 'skipped_failed';
        }

        # Preserve original debit row's amount_after; the refund credit row below records the post-refund balance
        $transaction->update($updates);

        $referenceId = Utility::txRef("reverse", "system", false);

        TransactionLog::create([
            'user_id'               => $user->id,
            'wallet_id'             => $wallet->id,
            'type'                  => 'credit',
            'category'              => 'refund',
            'amount'                => $reversalAmount,
            'charges'               => '0.00',
            'transaction_reference' => $referenceId,
            'service_type'          => $transaction->service_type,
            'amount_before'         => $oldBalance,
            'amount_after'          => $newBalance,
            'status'                => 'successful',
            'provider'              => 'system',
            'channel'               => 'internal',
            'currency'              => $transaction->currency ?? 'NGN',
            'fee_sweep_status'      => 'skipped_no_fee',
            'description'           => "Refund for payment: " . ($transactionData['content']['transactions']['product_name'] ?? 'Unknown'),
            'provider_response'     => [
                'transfer_type'          => 'in_app',
                'transactionWebhookData' => $transactionData,
            ],
            'payload'               => [
                'refund_status'           => 'reversal',
                'original_transaction_id' => $transaction->id,
                'provider'                => 'vtpass',
            ],
        ]);

        BillLogger::log('VTpass webhook refunded user wallet (amount + charges)', [
            'transaction_id'      => $transaction->id,
            'amount'              => $reversalAmount,
            'was_swept'           => $wasSwept,
            'has_uncertain_sweep' => $hasUncertainSweep,
        ]);

        $freshTx = $transaction->fresh();

        return function () use ($freshTx, $reversalAmount, $wasSwept, $hasUncertainSweep, $data, $transactionData) {
            if ($hasUncertainSweep) {
                BillLogger::error('[VTPASS-FAILED-UNCERTAIN-SWEEP] Webhook-failed bill has an in-flight/review sweep; manual check required.', [
                    'transaction_id'      => $freshTx->id,
                    'reference'           => $freshTx->transaction_reference,
                    'fee_sweep_status'    => $freshTx->fee_sweep_status,
                    'fee_sweep_reference' => $freshTx->fee_sweep_reference,
                    'refund_amount'       => $reversalAmount,
                ]);
            }

            # Reverse SafeHaven sweep ONLY if the original transaction was actually swept in
            if ($wasSwept) {
                $bankReversalSuccess = app(SafeHavenVtPassReversalService::class)->reverseSweep($freshTx, $reversalAmount);
                $resp = is_array($freshTx->provider_response) ? $freshTx->provider_response : [];
                $resp['bank_reversal_status'] = $bankReversalSuccess
                    ? 'completed'
                    : 'failed_manual_intervention_required';
                $freshTx->update(['provider_response' => $resp]);
            }

            $this->trackBillPaymentEvent(
                'bill_payment_reversed',
                $freshTx,
                $transactionData,
                [
                    'product_name'          => $transactionData['content']['transactions']['product_name'] ?? 'Unknown',
                    'service_type'          => $freshTx->service_type,
                    'provider'              => 'vtpass',
                    'reversal_amount'       => $reversalAmount,
                    'webhook_response_code' => $data['code'] ?? null,
                    'reversal_reason'       => $data['response_description'] ?? 'Unknown',
                ]
            );

            $user = $freshTx->user;
            $this->sendSafePushNotification(
                $user,
                'Transaction Notification',
                "Payment for " . ($transactionData['content']['transactions']['product_name'] ?? '_') . " has been reversed and refunded."
            );

            if ($user) {
                $user->notify(new VtPassTransactionFailed($transactionData, 'failed'));
            }
        };
    }


    private function handleOtherStatusUpdate($transaction, $data, $transactionData): void
    {
        if (in_array($transaction->status, self::TERMINAL_STATUSES, true)) {
            BillLogger::log('VTpass other-status webhook ignored: transaction already in terminal state', [
                'transaction_id' => $transaction->id,
                'status'         => $transaction->status,
                'code'           => $data['code'] ?? null,
            ]);
            return;
        }

        $oldStatus = $transaction->status;
        $status = $transactionData['content']['transactions']['status'] ?? $transactionData['status'] ?? 'processing';

        $transaction->update([
            'status'                => $status,
            'vtpass_transaction_id' => $transactionData['content']['transactions']['transactionId'] ?? $transaction->vtpass_transaction_id,
            'vtpass_webhook_data'   => $data,
        ]);

        BillLogger::log('Transaction status updated', [
            'reference' => $transaction->transaction_reference,
            'status'    => $status,
            'code'      => $data['code'] ?? null,
        ]);

        $this->trackBillPaymentEvent(
            'bill_payment_status_updated',
            $transaction,
            $transactionData,
            [
                'product_name'          => $transactionData['content']['transactions']['product_name'] ?? 'Unknown',
                'service_type'          => $transaction->service_type,
                'provider'              => 'vtpass',
                'old_status'            => $oldStatus,
                'new_status'            => $status,
                'webhook_response_code' => $data['code'] ?? null,
                'response_description'  => $data['response_description'] ?? null,
            ]
        );
    }

    private function creditUserWallet($user, $amount, $transaction): void
    {
        $wallet = $transaction->wallet;
        $wallet->increment('amount', $amount);

        BillLogger::log('User wallet credited', [
            'user_id' => $user->id,
            'amount' => $amount,
            'transaction_id' => $transaction->id
        ]);
    }

    private function isAlreadyProcessed(string $vtpass_transaction_id): bool
    {
        return TransactionLog::where('vtpass_transaction_id', $vtpass_transaction_id)
            ->whereNotNull('vtpass_webhook_data')
            ->exists();
    }

    private function sendSafePushNotification($user, string $title, string $message): void
    {
        try {
            event(new PushNotificationEvent($user, $title, $message));
        } catch (\Throwable $e) {
            BillLogger::error("Push notification event failed", [
                'user_id' => $user->id ?? null,
                'error' => $e->getMessage(),
            ]);
        }
    }


    /**
     * Track bill payment events with predefined templates
     */
    private function trackBillPaymentEvent(
        string $eventType,
        TransactionLog $transaction,
        array $transactionData,
        array $customData = []
    ): void {
        try {
            $eventTemplates = [
                'bill_payment_completed_and_verified' => [
                    'description' => "verified bill payment of ₦{amount} for {product} has been successfully verified and completed",
                ],
                'bill_payment_reversed' => [
                    'description' => "bill payment of ₦{amount} for {product} was reversed and refunded successfully",
                ],
                'bill_payment_status_updated' => [
                    'description' => "bill payment of ₦{amount} for {product} status updated from {old_status} to {new_status}",
                ],
            ];

            if (!isset($eventTemplates[$eventType])) {
                BillLogger::error('Unknown event type for tracking', ['event_type' => $eventType]);
                return;
            }

            $template = $eventTemplates[$eventType];

            // Replace placeholders in description
            $description = str_replace(
                ['{amount}', '{product}', '{old_status}', '{new_status}'],
                [
                    number_format($transaction->amount),
                    $customData['product_name'] ?? 'Unknown Service',
                    $customData['old_status'] ?? '',
                    $customData['new_status'] ?? ''
                ],
                $template['description']
            );

            // Base tracking data
            $baseTrackingData = [
                'user_id' => $transaction->user_id,
                'transaction_id' => $transaction->id,
                'amount' => $transaction->amount,
                'service_type' => $transaction->service_type,
                'provider' => 'vtpass',
                'reference' => $transaction->transaction_reference,
                'status' => $transaction->status,
                'vtpass_transaction_id' => $transaction->vtpass_transaction_id,
                'ip' => request()->ip(),
                'processed_at' => now()->toISOString(),
            ];

            // Merge custom data
            $trackingData = array_merge($baseTrackingData, $customData);

            $this->tracker->track($eventType, $description, $trackingData);

        } catch (\Exception $e) {
            BillLogger::error('Tracking failed in VTpass webhook', [
                'error' => $e->getMessage(),
                'transaction_id' => $transaction->id,
                'event_type' => $eventType,
            ]);
        }
    }



}
