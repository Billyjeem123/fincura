<?php

namespace App\Jobs;

use App\Helpers\VirtualLogger;
use App\Models\UserVirtualCard;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Log;

class DispatchCardSyncs implements ShouldQueue
{
    use Dispatchable, Queueable;

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        // Use standard Laravel Log or your VirtualLogger instead of $this->info()
        VirtualLogger::log('Master Sync Job: Starting to dispatch card status updates.');

        UserVirtualCard::where('card_status', '!=', 'terminated')
            ->chunk(100, function ($cards) {
                foreach ($cards as $card) {
                    SyncVirtualCardStatuses::dispatch($card);
                }
            });

        VirtualLogger::log('Master Sync Job: Finished dispatching all card units.');
    }
}
