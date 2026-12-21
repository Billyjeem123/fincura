<?php
namespace App\Jobs;

use App\Models\TransactionLog;
use App\Models\User;
use App\Notifications\BettingPaymentFailed;
use App\Notifications\BettingPaymenSucessful;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use App\Helpers\RedbillerLogger;
use Exception;

class ProcessPendingBettingTransaction implements  ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $timeout = 300;
    public $tries = 3;

    public function handle()
    {

        // Get pending betting transactions from last 24 hours
        $pendingTransactions = TransactionLog::where('category', 'betting_fund')
            ->whereIn('status', ['pending', 'processing'])
            ->where('created_at', '>', now()->subHours(24))
            ->orderBy('created_at', 'asc')
            ->limit(10)
            ->get();

        if ($pendingTransactions->isEmpty()) {
       //     RedbillerLogger::log("No pending betting transactions found.");
            return;
        }

        RedbillerLogger::log("Found {$pendingTransactions->count()} pending transactions to process");

        foreach ($pendingTransactions as $transaction) {
            RedbillerLogger::log("Processing pending betting transaction:", [
                'transaction_id' => $transaction->id,
                'reference' => $transaction->transaction_reference,
                'status' => $transaction->status,
            ]);

            $this->verifyAndUpdateTransaction($transaction);
        }

      //  RedbillerLogger::log("JOB FINISHED: Processed " . $pendingTransactions->count() . " betting transactions.");
    }

    private function verifyAndUpdateTransaction(TransactionLog $transaction): void
    {
        try {
            $transaction->update(['updated_at' => now()]);

            // Call Redbiller Verification API
            $response = Http::timeout(30)
                ->withHeaders([
                    'Private-Key' => config('services.redbiller.private_key'),
                    'Content-Type' => 'application/json',
                ])
                ->post('https://api.redbiller.com/1.4/bills/betting/account/payment/status', [
                    'reference' => $transaction->transaction_reference
                ]);

            RedbillerLogger::log("Redbiller API response:", [
                'transaction_id' => $transaction->id,
                'status_code' => $response->status(),
                'body' => $response->json(),
            ]);

            if (!$response->successful()) {
                RedbillerLogger::log("API call failed, will retry later", [
                    'transaction_id' => $transaction->id,
                    'status_code' => $response->status()
                ]);
                return;
            }

            $responseData = $response->json();

            // Check if API call was successful
            if (!isset($responseData['response']) ||
                $responseData['response'] != 200 ||
                !isset($responseData['status']) ||
                $responseData['status'] !== 'true') {

                RedbillerLogger::log("Invalid API response", [
                    'transaction_id' => $transaction->id,
                    'response' => $responseData
                ]);
                return;
            }

            // Extract status from meta
            $metaStatus = $responseData['meta']['status'] ?? 'Unknown';
            $reportStatus = $responseData['details']['report']['status'] ?? null;
            $reportMessage = $responseData['details']['report']['message'] ?? null;

            RedbillerLogger::log("Transaction status extracted:", [
                'transaction_id' => $transaction->id,
                'meta_status' => $metaStatus,
                'report_status' => $reportStatus,
                'report_message' => $reportMessage,
            ]);

            // Check if transaction failed
            if (in_array(strtolower($metaStatus), ['failed', 'declined', 'rejected', 'cancelled'])) {
                $this->handleFailedTransaction($transaction, $responseData);
                return;
            }

            // Map meta status to our transaction status
            $newTransactionStatus = $this->mapMetaStatusToTransactionStatus($metaStatus, $reportStatus);

            // If still processing, update and wait for next cron run
            if ($newTransactionStatus === 'processing') {
                $transaction->update([
                    'status' => 'processing',
                    'provider_response' => json_encode($responseData),
                ]);

                RedbillerLogger::log("Transaction still processing, will check again later", [
                    'transaction_id' => $transaction->id,
                    'meta_status' => $metaStatus,
                    'report_status' => $reportStatus,
                ]);
                return;
            }

            $this->updateTransactionStatus($transaction, $newTransactionStatus, $responseData);

            // Send notification if successful
            if ($newTransactionStatus === 'successful') {
                $freshTx = $transaction->fresh();
                $freshTx?->user?->notify(new BettingPaymenSucessful($freshTx));

                RedbillerLogger::log('Betting transaction completed successfully', [
                    'transaction_id' => $transaction->id,
                    'reference' => $transaction->transaction_reference,
                    'user_id' => $transaction->user_id
                ]);
            }

        } catch (Exception $e) {
            RedbillerLogger::log('Error processing betting transaction', [
                'transaction_id' => $transaction->id,
                'reference' => $transaction->transaction_reference,
                'error' => $e->getMessage(),
                'line' => $e->getLine(),
                'file' => $e->getFile(),
            ]);
        }
    }

    private function handleFailedTransaction(TransactionLog $transaction, array $responseData): void
    {
        $afterCommit = null;
        $didRefund = false;

        try {
            DB::transaction(function () use ($transaction, $responseData, &$afterCommit, &$didRefund) {
                $lockedTx = TransactionLog::whereKey($transaction->getKey())->lockForUpdate()->first();
                if (!$lockedTx || in_array($lockedTx->status, ['successful', 'success', 'completed', 'failed', 'refunded'], true)) {
                    return;
                }

                $wasSwept = ($lockedTx->fee_sweep_status === 'completed');
                $totalAmount = bcadd((string) $lockedTx->amount, (string) ($lockedTx->charges ?? '0'), 2);

                RedbillerLogger::log('Betting transaction failed - processing refund:', [
                    'transaction_id' => $lockedTx->id,
                    'reference' => $lockedTx->transaction_reference,
                    'meta_status' => $responseData['meta']['status'] ?? null,
                ]);

                // Refund the user (full amount + charges under wallet lock)
                $this->refundFailedTransaction($lockedTx);

                $updates = [
                    'status' => 'failed',
                    'provider_response' => $responseData,
                ];
                if ($lockedTx->fee_sweep_status === null) {
                    $updates['fee_sweep_status'] = 'skipped_failed';
                }
                $lockedTx->update($updates);
                $didRefund = true;

                if ($wasSwept) {
                    $freshTx = $lockedTx->fresh();
                    $afterCommit = fn () => app(\App\Services\SafeHavenVtPassReversalService::class)
                        ->reverseSweep($freshTx, $totalAmount);
                }
            });

            if (!$didRefund) {
                return;
            }

            if (is_callable($afterCommit)) {
                try {
                    $afterCommit();
                } catch (\Throwable $e) {
                    RedbillerLogger::error('Post-commit betting reversal failed', [
                        'transaction_id' => $transaction->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            // Notify user
            $transaction->fresh()?->user?->notify(new BettingPaymentFailed($transaction));

            RedbillerLogger::log('Betting transaction marked as failed and refunded', [
                'transaction_id' => $transaction->id,
                'reference' => $transaction->transaction_reference,
            ]);

        } catch (Exception $e) {
            RedbillerLogger::log('Error handling failed transaction', [
                'transaction_id' => $transaction->id,
                'error' => $e->getMessage(),
            ]);
            throw $e;
        }
    }

    private function updateTransactionStatus(TransactionLog $transaction, string $newStatus, array $responseData): void
    {
        $afterCommit = null;

        try {
            DB::transaction(function () use ($transaction, $newStatus, $responseData, &$afterCommit) {
                $lockedTx = TransactionLog::whereKey($transaction->getKey())->lockForUpdate()->first();
                if (!$lockedTx || in_array($lockedTx->status, ['successful', 'success', 'completed', 'failed', 'refunded'], true)) {
                    return;
                }

                $oldStatus = $lockedTx->status;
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

                RedbillerLogger::log('Transaction status updated', [
                    'transaction_id' => $lockedTx->id,
                    'old_status' => $oldStatus,
                    'new_status' => $newStatus,
                    'meta_status' => $responseData['meta']['status'] ?? null,
                ]);
            });

            if (is_callable($afterCommit)) {
                try {
                    $afterCommit();
                } catch (\Throwable $e) {
                    RedbillerLogger::error('Post-commit betting job settlement failed', [
                        'transaction_id' => $transaction->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

        } catch (Exception $e) {
            RedbillerLogger::log('Error updating transaction status', [
                'transaction_id' => $transaction->id,
                'error' => $e->getMessage(),
            ]);
            throw $e;
        }
    }

    private function refundFailedTransaction(TransactionLog $transaction): void
    {
        try {
            $user = $transaction->user;
            $wallet = $user?->wallet()->lockForUpdate()->first();

            if (!$wallet) {
                RedbillerLogger::log('Wallet not found for refund', [
                    'transaction_id' => $transaction->id,
                    'user_id' => $user?->id,
                ]);
                return;
            }

            $refundTotal = bcadd((string) $transaction->amount, (string) ($transaction->charges ?? '0'), 2);
            $beforeBalance = bcadd((string) $wallet->amount, '0', 2);
            $afterBalance = bcadd($beforeBalance, $refundTotal, 2);
            $wallet->amount = $afterBalance;
            $wallet->save();

            RedbillerLogger::log('Transaction refunded due to failure (amount + charges)', [
                'transaction_id' => $transaction->id,
                'user_id' => $user->id,
                'amount_refunded' => $refundTotal,
                'wallet_before' => $beforeBalance,
                'wallet_after' => $afterBalance,
            ]);

        } catch (Exception $e) {
            RedbillerLogger::log('Failed to refund transaction', [
                'transaction_id' => $transaction->id,
                'error' => $e->getMessage(),
            ]);
            throw $e;
        }
    }

    /**
     * Map Redbiller status to our transaction status
     * Uses both meta.status and details.report.status
     */
    private function mapMetaStatusToTransactionStatus(string $metaStatus, ?string $reportStatus = null): string
    {
        $metaStatusLower = strtolower($metaStatus);
        $reportStatusLower = $reportStatus ? strtolower($reportStatus) : null;

        // Check meta status first
        switch ($metaStatusLower) {
            case 'approved':
            case 'successful':
            case 'completed':
                // If meta says approved but report says processing, keep as processing
                if ($reportStatusLower === 'processing') {
                    return 'processing';
                }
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
}
