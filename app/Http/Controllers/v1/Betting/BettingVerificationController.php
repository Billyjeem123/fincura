<?php

namespace App\Http\Controllers\v1\Betting;

use App\Helpers\RedbillerLogger;
use App\Http\Controllers\Controller;
use App\Http\Requests\GlobalRequest;
use App\Models\TransactionLog;
use App\Notifications\BettingPaymenSucessful;
use App\Notifications\BettingPaymentFailed;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;


class BettingVerificationController extends Controller
{
    /**
     * Verify transaction status - called by frontend immediately after getting reference
     * POST /api/betting/verify-transaction
     */
    public function verifyTransaction($reference): \Illuminate\Http\JsonResponse
    {
        RedbillerLogger::log('Betting verification request reference', [$reference]);
        $transaction = TransactionLog::where('transaction_reference', $reference)
            ->where('category', 'betting_fund')
            ->first();

        if (!$transaction) {
            return response()->json([
                'status' => 'error',
                'message' => 'Transaction not found'
            ], 404);
        }

        // Prevent re-verifying or re-refunding already finalized transactions
        if (in_array($transaction->status, ['successful', 'success', 'completed', 'failed'], true)) {
            return response()->json([
                'status' => 'success',
                'data' => [
                    'reference' => $transaction->transaction_reference,
                    'status' => $transaction->status,
                    'amount' => $transaction->amount,
                    'message' => $this->getStatusMessage($transaction->status),
                    'should_retry' => false,
                ]
            ]);
        }


        # Perform the verification
        $verificationResult = $this->performVerification($transaction);

        return response()->json([
            'status' => 'success',
            'data' => $verificationResult
        ]);
    }

    /**
     * Perform actual verification with Redbiller
     */
    private function performVerification($transaction): array
    {
        try {
            $transaction->update(['updated_at' => now()]);
            $response = Http::timeout(30)
                ->withHeaders([
                    'Private-Key' => config('services.redbiller.private_key'),
                    'Content-Type' => 'application/json',
                ])
                ->post('https://api.redbiller.com/1.4/bills/betting/account/payment/status', [
                    'reference' => $transaction->transaction_reference
                ]);


            if (!$response->successful()) {
                return [
                    'reference' => $transaction->transaction_reference,
                    'status' => $transaction->status,
                    'amount' => $transaction->amount,
                    'message' => 'Verification service temporarily unavailable',
                    'should_retry' => true,
                    'retry_after' => 60, // seconds
                    'created_at' => $transaction->created_at->toISOString(),
                    'updated_at' => $transaction->updated_at->toISOString()
                ];
            }
            $responseData = $response->json();
            if (!isset($responseData['response']) || $responseData['response'] != 200 || !isset($responseData['status']) || $responseData['status'] !== 'true' || (isset($responseData['meta']['status']) && in_array(strtolower($responseData['meta']['status']), ['cancelled', 'failed']))) {
                $this->handleFailedVerification($transaction, $responseData);

                $transaction->user->notify(new BettingPaymentFailed($transaction));

                return [
                    'reference' => $transaction->transaction_reference,
                    'status' => $transaction->fresh()->status,
                    'amount' => $transaction->amount,
                    'message' => $responseData['message'] ?? 'Transaction verification failed',
                    'should_retry' => $transaction->fresh()->status !== 'failed',
                    'retry_after' => 60,
                    'created_at' => $transaction->created_at->toISOString(),
                    'updated_at' => $transaction->updated_at->toISOString(),
                ];
            }


            $metaStatus = $responseData['meta']['status'] ?? 'Unknown';
            $newTransactionStatus = $this->mapMetaStatusToTransactionStatus($metaStatus);
            $this->updateTransactionStatus($transaction, $newTransactionStatus, $responseData);
            $transaction->refresh();

            $transaction->user->notify(new BettingPaymenSucessful($transaction));

            RedbillerLogger::log('Betting verification successful', [
                'transaction_id' => $transaction->id,
                'reference' => $transaction->transaction_reference,
                'meta_status' => $metaStatus,
                'new_status' => $newTransactionStatus,
                'user_id' => $transaction->user_id
            ]);

            return [
                'reference' => $transaction->transaction_reference,
            ];

        } catch (Exception $e) {
            RedbillerLogger::log('Frontend verification exception', [
                'transaction_id' => $transaction->id,
                'reference' => $transaction->transaction_reference,
                'error' => $e->getMessage(),
                'user_id' => $transaction->user_id
            ]);

            return [
                'reference' => $transaction->transaction_reference,
                'status' => $transaction->status,
                'amount' => $transaction->amount,
                'message' => 'Verification error occurred',
                'should_retry' => true,
                'retry_after' => 60,
                'created_at' => $transaction->created_at->toISOString(),
                'updated_at' => $transaction->updated_at->toISOString()
            ];
        }
    }




