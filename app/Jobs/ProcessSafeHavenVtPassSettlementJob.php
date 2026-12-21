<?php
declare(strict_types=1);

namespace App\Jobs;

use App\Helpers\BillLogger;
use App\Models\TransactionLog;
use App\Services\SafeHavenSettlementService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

final class ProcessSafeHavenVtPassSettlementJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Max retry attempts for worker failures.
     */
    public int $tries = 3;

    /**
     * Create a new job instance.
     * SECURE: We pass ONLY the transaction ID, never raw payloads or raw floats.
     */
    public function __construct(
        protected int|string $transactionId
    ) {}

    /**
     * Execute the job.
     */
    public function handle(SafeHavenSettlementService $settlementService): void
    {
        # 1. Fetch fresh, trusted transaction record directly from the database
        $tx = TransactionLog::lockForUpdate()->find($this->transactionId);

        if (!$tx) {
            BillLogger::error("[VTPASS-SETTLEMENT-JOB] Aborted: Transaction #{$this->transactionId} not found.");
            return;
        }

        # 2. Strict Idempotency Check
        if ($tx->fee_sweep_status === 'completed') {
            BillLogger::log("[VTPASS-SETTLEMENT-JOB] Skipping: Transaction #{$tx->id} already swept.");
            return;
        }

        # 3. Extract safe platform fee from trusted database record using bcmath/string representation
        // Ensure you pull the exact calculated platform fee column from your transaction log
        $platformFee = (string) ($tx->charges ?? '0');

        if (bccomp($platformFee, '0', 2) <= 0) {
            $tx->update(['fee_sweep_status' => 'skipped_no_fee']);
            return;
        }

        # 4. Reconstruct clean context array safely from trusted database fields
        $data = [
            'transaction_id' => $tx->id,
            'user_id'        => $tx->user_id,
        ];

        # 5. Invoke the settlement logic with verified database state
        $result = $settlementService->settle([], $data, $platformFee);

        # 6. Throw an exception if settlement fails so Laravel Queue knows to retry
        if (empty($result['success'])) {
            throw new \Exception("VTPass settlement failed for Txn #{$tx->id}: " . ($result['message'] ?? 'Unknown Error'));
        }
    }

    /**
     * Handle permanent job failure after max retries.
     */
    public function failed(Throwable $exception): void
    {
        BillLogger::error("[VTPASS-SETTLEMENT-JOB] Permanent Failure for Txn #{$this->transactionId}: " . $exception->getMessage());

        $tx = TransactionLog::find($this->transactionId);
        if ($tx && $tx->fee_sweep_status !== 'completed') {
            $tx->update([
                'fee_sweep_status' => 'failed_job',
                'fee_sweep_error'  => 'Job failed permanently: ' . $exception->getMessage(),
            ]);
        }
    }
}
