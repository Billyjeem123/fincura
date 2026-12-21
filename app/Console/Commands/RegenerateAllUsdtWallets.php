<?php

namespace App\Console\Commands;
use Illuminate\Console\Command;
use App\Models\UsdtWallet;
use App\Models\User;
use Exception;

class RegenerateAllUsdtWallets extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'usdt:regenerate-all';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Extracts all user IDs from usdt_wallets, deletes old records, and generates new USDT addresses';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        // 1. Get array of user IDs extracted directly from the usdt_wallets table
        // Based on the SQL file, these user IDs are: ['1189', '11', '13', '10', '118', '1190', ...]
        $userIds = UsdtWallet::whereNotNull('user_id')
            ->pluck('user_id')
            ->unique()
            ->values()
            ->toArray();

        if (empty($userIds)) {
            $this->warn("No users found in usdt_wallets table.");
            return Command::SUCCESS;
        }

        $this->info("Found " . count($userIds) . " unique user IDs to process.");
        $this->line("User IDs: " . implode(', ', $userIds));
        $this->newLine();

        // Instantiate your service class containing createUsdtAddress
        $strowalletService = app(\App\Services\StroUsdtService::class);

        // 2. Loop through each user ID
        foreach ($userIds as $userId) {
            $this->info("----------------------------------------");
            $this->info("Processing User ID: {$userId}");

            // Verify user exists in the users table
            $user = User::find($userId);
            if (!$user) {
                $this->error("Skipped: User ID {$userId} does not exist in users table.");
                continue;
            }

            // Delete old wallet record(s) so createUsdtAddress won't trigger existing wallet early return
            $deleted = UsdtWallet::where('user_id', $userId)->delete();
            $this->warn("Deleted {$deleted} old wallet record(s).");

            // Regenerate the address
            try {
                $result = $strowalletService->createUsdtAddress((int)$userId);

                if (!empty($result['success'])) {
                    $newAddress = $result['data']['address'] ?? 'N/A';
                    $this->info("SUCCESS: New Address generated -> {$newAddress}");
                } else {
                    $this->error("FAILED: " . ($result['message'] ?? 'Unknown error'));
                }
            } catch (Exception $e) {
                $this->error("ERROR: " . $e->getMessage());
            }
        }

        $this->newLine();
        $this->info("Batch wallet regeneration complete!");
        return Command::SUCCESS;
    }
}
