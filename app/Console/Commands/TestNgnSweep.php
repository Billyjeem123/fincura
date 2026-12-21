<?php

namespace App\Console\Commands;

use App\Models\TransactionLog;
use App\Models\User;
use App\Services\StrollWalletSettlementService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class TestNgnSweep extends Command
{
    /**
     * The name and signature of the console command.
     */
    protected $signature = 'test:ngn-sweep';

    /**
     * The console command description.
     */
    protected $description = 'Test NGN sweep directly for User 30 (principal amount + fee)';

    /**
     * Execute the console command.
     */
    public function handle()
    {
        // Hardcoded Test Parameters
        $userId = 30;
        $principalAmountNGN = 4;
        $withdrawalFeeNGN = 5;
        $totalSweepAmount = $principalAmountNGN + $withdrawalFeeNGN; // 4 + 5 = 9

        $user = User::find($userId);
        if (!$user) {
            $this->error("User with ID {$userId} not found in database.");
            return Command::FAILURE;
        }

        $ngnWallet = $user->wallet()->first();
        if (!$ngnWallet) {
            $this->error("Wallet not found for User ID {$userId}.");
            return Command::FAILURE;
        }

        $userAccountNumber = $user->virtual_accounts->first()->account_number ?? null;
        $reference = 'TEST_NGN_SWEEP_' . uniqid();

        $this->info("----------------------------------------");
        $this->info("Running NGN Sweep Test");
        $this->info("User ID: {$user->id} ({$user->email})");
        $this->info("Principal Amount: ₦{$principalAmountNGN}");
        $this->info("Fee Amount: ₦{$withdrawalFeeNGN}");
        $this->info("Total Sweep Amount: ₦{$totalSweepAmount}");
        $this->info("Account Number: " . ($userAccountNumber ?? 'None'));
        $this->info("Reference: {$reference}");
        $this->info("----------------------------------------");

        // Simulate the wallet debit and create TransactionLog atomically
        $this->info("Simulating wallet debit and creating TransactionLog...");

        $transaction = DB::transaction(function () use ($user, $ngnWallet, $principalAmountNGN, $withdrawalFeeNGN, $totalSweepAmount, $reference) {
            // Lock and inspect current balance
            $lockedWallet = $ngnWallet->lockForUpdate()->first();
            $amountBefore = (float) $lockedWallet->amount;

            // Ensure wallet has enough test balance, or top it up temporarily for the test
            if ($amountBefore < $totalSweepAmount) {
                $lockedWallet->increment('amount', $totalSweepAmount);
                $amountBefore = (float) $lockedWallet->fresh()->amount;
            }

            // Perform the simulated debit matching the total sweep amount (₦9.00)
            $lockedWallet->decrement('amount', $totalSweepAmount);
            $amountAfter = (float) $lockedWallet->fresh()->amount;

            return TransactionLog::create([
                'user_id'               => $user->id,
                'wallet_id'             => $lockedWallet->id,
                'type'                  => 'debit', // Must be debit so before - after > 0
                'category'              => 'virtual_card_withdrawal',
                'amount'                => $principalAmountNGN,
                'charges'               => $withdrawalFeeNGN,
                'transaction_reference' => $reference,
                'service_type'          => 'virtual_card',
                'amount_before'         => $amountBefore,
                'amount_after'          => $amountAfter, // before - after = 9.00
                'status'                => 'successful',
                'provider'              => 'safehaven',
                'channel'               => 'api',
                'currency'              => 'NGN',
                'description'           => "Test NGN Sweep of ₦{$totalSweepAmount} (Principal: ₦{$principalAmountNGN}, Fee: ₦{$withdrawalFeeNGN})",
            ]);
        });

        try {
            $this->info("Resolving Settlement Service...");
            $settlementService = app(StrollWalletSettlementService::class);

            $this->info("Service resolved successfully.");
            $this->info("About to execute dispatchNgnSweep with ₦{$totalSweepAmount}...");

            $result = $settlementService->dispatchNgnSweep(
                $totalSweepAmount,
                $user,
                $transaction
            );

            $this->info("Finished dispatchNgnSweep!");

            if (!empty($result['success']) && $result['success'] === true) {
                $this->info("SUCCESS: " . ($result['message'] ?? 'Sweep completed successfully!'));
                return Command::SUCCESS;
            }

            $this->error("SWEEP RETURNED FAILURE: " . ($result['message'] ?? 'Unknown error'));
            return Command::FAILURE;

        } catch (\Exception $e) {
            $this->error("SWEEP FAILED WITH EXCEPTION: " . $e->getMessage());
            return Command::FAILURE;
        }
    }
}
