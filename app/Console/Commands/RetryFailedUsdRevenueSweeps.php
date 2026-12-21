<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\StrollWalletSettlementService;
use Illuminate\Console\Command;
use Throwable;

class RetryFailedUsdRevenueSweeps extends Command
{
    protected $signature = 'revenue:retry-failed-usd-sweeps
                            {--limit=50 : Maximum number of revenue sweeps to process}';

    protected $description = 'Recovers eligible failed and interrupted USD/USDT revenue sweeps.';

    public function handle(StrollWalletSettlementService $settlementService): int
    {
        $limit = max(1, min(200, (int) $this->option('limit')));

        $this->info("Starting revenue sweep recovery. Limit: {$limit}");

        try {
            $processed = $settlementService->retryFailedSweeps($limit);

            $this->info("Recovery completed. Processed {$processed} transaction(s).");

            return self::SUCCESS;
        } catch (Throwable $e) {
            report($e);

            $this->error('Revenue sweep recovery failed: ' . $e->getMessage());

            return self::FAILURE;
        }
    }
}
