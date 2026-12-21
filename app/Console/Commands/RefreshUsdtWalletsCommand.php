<?php

namespace App\Console\Commands;

use App\Models\UsdtWallet;
use App\Services\StroUsdtService;
use Illuminate\Console\Command;

class RefreshUsdtWalletsCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'app:refresh-usdt-wallets';


    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Refresh all users with sandbox USDT wallets by generating new LIVE wallets.';

    /**
     * Execute the console command.
     */
    public function handle(): void
    {
        $this->info("Starting USDT wallet refresh...");

        $sandboxWallets = UsdtWallet::where('mode', 'sandbox')->get();

        if ($sandboxWallets->isEmpty()) {
            $this->info("No sandbox wallets found. Done.");
            return;
        }

        $this->info("Sandbox wallets found: {$sandboxWallets->count()}");
        $this->info("LIVE mode from config: " . config('services.strowallet.mode'));

        $service = app(StroUsdtService::class);

        foreach ($sandboxWallets as $wallet) {
            try {
                $userId = $wallet->user_id;
                $this->info("Processing user {$userId}...");

                $wallet->delete();

                $service->createUsdtAddress($userId);

                $this->info("✓ User {$userId} wallet refreshed.");
            } catch (\Throwable $e) {
                $this->error("✗ Failed for user {$wallet->user_id}: " . $e->getMessage());
            }
        }

        $this->info("USDT wallet refresh completed.");
    }
}
