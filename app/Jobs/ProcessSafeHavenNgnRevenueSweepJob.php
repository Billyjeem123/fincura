<?php
namespace App\Jobs;

use App\Helpers\VirtualLogger;
use App\Models\TransactionLog;
use App\Models\User;
use App\Services\StrollWalletSettlementService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue; // <--- Keep ONLY ShouldQueue
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

class ProcessSafeHavenNgnRevenueSweepJob
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;
    public array $backoff = [10, 30, 60];

    public function __construct(
        protected float|string $feeNgn,
        protected User $user,
        protected TransactionLog $transaction
    ) {}

    public function handle(StrollWalletSettlementService $settlementService): void
    {
        if (bccomp((string) $this->feeNgn, '0', 2) <= 0) {
            $this->transaction->update(['fee_sweep_status' => StrollWalletSettlementService::ST_NO_FEE]);
            return;
        }

        $this->transaction->refresh();

        $result = $settlementService->dispatchNgnSweep(
            $this->feeNgn,
            $this->user,
            $this->transaction,
            VirtualLogger::class
        );

        if (empty($result['success'])) {
            throw new \Exception("NGN Sweep failed: " . ($result['message'] ?? 'Unknown error'));
        }
    }

    public function failed(Throwable $exception): void
    {
        VirtualLogger::error("[NGN-SWEEP] Job failed for Txn #{$this->transaction->id}: " . $exception->getMessage(), [
            'transaction_id' => $this->transaction->id ?? null,
            'user_id'        => $this->user->id ?? null,
        ]);

        TransactionLog::whereKey($this->transaction->getKey())
            ->whereNotIn('fee_sweep_status', [
                StrollWalletSettlementService::ST_NEEDS_REVIEW,
                StrollWalletSettlementService::ST_COMPLETED_NGN,
                StrollWalletSettlementService::ST_COMPLETED_USDT,
                StrollWalletSettlementService::ST_AUTO,
                StrollWalletSettlementService::ST_NO_FEE,
                'processing',
                'completed',
                'skipped_provider',
                'skipped_refunded',
            ])
            ->update(['fee_sweep_status' => 'failed_ngn_sweep']);
    }
}
