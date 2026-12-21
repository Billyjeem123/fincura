<?php

namespace App\Jobs;

use App\Helpers\FlightLogger;
use App\Models\Settings;
use App\Models\TransactionLog;
use App\Models\User;
use App\Services\SafeHavenSettlementService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

class ProcessSafeHavenFlightRevenueSweepJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    public array $backoff = [10, 30, 60];

    public function __construct(
        protected float|string $feeNgn,
        protected User $user,
        protected TransactionLog $transaction
    ) {}

    public function handle(SafeHavenSettlementService $settlementService): void
    {
        $transaction = TransactionLog::query()->find($this->transaction->getKey());

        if (!$transaction) {
            FlightLogger::error('[REVENUE-SWEEP] Aborted: Flight transaction log not found.', [
                'transaction_id' => $this->transaction->getKey(),
                'user_id'        => $this->user->getKey(),
            ]);
            return;
        }

        $sweepAmount = bcadd((string) $this->feeNgn, '0', 2);

        if (bccomp($sweepAmount, '0.00', 2) <= 0) {
            $transaction->update(['fee_sweep_status' => 'skipped_no_fee']);
            return;
        }

        if ((int) $transaction->user_id !== (int) $this->user->getKey()) {
            FlightLogger::error('[REVENUE-SWEEP] Transaction ownership mismatch.', [
                'transaction_id'      => $transaction->getKey(),
                'user_id'             => $this->user->getKey(),
                'transaction_user_id' => $transaction->user_id,
            ]);
            return;
        }

        # 1. Respect global auto-sweep setting first
        $shouldAutoSweep = filter_var(Settings::get('should_sweep', false), FILTER_VALIDATE_BOOLEAN);
        if ($shouldAutoSweep) {
            $transaction->update(['fee_sweep_status' => 'skipped_auto_sweep']);
            FlightLogger::log('[REVENUE-SWEEP] Auto-sweep is enabled. Skipping manual flight sweep.', [
                'transaction_id' => $transaction->getKey(),
                'user_id'        => $this->user->getKey(),
            ]);
            return;
        }

        # 2. Confirm preferred provider is SafeHaven
        $preferredProvider = Settings::get('preferred_provider');
        if ($preferredProvider !== 'safehaven') {
            $transaction->update(['fee_sweep_status' => 'skipped_provider']);
            FlightLogger::log('[REVENUE-SWEEP] Skipped: Unsupported or mismatched provider.', [
                'preferred_provider' => $preferredProvider,
                'transaction_id'     => $transaction->getKey(),
            ]);
            return;
        }

        # 3. Delegate directly to central SafeHavenSettlementService
        $settlementData = [
            'transaction_id'   => $transaction->getKey(),
            'service_type'     => 'flight',
            'source'           => 'flight_revenue_sweep',
            'reference_prefix' => 'FLSWEEP',
            'narration'        => "Flight Revenue Sweep - TX #{$transaction->getKey()}",
        ];

        $result = $settlementService->settle(
            data: $settlementData,
            sweepAmount: $sweepAmount
        );

        $status = $result['status'] ?? 'failed';

        FlightLogger::log('[REVENUE-SWEEP] Flight settlement engine result.', [
            'transaction_id' => $transaction->getKey(),
            'user_id'        => $this->user->getKey(),
            'amount'         => $sweepAmount,
            'status'         => $status,
            'reference'      => $result['reference'] ?? null,
        ]);

        # Terminal/handled statuses must not throw or overwrite SafeHavenSettlementService's status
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
            'SafeHaven flight revenue sweep failed: ' . ($result['message'] ?? 'Unknown settlement error.')
        );
    }

    public function failed(Throwable $exception): void
    {
        FlightLogger::error("[NGN-SWEEP] Job failed for Txn #{$this->transaction->getKey()}: " . $exception->getMessage(), [
            'transaction_id' => $this->transaction->getKey(),
            'user_id'        => $this->user->getKey(),
        ]);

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
