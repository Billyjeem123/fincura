<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Helpers\ReconcileLogger;
use App\Jobs\ReconcileUserSafeHavenWalletJob;
use App\Models\FinancialDiscrepancy;
use App\Models\Settings;
use App\Models\TransactionLog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ReconcileSafeHavenWallets extends Command
{
    protected $signature = 'safehaven:reconcile-wallets
                            {--hours=48 : Reconcile users who transacted within the last N hours}
                            {--days=7 : Lookback days for SafeHaven transfer/statement checks}
                            {--user= : Reconcile a single specific user ID immediately}';

    protected $description = 'Dispatch queued SafeHaven virtual-account reconciliation jobs for active users and open discrepancies.';

    public function handle(): int
    {
        if (filter_var(Settings::get('should_sweep', false), FILTER_VALIDATE_BOOLEAN)) {
            $this->info('Auto-sweep is enabled. Skipping isolated virtual account reconciliation.');
            return self::SUCCESS;
        }

        $lookbackDays = max(1, min(90, (int) $this->option('days')));

        if ($singleUser = $this->option('user')) {
            ReconcileUserSafeHavenWalletJob::dispatch((int) $singleUser, $lookbackDays);
            $this->info("Dispatched reconciliation job for User #{$singleUser} ({$lookbackDays}-day lookback).");
            return self::SUCCESS;
        }

        $hours = max(1, (int) $this->option('hours'));

        // 1. Users who transacted recently
        $recentUserIds = TransactionLog::query()
            ->where('created_at', '>=', now()->subHours($hours))
            ->whereNotNull('user_id')
            ->distinct()
            ->pluck('user_id');

        // 2. Users who currently have an open discrepancy
        $openDiscrepancyUserIds = FinancialDiscrepancy::query()
            ->where('status', 'open')
            ->whereNotNull('user_id')
            ->distinct()
            ->pluck('user_id');

        $candidateIds = $recentUserIds->merge($openDiscrepancyUserIds)->unique()->values();

        if ($candidateIds->isEmpty()) {
            $this->info('No active users or open discrepancies found.');
            return self::SUCCESS;
        }

        // Filter to users who actually have a SafeHaven virtual account
        $eligibleUserIds = DB::table('user_virtual_accounts')
            ->where('provider', 'safehaven')
            ->whereNotNull('account_number')
            ->whereIn('user_id', $candidateIds)
            ->distinct()
            ->pluck('user_id');

        // Stagger dispatches by 2 seconds each to respect SafeHaven API rate limits
        $dispatched = 0;
        foreach ($eligibleUserIds as $index => $userId) {
            ReconcileUserSafeHavenWalletJob::dispatch((int) $userId, $lookbackDays)
                ->delay(now()->addSeconds($index * 2));
            $dispatched++;
        }

        ReconcileLogger::log('[WALLET-RECONCILE-CRON] Dispatched nightly reconciliation batch.', [
            'hours'         => $hours,
            'lookback_days' => $lookbackDays,
            'dispatched'    => $dispatched,
        ]);

        $this->info("Dispatched {$dispatched} SafeHaven wallet reconciliation job(s).");

        return self::SUCCESS;
    }
}
