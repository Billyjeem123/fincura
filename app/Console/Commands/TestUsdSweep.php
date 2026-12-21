<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Models\User;
use App\Models\TransactionLog;
use Illuminate\Support\Facades\DB;

class TestUsdSweep extends Command
{
    /**
     * The name and signature of the console command.
     */
    protected $signature = 'test:usd-sweep';

    /**
     * The console command description.
     */
    protected $description = 'Test USD revenue sweep directly for User 30 with a hardcoded fee';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        // Hardcoded Test Parameters
        $userId = 30;
        $withdrawalFeeUSD = 1.00; // Match your description/fee

        $user = User::find($userId);
        if (!$user) {
            $this->error("User with ID {$userId} not found in database.");
            return Command::FAILURE;
        }

        $usdtWallet = $user->usdtWallet()->first();
        if (!$usdtWallet) {
            $this->error("USDT Wallet not found for User ID {$userId}.");
            return Command::FAILURE;
        }

        $userAccountNumber = $user->virtual_accounts->first()->account_number ?? null;
        $reference = 'TEST_SWEEP_' . uniqid();

        $this->info("----------------------------------------");
        $this->info("Running USD Sweep Test");
        $this->info("User ID: {$user->id} ({$user->email})");
        $this->info("Fee Amount: \${$withdrawalFeeUSD}");
        $this->info("Account Number: " . ($userAccountNumber ?? 'None'));
        $this->info("Reference: {$reference}");
        $this->info("----------------------------------------");

        // Simulate the USDT wallet debit and create TransactionLog atomically
        $this->info("Simulating USDT wallet debit and creating TransactionLog...");

        $transaction = DB::transaction(function () use ($user, $usdtWallet, $withdrawalFeeUSD, $reference) {
            $lockedWallet = $usdtWallet->lockForUpdate()->first();
            $amountBefore = (float) ($lockedWallet->balance ?? $lockedWallet->amount ?? 0);

            // Top up test balance if insufficient
            if ($amountBefore < $withdrawalFeeUSD) {
                $lockedWallet->increment('balance', $withdrawalFeeUSD);
                $amountBefore = (float) ($lockedWallet->fresh()->balance ?? $lockedWallet->fresh()->amount ?? 0);
            }

            // Perform simulated debit matching the fee delta
            $lockedWallet->decrement('balance', $withdrawalFeeUSD);
            $amountAfter = (float) ($lockedWallet->fresh()->balance ?? $lockedWallet->fresh()->amount ?? 0);

            return TransactionLog::create([
                'user_id'               => $user->id,
                'wallet_id'             => $lockedWallet->id,
                'type'                  => 'debit', // Must be debit so before - after matches fee
                'category'              => 'virtual_card_withdrawal_test',
                'amount'                => 10.00,
                'charges'               => $withdrawalFeeUSD,
                'transaction_reference' => $reference,
                'service_type'          => 'virtual_card',
                'amount_before'         => $amountBefore,
                'amount_after'          => $amountAfter, // before - after = $withdrawalFeeUSD
                'status'                => 'successful',
                'provider'              => 'strowallet',
                'channel'               => 'api',
                'currency'              => 'USD',
                'description'           => "Test USD Fee Sweep of \${$withdrawalFeeUSD}",
            ]);
        });

        try {
            $this->info("Resolving RevenueService...");
            $revenueService = app(\App\Services\StrollWalletSettlementService::class);

            $this->info("RevenueService resolved successfully.");
            $this->info("About to execute dispatchUsdtToNgnSweep...");

            $revenueService->dispatchUsdtToNgnSweep(
                $withdrawalFeeUSD,
                $user,
                $transaction
            );

            $this->info("Finished dispatchUsdtToNgnSweep!");
            $this->info("SUCCESS: dispatchUsdtToNgnSweep executed without errors!");
            return Command::SUCCESS;

        } catch (\Exception $e) {
            $this->error("SWEEP FAILED: " . $e->getMessage());
            return Command::FAILURE;
        }
    }
}
