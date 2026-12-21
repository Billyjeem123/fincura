<?php

namespace App\Jobs;

use App\Helpers\VirtualLogger;
use App\Models\TransactionLog;
use App\Models\User;
use App\Services\StrollWalletSettlementService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

class ProcessStrowalletUsdRevenueSweepJob implements ShouldQueue, ShouldQueueAfterCommit
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $tries = 3;

    /**
     * Delay backoff between retries in seconds (10s, 30s, 60s).
     */
    public array $backoff = [10, 30, 60];

    public function __construct(
        protected float|string $feeUsd,
        protected User $user,
        protected TransactionLog $transaction
    ) {}

    /**
     * Execute the job.
     */
    public function handle(StrollWalletSettlementService $settlementService): void
    {
        if (bccomp((string) $this->feeUsd, '0', 4) <= 0) {
            $this->transaction->update(['fee_sweep_status' => 'skipped_no_fee']);
            return;
        }

        $settlementService->dispatchUsdtToNgnSweep(
            $this->feeUsd,
            $this->user,
            $this->transaction
        );
    }

    /**
     * Handle job failure after max attempts.
     */
    public function failed(Throwable $exception): void
    {
        VirtualLogger::error("[USD-SWEEP] Job failed for Txn #{$this->transaction->id}: " . $exception->getMessage());

        // Safely update status without overwriting terminal or review-locked statuses
        TransactionLog::whereKey($this->transaction->getKey())
            ->whereNotIn('fee_sweep_status', [
                StrollWalletSettlementService::ST_NEEDS_REVIEW,
                StrollWalletSettlementService::ST_COMPLETED_USDT,
                StrollWalletSettlementService::ST_COMPLETED_NGN,
            ])
            ->update(['fee_sweep_status' => 'failed_usd_sweep']);
    }
}
