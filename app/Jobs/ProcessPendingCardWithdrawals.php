<?php

// app/Jobs/ProcessPendingCardWithdrawals.php
namespace App\Jobs;

use App\Helpers\VirtualLogger;
use App\Models\TransactionLog;
use App\Models\UsdtWallet;
use App\Models\User;
use App\Notifications\VirtualCardWithdrawalFailedNotification;
use App\Notifications\VirtualCardWithdrawalSuccessfulNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ProcessPendingCardWithdrawals implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function handle()
    {

        // Get pending card withdrawals from last 24 hours, limited to 2 per run
        $pendingWithdrawals = TransactionLog::where('category', 'virtual_card_withdrawal')
            ->where('status', 'pending')
            ->where('created_at', '>', now()->subHours(24))
            ->orderBy('created_at', 'asc')
            ->limit(2)
            ->get();

        if ($pendingWithdrawals->isEmpty()) {
         //   VirtualLogger::log("No pending card withdrawals found.");
            return;
        }

        foreach ($pendingWithdrawals as $transaction) {
            VirtualLogger::log("Processing pending withdrawal: ", [
                'transaction_id' => $transaction->id,
                'reference' => $transaction->transaction_reference,
            ]);

            $this->checkAndUpdateWithdrawal($transaction);
        }

       // VirtualLogger::log("JOB FINISHED: Processed " . $pendingWithdrawals->count() . " withdrawals.");
    }

    public function checkAndUpdateWithdrawal(TransactionLog $transaction): void
    {
        try {
            $strowalletService = app(\App\Services\StrollWalletService::class);
            $statusResponse = $strowalletService->checkWithdrawalStatus($transaction->transaction_reference);

            VirtualLogger::log("Status check response:", [
                'transaction_id' => $transaction->id,
                'reference' => $transaction->transaction_reference,
                'response' => $statusResponse,
            ]);

            // Check if the API call was successful
            if (empty($statusResponse['success']) || $statusResponse['success'] !== true) {
                VirtualLogger::log("Status check failed or returned false:", [
                    'transaction_id' => $transaction->id,
                    'response' => $statusResponse,
                ]);
                return;
            }

            // Extract status data - it's directly in 'data', not nested
            $statusData = $statusResponse['data'] ?? [];
            $status = strtolower($statusData['status'] ?? 'pending');

            VirtualLogger::log("Withdrawal status extracted:", [
                'transaction_id' => $transaction->id,
                'status' => $status,
                'amount' => $statusData['amount'] ?? null,
            ]);

            // Handle different status values
            if ($status === 'completed' || $status === 'success' || $status === 'successful') {
                $this->handleWithdrawalSuccess($transaction, $statusData);
            } elseif ($status === 'failed' || $status === 'declined') {
                $this->handleWithdrawalFailed($transaction, $statusData);
            } else {
                VirtualLogger::log("Withdrawal still pending:", [
                    'transaction_id' => $transaction->id,
                    'status' => $status,
                ]);
            }

        } catch (\Exception $e) {
            VirtualLogger::log('Error updating withdrawal status', [
                'transaction_id' => $transaction->id,
                'error' => $e->getMessage(),
                'line' => $e->getLine(),
                'file' => $e->getFile(),
            ]);
        }
    }

    protected function handleWithdrawalSuccess(TransactionLog $transaction, array $statusData): void
    {
        try {
            VirtualLogger::log('Card withdrawal successful - processing:', [
                'transaction_id' => $transaction->id,
                'reference' => $transaction->transaction_reference,
                'status_data' => $statusData,
            ]);

            $afterCommit = null;
            $processed = false;

            DB::transaction(function () use ($transaction, $statusData, &$afterCommit, &$processed) {
                $lockedTx = TransactionLog::whereKey($transaction->getKey())
                    ->where('status', 'pending')
                    ->lockForUpdate()
                    ->first();

                if (!$lockedTx) {
                    return;
                }

                $currency = strtoupper((string) ($lockedTx->currency ?? 'NGN'));
                $grossAmount = (string) $lockedTx->amount;
                $fee = (string) ($lockedTx->charges ?? '0');

                if ($currency === 'NGN') {
                    $netAmount = bcsub(bcadd($grossAmount, '0', 2), bcadd($fee, '0', 2), 2);
                    if (bccomp($netAmount, '0.00', 2) < 0) {
                        $netAmount = '0.00';
                    }

                    $wallet = \App\Models\Wallet::where('user_id', $lockedTx->user_id)->lockForUpdate()->first();
                    if (!$wallet) {
                        throw new \RuntimeException("NGN wallet not found for transaction #{$lockedTx->id}");
                    }

                    $before = bcadd((string) $wallet->amount, '0', 2);
                    $after = bcadd($before, $netAmount, 2);
                    $wallet->amount = $after;
                    $wallet->save();
                    $walletLabel = 'NGN Wallet';

                    $preferredProvider = strtolower(trim((string) \App\Models\Settings::get('preferred_provider', '')));
                    $shouldAutoSweep = filter_var(\App\Models\Settings::get('should_sweep', false), FILTER_VALIDATE_BOOLEAN);
                    if ($preferredProvider === 'safehaven' && !$shouldAutoSweep && bccomp($netAmount, '0.00', 2) > 0) {
                        $user = $lockedTx->user;
                        if ($user) {
                            $afterCommit = fn () => \App\Events\UserNgnDisbursementRequested::dispatch(
                                $user,
                                $lockedTx,
                                $netAmount,
                                'virtual_card_withdrawal',
                                "Virtual Card NGN Withdrawal - {$lockedTx->transaction_reference}"
                            );
                        }
                    }
                } else {
                    $netAmount = bcsub(bcadd($grossAmount, '0', 8), bcadd($fee, '0', 8), 8);
                    if (bccomp($netAmount, '0', 8) < 0) {
                        $netAmount = '0';
                    }

                    $credit = UsdtWallet::credit($lockedTx->user_id, $netAmount);
                    $before = $credit['before'];
                    $after = $credit['after'];
                    $walletLabel = 'USDT Wallet';

                    if (bccomp($fee, '0', 8) > 0) {
                        $user = $lockedTx->user;
                        if ($user) {
                            $afterCommit = fn () => app(\App\Services\StrollWalletSettlementService::class)
                                ->dispatchUsdtToNgnSweep($fee, $user, $lockedTx);
                        }
                    }
                }

                $existingPayload = is_array($lockedTx->payload) ? $lockedTx->payload : [];
                $updates = [
                    'status' => 'successful',
                    'amount_before' => $before,
                    'amount_after' => $after,
                    'provider_response' => $statusData,
                    'payload' => array_merge($existingPayload, [
                        'job_processed_at' => now()->toDateTimeString(),
                        'gross_amount' => $grossAmount,
                        'charges' => $fee,
                        'net_credited' => $netAmount,
                        'credited_wallet' => $walletLabel,
                        'api_status' => $statusData['status'] ?? null,
                        'api_amount' => $statusData['amount'] ?? null,
                        'api_date' => $statusData['Date'] ?? null,
                        'api_remark' => $statusData['remark'] ?? null,
                    ]),
                ];

                if ($currency === 'NGN') {
                    $updates['fee_sweep_status'] = 'skipped_no_fee';
                }

                $lockedTx->update($updates);
                $processed = true;

                VirtualLogger::log('Card withdrawal completed', [
                    'transaction_id' => $lockedTx->id,
                    'reference' => $lockedTx->transaction_reference,
                    'wallet_type' => $walletLabel,
                    'net_amount' => $netAmount,
                ]);
            });

            if (!$processed) {
                return;
            }

            if ($afterCommit) {
                try {
                    $afterCommit();
                } catch (\Throwable $e) {
                    VirtualLogger::error('Post-commit card withdrawal settlement failed', [
                        'transaction_id' => $transaction->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            // Notify user
            $this->notifyUser($transaction->fresh(), $statusData);

        } catch (\Exception $e) {
            VirtualLogger::log('Error processing withdrawal success:', [
                'transaction_id' => $transaction->id,
                'error' => $e->getMessage(),
                'line' => $e->getLine(),
                'file' => $e->getFile(),
                'trace' => $e->getTraceAsString(),
            ]);
        }
    }

    protected function handleWithdrawalFailed(TransactionLog $transaction, array $statusData): void
    {
        try {
            VirtualLogger::log('Card withdrawal failed - processing:', [
                'transaction_id' => $transaction->id,
                'reference' => $transaction->transaction_reference,
                'status_data' => $statusData,
            ]);

            DB::transaction(function () use ($transaction, $statusData) {
                $transaction->update([
                    'status' => 'failed',
                    'provider_response' => json_encode($statusData),
                    'metadata' => json_encode([
                        'failed_at' => now(),
                        'failure_reason' => $statusData['remark'] ?? $statusData['message'] ?? 'Unknown error',
                        'api_status' => $statusData['status'] ?? null,
                        'api_date' => $statusData['Date'] ?? null,
                    ]),
                ]);
            });

            VirtualLogger::log('Card withdrawal marked as failed', [
                'transaction_id' => $transaction->id,
                'reference' => $transaction->transaction_reference,
                'reason' => $statusData['remark'] ?? $statusData['message'] ?? 'Unknown',
            ]);

            // Notify user about failure
            $this->notifyUserOfFailure($transaction, $statusData);

        } catch (\Exception $e) {
            VirtualLogger::log('Error handling withdrawal failure', [
                'transaction_id' => $transaction->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    protected function notifyUser(TransactionLog $transaction, array $statusData): void
    {
        try {
            $user = User::find($transaction->user_id);

            if (!$user) {
                VirtualLogger::log('User not found for notification:', [
                    'user_id' => $transaction->user_id,
                    'transaction_id' => $transaction->id,
                ]);
                return;
            }

            $metadata = json_decode($transaction->metadata, true) ?? [];
            $netAmount = $metadata['net_credited'] ?? 0;
            $fee = $transaction->charges ?? 0;

            $user->notify(new VirtualCardWithdrawalSuccessfulNotification([
                'amount' => $transaction->amount,
                'amount_usd' => $netAmount,
                'fee' => $fee,
                'reference' => $transaction->transaction_reference,
                'new_balance' => $transaction->amount_after,
                'wallet_type' => 'USDT',
                'remark' => $statusData['remark'] ?? null,
            ]));

            VirtualLogger::log('User notified of successful withdrawal:', [
                'user_id' => $user->id,
                'transaction_id' => $transaction->id,
            ]);

        } catch (\Exception $e) {
            VirtualLogger::log('Notification failed:', [
                'user_id' => $transaction->user_id ?? null,
                'transaction_id' => $transaction->id,
                'error' => $e->getMessage()
            ]);
        }
    }

    protected function notifyUserOfFailure(TransactionLog $transaction, array $statusData): void
    {
        try {
            $user = User::find($transaction->user_id);

            if (!$user) {
                return;
            }

            $user->notify(new VirtualCardWithdrawalFailedNotification([
                'amount' => $transaction->amount,
                'reference' => $transaction->transaction_reference,
                'reason' => $statusData['remark'] ?? $statusData['message'] ?? 'Withdrawal failed',
            ]));

            VirtualLogger::log('User notified of failed withdrawal:', [
                'user_id' => $user->id,
                'transaction_id' => $transaction->id,
            ]);

        } catch (\Exception $e) {
            VirtualLogger::log('Failed to send withdrawal failure notification', [
                'transaction_id' => $transaction->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
