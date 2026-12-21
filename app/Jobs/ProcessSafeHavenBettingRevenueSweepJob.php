<?php

namespace App\Jobs;

use App\Helpers\RedbillerLogger;
use App\Models\TransactionLog;
use App\Models\User;
use App\Services\SafeHavenSettlementService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

class ProcessSafeHavenBettingRevenueSweepJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public array $backoff = [10, 30, 60];

    public function __construct(
        protected string $feeNgn,
        protected User $user,
        protected TransactionLog $transaction
    ) {}

    public function handle(
        SafeHavenSettlementService $settlementService
    ): void {
        $transaction = TransactionLog::query()
            ->findOrFail($this->transaction->getKey());

        if (bccomp($this->feeNgn, '0.00', 2) <= 0) {
            $transaction->update([
                'fee_sweep_status' => 'skipped_no_fee',
            ]);

            return;
        }

        // Ensure the supplied user is actually the transaction owner.
        if ((int) $transaction->user_id !== (int) $this->user->getKey()) {
            RedbillerLogger::error(
                '[NGN-SWEEP] Transaction ownership mismatch.',
                [
                    'transaction_id' => $transaction->getKey(),
                    'user_id' => $this->user->getKey(),
                    'transaction_user_id' => $transaction->user_id,
                ]
            );

            return;
        }

        $settlementData = [
            'transaction_id' => $transaction->getKey(),
            'service_type' => 'betting',
            'source' => 'betting',
        ];

        $result = $settlementService->settle(
            data: $settlementData,
            sweepAmount: $this->feeNgn
        );

        $status = $result['status'];

        RedbillerLogger::log('[NGN-SWEEP] Settlement engine result.', [
            'transaction_id' => $transaction->getKey(),
            'user_id' => $this->user->getKey(),
            'status' => $status,
            'reference' => $result['reference'] ?? null,
        ]);

        // These statuses must not trigger another provider transfer.
        if (in_array($status, [
            'completed',
            'needs_review',
            'processing',
            'already_completed',
            'skipped_auto_sweep',
            'skipped_zero_amount',
            'skipped_no_fee',
        ], true)) {
            return;
        }

        throw new \RuntimeException(
            'SafeHaven NGN settlement failed: '
            . ($result['message'] ?? 'Unknown settlement error.')
        );
    }

    public function failed(Throwable $exception): void
    {
        RedbillerLogger::error(
            "[NGN-SWEEP] Job failed for Txn #{$this->transaction->getKey()}: "
            . $exception->getMessage(),
            [
                'transaction_id' => $this->transaction->getKey(),
                'user_id' => $this->user->getKey(),
            ]
        );

        TransactionLog::query()
            ->whereKey($this->transaction->getKey())
            ->whereNotIn('fee_sweep_status', [
                'needs_review',
                'processing',
                'completed',
                'skipped_auto_sweep',
                'skipped_no_fee',
                'skipped_provider',
                'skipped_refunded',
            ])
            ->update([
                'fee_sweep_status' => 'failed_ngn_sweep',
            ]);
    }
}
