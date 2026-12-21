<?php
declare(strict_types=1);

namespace App\Jobs;

use App\Helpers\BillLogger;
use App\Helpers\Utility;
use App\Events\PushNotificationEvent;
use App\Models\TransactionLog;
use App\Services\VtPassService;
use App\Services\NinePSBBILLService;
use App\Services\SafeHavenVtPassReversalService;
use Exception;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

final class ProcessPendingBillTransaction implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    private const TERMINAL_STATUSES = ['successful', 'success', 'failed', 'refunded'];

    public int $timeout = 300;
    public int $tries = 3;
    public int $uniqueFor = 300; // Prevent duplicate queued instances for 5 minutes

    public function uniqueId(): string
    {
        return 'vtpass_pending_bill_job';
    }

    public function handle(): void
    {
        $lock = Cache::lock('vtpass_pending_bill_job', 290);
        if (!$lock->get()) {
            return;
        }

        try {
            $provider = "vtpass";

            $pendingTransactions = TransactionLog::where('provider', $provider)
                ->whereIn('status', ['pending', 'processing'])
                ->where('created_at', '>', now()->subHours(24))
                ->orderBy('updated_at', 'asc')
                ->limit(25)
                ->get();

            if ($pendingTransactions->isEmpty()) {
                return;
            }

            BillLogger::log("Found {$pendingTransactions->count()} pending transactions to process");

            foreach ($pendingTransactions as $transaction) {
                BillLogger::log("Processing pending {$provider} transaction:", [
                    'transaction_id' => $transaction->id,
                    'reference'      => $transaction->transaction_reference,
                    'status'         => $transaction->status,
                ]);

                $this->verifyAndUpdateTransaction($transaction, $provider);
            }
        } finally {
            $lock->release();
        }
    }

    private function verifyAndUpdateTransaction(TransactionLog $transaction, string $provider): void
    {
        try {
            $transaction->touch();

            $requeryRef = $transaction->vtpass_transaction_id ?: $transaction->transaction_reference;
            [$normalizedStatus, $rawResponse, $metaFields] =
                $this->requeryAndNormalize((string) $requeryRef, $provider);

            BillLogger::log("Provider requery result", [
                'transaction_id'    => $transaction->id,
                'reference'         => $requeryRef,
                'provider'          => $provider,
                'normalized_status' => $normalizedStatus,
            ]);

            // Handle: DELIVERED / SUCCESSFUL
            if ($normalizedStatus === 'delivered') {
                $settledTx = DB::transaction(function () use ($transaction, $rawResponse, $metaFields, $normalizedStatus) {
                    $tx = TransactionLog::whereKey($transaction->getKey())->lockForUpdate()->first();
                    if (!$tx || in_array($tx->status, self::TERMINAL_STATUSES, true)) {
                        return null;
                    }

                    $tx->update([
                        'status'                => 'successful',
                        'vtpass_transaction_id' => $metaFields['transactionId'] ?? $tx->vtpass_transaction_id,
                        'provider_response'     => [
                            'provider_response' => $rawResponse,
                            'processed_by_job'  => true,
                            'processed_at'      => now()->toDateTimeString(),
                            'provider_status'   => $normalizedStatus,
                            'meta'              => $metaFields,
                        ],
                    ]);

                    return $tx->fresh();
                });

                if (!$settledTx) {
                    return;
                }

                # Post-commit SafeHaven revenue sweep (strictly checks should_sweep & preferred_provider === 'safehaven')
                $totalSweep = bcadd((string) $settledTx->amount, (string) ($settledTx->charges ?? '0'), 2);
                VtPassService::settleVtPassToSafeHaven($settledTx, $totalSweep);

                self::sendPushNotification(
                    $settledTx->user,
                    'Transaction Successful',
                    "Your payment of ₦" . number_format((float) $totalSweep, 2) . " was successful."
                );

                BillLogger::log('Transaction completed successfully', [
                    'transaction_id' => $settledTx->id,
                    'reference'      => $settledTx->transaction_reference,
                ]);

                return;
            }

            // Handle: FAILED / DECLINED / REJECTED / CANCELLED
            if (in_array($normalizedStatus, ['failed', 'declined', 'rejected', 'cancelled', 'reversed'], true)) {
                $this->handleFailedTransaction($transaction, $rawResponse, $normalizedStatus);
                return;
            }

            // Handle: PENDING / PROCESSING
            if (in_array($normalizedStatus, ['pending', 'processing'], true)) {
                $transaction->update([
                    'status'            => 'processing',
                    'provider_response' => $rawResponse,
                ]);
                return;
            }

        } catch (Throwable $e) {
            BillLogger::error('Error processing transaction in cron', [
                'transaction_id' => $transaction->id,
                'error'          => $e->getMessage(),
            ]);
        }
    }

    private function requeryAndNormalize(string $reference, string $provider): array
    {
        if ($provider === 'vtpass') {
            return $this->normalizeVtpass(VtPassService::requeryTransaction($reference));
        }

        if ($provider === '9psb') {
            return $this->normalize9psb(NinePSBBILLService::verifyTransactionStatus($reference));
        }

        return ['unknown', [], []];
    }

    private function normalizeVtpass(array $raw): array
    {
        $txData = $raw['content']['transactions'] ?? null;
        if (!$txData) {
            return ['unknown', $raw, []];
        }

        $status = strtolower(trim($txData['status'] ?? ''));
        $meta = [
            'amount'        => $txData['amount']        ?? null,
            'commission'    => $txData['commission']    ?? null,
            'total_amount'  => $txData['total_amount']  ?? null,
            'product_name'  => $txData['product_name']  ?? null,
            'transactionId' => $txData['transactionId'] ?? null,
        ];

        if ($status === '') {
            $status = 'processing';
        }

        return [$status, $raw, $meta];
    }

    private function normalize9psb(array $raw): array
    {
        $txStatus = strtolower(trim($raw['transactionStatus'] ?? 'unknown'));
        $statusMap = [
            'success'    => 'delivered',
            'failed'     => 'failed',
            'pending'    => 'pending',
            'processing' => 'processing',
        ];

        $normalized = $statusMap[$txStatus] ?? 'unknown';
        $meta = [
            'message'           => $raw['message']           ?? null,
            'transactionStatus' => $raw['transactionStatus'] ?? null,
        ];

        return [$normalized, $raw, $meta];
    }

    private function handleFailedTransaction(
        TransactionLog $transaction,
        array $providerResponse,
        string $providerStatus
    ): void {
        try {
            $txData = $providerResponse['content']['transactions'] ?? [];
            $wasSwept = false;
            $hasUncertainSweep = false;
            $totalRefundAmount = '0.00';

            $failedTx = DB::transaction(function () use (
                $transaction,
                $providerResponse,
                $providerStatus,
                $txData,
                &$wasSwept,
                &$hasUncertainSweep,
                &$totalRefundAmount
            ) {
                $tx = TransactionLog::whereKey($transaction->getKey())->lockForUpdate()->first();
                if (!$tx || in_array($tx->status, self::TERMINAL_STATUSES, true)) {
                    return null;
                }

                $wasSwept = ($tx->fee_sweep_status === 'completed');
                $hasUncertainSweep = in_array($tx->fee_sweep_status, ['processing', 'needs_review'], true)
                    && !empty($tx->fee_sweep_reference);
                $totalRefundAmount = bcadd((string) $tx->amount, (string) ($tx->charges ?? '0'), 2);

                BillLogger::log('Transaction failed — refunding full debited total (amount + charges)', [
                    'transaction_id'      => $tx->id,
                    'reference'           => $tx->transaction_reference,
                    'refund_amount'       => $totalRefundAmount,
                    'was_swept'           => $wasSwept,
                    'has_uncertain_sweep' => $hasUncertainSweep,
                ]);

                # 1. Refund user local wallet atomically (amount + charges)
                $this->refundUserWallet($tx, $totalRefundAmount);

                $bankReversalStatus = $wasSwept
                    ? 'pending_reversal'
                    : ($hasUncertainSweep ? 'needs_manual_sweep_check' : 'not_applicable_unswept');

                # 2. Mark transaction failed (preserve original debit amount_after; refund row records post-refund balance)
                $updates = [
                    'status'            => 'failed',
                    'provider_response' => [
                        'provider_response'     => $providerResponse,
                        'refunded'              => true,
                        'bank_reversal_status'  => $bankReversalStatus,
                        'processed_by_job'      => true,
                        'processed_at'          => now()->toDateTimeString(),
                        'provider_status'       => $providerStatus,
                        'product_name'          => $txData['product_name'] ?? null,
                        'transactionId'         => $txData['transactionId'] ?? null,
                        'reversed_sweep_volume' => $wasSwept ? $totalRefundAmount : '0.00',
                    ],
                ];

                if ($tx->fee_sweep_status === null) {
                    $updates['fee_sweep_status'] = 'skipped_failed';
                }

                $tx->update($updates);

                return $tx->fresh();
            });

            if (!$failedTx) {
                return;
            }

            if ($hasUncertainSweep) {
                BillLogger::error('[VTPASS-FAILED-UNCERTAIN-SWEEP] Failed bill has an in-flight/review sweep; manual check required.', [
                    'transaction_id'      => $failedTx->id,
                    'reference'           => $failedTx->transaction_reference,
                    'fee_sweep_status'    => $failedTx->fee_sweep_status,
                    'fee_sweep_reference' => $failedTx->fee_sweep_reference,
                    'refund_amount'       => $totalRefundAmount,
                ]);
            }

            # 3. Post-commit SafeHaven bank reversal ONLY if this transaction was actually swept in
            if ($wasSwept) {
                $bankReversalSuccess = $this->reverseSafeHavenBankSweep($failedTx, $totalRefundAmount);
                $existingResp = is_array($failedTx->provider_response) ? $failedTx->provider_response : [];
                $existingResp['bank_reversal_status'] = $bankReversalSuccess
                    ? 'completed'
                    : 'failed_manual_intervention_required';
                $failedTx->update(['provider_response' => $existingResp]);
            }

            self::sendPushNotification(
                $failedTx->user,
                'Transaction Failed — Refunded',
                "Your transaction of ₦" . number_format((float) $totalRefundAmount, 2) . " failed and has been refunded."
            );

        } catch (Throwable $e) {
            BillLogger::error('Error handling failed transaction', [
                'transaction_id' => $transaction->id,
                'error'          => $e->getMessage(),
            ]);
            throw $e;
        }
    }

    private function reverseSafeHavenBankSweep(TransactionLog $transaction, string $totalSweepAmount): bool
    {
        try {
            $reversalService = app(SafeHavenVtPassReversalService::class);
            return $reversalService->reverseSweep($transaction, $totalSweepAmount);
        } catch (Throwable $e) {
            BillLogger::error("[GATEWAY-REVERSAL-CRASH] " . $e->getMessage(), ['transaction_id' => $transaction->id]);
            return false;
        }
    }

    private function refundUserWallet(TransactionLog $transaction, ?string $refundAmount = null): string
    {
        $user = $transaction->user;
        $wallet = $user?->wallet()->lockForUpdate()->first();

        if (!$wallet) {
            throw new Exception("Wallet not found for user {$transaction->user_id} — refund aborted.");
        }

        $beforeBalance = bcadd((string) $wallet->amount, '0', 2);
        $refundAmount  = $refundAmount ?? bcadd((string) $transaction->amount, (string) ($transaction->charges ?? '0'), 2);

        $wallet->amount = bcadd($beforeBalance, $refundAmount, 2);
        $wallet->save();
        $afterBalance = (string) $wallet->amount;

        $refundReference = Utility::txRef("bills");

        TransactionLog::create([
            'user_id'               => $user->id,
            'wallet_id'             => $wallet->id,
            'type'                  => 'credit',
            'category'              => 'refund',
            'amount'                => $refundAmount,
            'charges'               => '0.00',
            'transaction_reference' => $refundReference,
            'service_type'          => $transaction->service_type,
            'amount_before'         => $beforeBalance,
            'amount_after'          => $afterBalance,
            'status'                => 'successful',
            'provider'              => $transaction->provider,
            'channel'               => 'system',
            'currency'              => $transaction->currency ?? 'NGN',
            'description'           => "Refund for: " . $transaction->service_type . " payment",
            'fee_sweep_status'      => 'skipped_no_fee',
            'payload'               => [
                'original_transaction_id' => $transaction->id,
                'refunded_at'             => now()->toDateTimeString(),
            ],
        ]);

        return $afterBalance;
    }

    private static function sendPushNotification($user, string $title, string $message): void
    {
        if (!$user) return;

        try {
            $options = ['category' => 'transaction'];
            event(new PushNotificationEvent($user, $title, $message, $options));
        } catch (Throwable $e) {
            BillLogger::error("Push notification failed", ['error' => Utility::getExceptionDetails($e)]);
        }
    }
}
