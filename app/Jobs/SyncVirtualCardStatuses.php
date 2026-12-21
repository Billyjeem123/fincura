<?php


namespace App\Jobs;

use App\Helpers\VirtualLogger;
use App\Models\UserVirtualCard;
use App\Models\VirtualCard;
use App\Services\StrollWalletService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

class SyncVirtualCardStatuses implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * The number of times the job may be attempted.
     * Higher retries for API-dependent jobs are safer.
     */
    public $tries = 3;

    /**
     * The number of seconds the job can run before timing out.
     * Prevents a "hung" request from Nomba/Strowallet from killing your worker.
     */
    public $timeout = 30;

    /**
     * The number of seconds to wait before retrying the job.
     */
    public $backoff = [10, 30, 60];

    protected $card;

    /**
     * Pass the card model to the job.
     */
    public function __construct(UserVirtualCard $card)
    {
        $this->card = $card;
    }

    /**
     * Execute the job.
     */
    public function handle(StrollWalletService $strowalletService): void
    {
        # 1. Initial State
        VirtualLogger::log('Step 1: Job Picked Up', [
            'card_id' => $this->card->card_id,
            'local_status' => $this->card->card_status,
        ]);

        # 2. Pre-API Checkpoint
        VirtualLogger::log('Step 2: Calling Strowallet API...', [
            'card_id' => $this->card->card_id
        ]);

        # This is the most likely place to hang
        $liveDetails = $strowalletService->getCardDetails($this->card->card_id);

        # 3. Post-API Checkpoint
        VirtualLogger::log('Step 3: API Response Received', [
            'card_id' => $this->card->card_id,
            'success_flag' => $liveDetails['success'] ?? 'missing',
            'data'  => $liveDetails
        ]);

        if ($liveDetails['success'] && isset($liveDetails['data']['card_status'])) {

            $liveStatus = strtolower($liveDetails['data']['card_status']);

            # 4. Logic Checkpoint
            if ($this->card->card_status !== $liveStatus) {
                VirtualLogger::log('Step 4: Status mismatch detected. Updating database...', [
                    'old' => $this->card->card_status,
                    'new' => $liveStatus
                ]);

                $oldStatus = $this->card->card_status;
                $this->card->update(['card_status' => $liveStatus]);

                VirtualLogger::log('Step 5: Database updated successfully.');
            } else {
                VirtualLogger::log('Step 4: Statuses match. No update needed.');
            }

        } else {
            # 4b. Error Checkpoint
            VirtualLogger::error('Step 4b: API failed or returned invalid data', [
                'card_id' => $this->card->card_id,
                'response' => $liveDetails,
            ]);

            # Release back to queue
            $this->release(30);
        }
    }

    /**
     * Handle a job failure.
     */
    public function failed(Throwable $exception): void
    {
        VirtualLogger::error('Card sync job permanently failed', [
            'card_id' => $this->card->card_id,
            'error' => $exception->getMessage(),
        ]);
    }
}