    /**
     * Update transaction status and handle refunds if needed
     */
    private function updateTransactionStatus($transaction, $newStatus, $responseData): void
    {
        $afterCommit = null;

        DB::transaction(function () use ($transaction, $newStatus, $responseData, &$afterCommit) {
            $lockedTx = TransactionLog::where('id', $transaction->id)->lockForUpdate()->first();
            if (!$lockedTx || in_array($lockedTx->status, ['successful', 'success', 'completed', 'failed', 'refunded'], true)) {
                return;
            }

            $wasSwept = ($lockedTx->fee_sweep_status === 'completed');
            $totalAmount = bcadd((string) $lockedTx->amount, (string) ($lockedTx->charges ?? '0'), 2);
            $updates = [
                'status' => $newStatus,
                'provider_response' => $responseData,
            ];

            if ($newStatus === 'failed') {
                $this->refundFailedTransaction($lockedTx);
                if ($lockedTx->fee_sweep_status === null) {
                    $updates['fee_sweep_status'] = 'skipped_failed';
                }
                $lockedTx->update($updates);
                if ($wasSwept) {
                    $freshTx = $lockedTx->fresh();
                    $afterCommit = fn () => app(\App\Services\SafeHavenVtPassReversalService::class)
                        ->reverseSweep($freshTx, $totalAmount);
                }
            } else {
                $lockedTx->update($updates);
                if (in_array($newStatus, ['successful', 'success'], true)) {
                    $freshTx = $lockedTx->fresh();
                    $user = $freshTx->user;
                    if ($user) {
                        $afterCommit = fn () => \App\Jobs\ProcessSafeHavenBettingRevenueSweepJob::dispatch(
                            $totalAmount,
                            $user,
                            $freshTx
                        );
                    }
                }
            }
        });

        if (is_callable($afterCommit)) {
            try {
                $afterCommit();
            } catch (\Throwable $e) {
                RedbillerLogger::error('Post-commit betting verification settlement failed', [
                    'transaction_id' => $transaction->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * Handle failed verification attempts
     */
    private function handleFailedVerification($transaction, $responseData): void
    {
        $afterCommit = null;

        DB::transaction(function () use ($transaction, $responseData, &$afterCommit) {
            $lockedTx = TransactionLog::where('id', $transaction->id)->lockForUpdate()->first();
            if (!$lockedTx || in_array($lockedTx->status, ['successful', 'success', 'completed', 'failed', 'refunded'], true)) {
                return;
            }

            $wasSwept = ($lockedTx->fee_sweep_status === 'completed');
            $totalAmount = bcadd((string) $lockedTx->amount, (string) ($lockedTx->charges ?? '0'), 2);

            $this->refundFailedTransaction($lockedTx);

            $updates = [
                'status' => 'failed',
                'provider_response' => array_merge(is_array($responseData) ? $responseData : [], [
                    'verification_failed' => true,
                    'max_attempts_reached' => true,
                    'refunded' => true
                ]),
            ];
            if ($lockedTx->fee_sweep_status === null) {
                $updates['fee_sweep_status'] = 'skipped_failed';
            }
            $lockedTx->update($updates);

            if ($wasSwept) {
                $freshTx = $lockedTx->fresh();
                $afterCommit = fn () => app(\App\Services\SafeHavenVtPassReversalService::class)
                    ->reverseSweep($freshTx, $totalAmount);
            }
        });

        if (is_callable($afterCommit)) {
            try {
                $afterCommit();
            } catch (\Throwable $e) {
                RedbillerLogger::error('Post-commit betting verification reversal failed', [
                    'transaction_id' => $transaction->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * Refund failed transaction (full amount + charges with wallet row lock & bcmath)
     */
    private function refundFailedTransaction($transaction): void
    {
        try {
            $user = $transaction->user;
            $wallet = $user?->wallet()->lockForUpdate()->first();

            if ($wallet) {
                $refundTotal = bcadd((string) $transaction->amount, (string) ($transaction->charges ?? '0'), 2);
                $beforeBalance = bcadd((string) $wallet->amount, '0', 2);
                $afterBalance = bcadd($beforeBalance, $refundTotal, 2);
                $wallet->amount = $afterBalance;
                $wallet->save();

                RedbillerLogger::log('Transaction refunded due to failure (amount + charges)', [
                    'transaction_id' => $transaction->id,
                    'user_id' => $user->id,
                    'amount_refunded' => $refundTotal,
                    'new_wallet_balance' => $afterBalance,
                ]);
            }
        } catch (Exception $e) {
            RedbillerLogger::log('Failed to refund transaction', [
                'transaction_id' => $transaction->id,
                'error' => $e->getMessage()
            ]);
            throw $e;
        }
    }

    /**
     * Map Redbiller meta status to our transaction status
     */
    private function mapMetaStatusToTransactionStatus($metaStatus): string
    {
        switch (strtolower($metaStatus)) {
            case 'approved':
            case 'successful':
            case 'completed':
                return 'successful';

            case 'failed':
            case 'declined':
            case 'rejected':
            case 'cancelled':
            return 'failed';

            case 'pending':
            case 'processing':
            default:
                return 'processing';
        }
    }

    /**
     * Get user-friendly status message
     */
    private function getStatusMessage($status): string
    {
        switch ($status) {
            case 'completed':
                return 'Transaction completed successfully!';
            case 'failed':
                return 'Transaction failed. Amount refunded to wallet.';
            case 'processing':
                return 'Transaction is being processed...';
            case 'pending':
                return 'Transaction is pending...';
            default:
                return 'Transaction status unknown';
        }
    }

    /**
     * Get recommended retry delay based on status
     */
    private function getRetryDelay($status): int
    {
        switch ($status) {
            case 'completed':
            case 'failed':
                return 0; // No need to retry
            case 'processing':
                return 30; // Check every 30 seconds
            case 'pending':
            default:
                return 15; // Check every 15 seconds for pending
        }
    }


}
