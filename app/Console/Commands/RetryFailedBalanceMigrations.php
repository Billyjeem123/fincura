<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Events\InitialBalanceTransferTriggered;
use App\Helpers\MigrationLogger;
use App\Listeners\ProcessInitialTransfer;
use App\Models\MigrationRefunds;
use App\Models\User;
use App\Models\VirtualAccount;
use Illuminate\Console\Command;
use Throwable;

class RetryFailedBalanceMigrations extends Command
{
    protected $signature = 'migrations:retry-failed
                            {--limit=25 : Maximum number of pending failed migrations to retry per run}
                            {--user= : Optional specific user ID to retry}
                            {--force : Run even when APP_NAME is not BillVault}';

    protected $description = 'Retry failed Nomba-to-SafeHaven balance migrations recorded in migration_refunds';

    public function handle(ProcessInitialTransfer $listener): int
    {
        if (!$this->option('force') && config('app.name') !== 'BillVault') {
            $this->info('Skipped: APP_NAME is not BillVault (pass --force to override).');
            return self::SUCCESS;
        }

        $limit = max(1, (int) $this->option('limit'));
        $specificUserId = $this->option('user');

        $query = MigrationRefunds::query()
            ->where('status', 'pending')
            ->select('user_id')
            ->distinct();

        if ($specificUserId !== null && $specificUserId !== '') {
            $query->where('user_id', (int) $specificUserId);
        }

        $userIds = $query->limit($limit)->pluck('user_id');

        if ($userIds->isEmpty()) {
            $this->info('No pending failed balance migrations found.');
            return self::SUCCESS;
        }

        $retried = 0;
        $succeeded = 0;
        $failed = 0;

        foreach ($userIds as $userId) {
            $user = User::with('wallet')->find($userId);
            if (!$user) {
                continue;
            }

            if ($user->has_received_migration_transfer) {
                MigrationRefunds::where('user_id', $user->id)
                    ->where('status', 'pending')
                    ->update(['status' => 'completed']);
                continue;
            }

            $account = VirtualAccount::where('user_id', $user->id)
                ->where('provider', 'safehaven')
                ->whereNotNull('account_number')
                ->first();

            if (!$account) {
                MigrationLogger::warning('MIGRATION_RETRY_SKIPPED_NO_SAFEHAVEN_VA', [
                    'user_id' => $user->id,
                ]);
                continue;
            }

            $retried++;

            try {
                $listener->handle(new InitialBalanceTransferTriggered($user, $account));

                if ($user->fresh()?->has_received_migration_transfer) {
                    $succeeded++;
                    $this->info("✓ User #{$user->id} migration completed.");
                } else {
                    $failed++;
                    $this->warn("✗ User #{$user->id} migration still pending/failed.");
                }
            } catch (Throwable $e) {
                $failed++;
                MigrationLogger::error('MIGRATION_RETRY_COMMAND_EXCEPTION', [
                    'user_id' => $user->id,
                    'error'   => $e->getMessage(),
                ]);
                $this->error("✗ User #{$user->id} exception: {$e->getMessage()}");
            }
        }

        $this->info("Done. Retried: {$retried}, Succeeded: {$succeeded}, Still pending/failed: {$failed}.");
        return self::SUCCESS;
    }
}
