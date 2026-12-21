<?php

namespace App\Console\Commands;

use App\Events\UserNgnDisbursementRequested;
use App\Helpers\Utility;
use App\Models\Referral;
use App\Models\ReferralReward;
use App\Models\Settings;
use App\Models\TransactionLog;
use App\Models\Wallet;
use App\Notifications\ReferralRewardNotification;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ProcessReferralRewards extends Command
{
    protected $signature = 'referrals:process-rewards';
    protected $description = 'Process referral rewards for users who made their first transaction';

    public function handle()
    {

        if (Settings::get('referral_status') !== 'active') {
            $this->info('Referral reward system is currently inactive. Exiting...');
            return;
        }
        $pendingReferrals = Referral::where('status', 'pending')
            ->whereNotNull('referred_id')
            ->get();


        $rewardedCount = 0;

        $minimumDeposit = bcadd((string) (Settings::get('referral_minimum_deposit_amount', 0) ?? 0), '0', 2);
        $rewardAmount = bcadd((string) (Settings::get('referral_fee', 0) ?? 0), '0', 2);

        if (bccomp($rewardAmount, '0.00', 2) <= 0) {
            $this->info('Referral reward amount is zero. Exiting...');
            return;
        }

        $preferredProvider = strtolower(trim((string) Settings::get('preferred_provider', '')));
        $shouldAutoSweep = filter_var(Settings::get('should_sweep', false), FILTER_VALIDATE_BOOLEAN);

        foreach ($pendingReferrals as $referral) {
            if ((int) $referral->referrer_id === (int) $referral->referred_id) {
                continue;
            }

            $qualifyingTx = TransactionLog::where('user_id', $referral->referred_id)
                ->where('category', 'external_bank_deposit')
                ->where('type', 'credit')
                ->whereIn('status', ['successful', 'success'])
                ->where('amount', '>=', $minimumDeposit)
                ->orderBy('id')
                ->first();

            if (! $qualifyingTx) {
                continue;
            }

            try {
                $disburseContext = null;

                DB::transaction(function () use ($referral, $qualifyingTx, $rewardAmount, &$rewardedCount, &$disburseContext) {
                    $lockedReferral = Referral::whereKey($referral->id)->lockForUpdate()->first();
                    if (!$lockedReferral || $lockedReferral->status !== 'pending') {
                        return;
                    }

                    if (ReferralReward::where('referral_id', $lockedReferral->id)->exists()) {
                        $lockedReferral->update(['status' => 'completed']);
                        return;
                    }

                    $referrer = $lockedReferral->referrer;
                    if (! $referrer) {
                        throw new \Exception('Referrer not found.');
                    }

                    $wallet = Wallet::where('user_id', $referrer->id)->lockForUpdate()->first();
                    if (! $wallet) {
                        throw new \Exception('Referrer wallet not found.');
                    }

                    $amountBefore = bcadd((string) $wallet->amount, '0', 2);
                    $amountAfter = bcadd($amountBefore, $rewardAmount, 2);

                    $rewardLog = TransactionLog::create([
                        'user_id' => $referrer->id,
                        'wallet_id' => $wallet->id,
                        'type' => 'credit',
                        'category' => 'referral_reward',
                        'amount' => $rewardAmount,
                        'charges' => '0.00',
                        'transaction_reference' => Utility::txRef('reward', 'system'),
                        'service_type' => 'referral_bonus',
                        'amount_before' => $amountBefore,
                        'amount_after' => $amountAfter,
                        'status' => 'successful',
                        'provider' => 'system',
                        'channel' => 'internal',
                        'currency' => 'NGN',
                        'fee_sweep_status' => 'skipped_no_fee',
                        'description' => 'Referral bonus reward',
                        'payload' => [
                            'source' => 'referral_program',
                            'referrer_email' => $referrer->email,
                            'referred_user_id' => $lockedReferral->referred_id,
                        ],
                    ]);

                    ReferralReward::create([
                        'referrer_id'            => $referrer->id,
                        'referee_id'             => $lockedReferral->referred_id,
                        'referral_id'            => $lockedReferral->id,
                        'transaction_id'         => $qualifyingTx->id,
                        'reward_transaction_id'  => $rewardLog->id,
                        'reward_amount'          => $rewardAmount,
                        'referee_deposit_amount' => bcadd((string) $qualifyingTx->amount, '0', 2),
                        'status'                 => 'paid',
                        'rewarded_at'            => now(),
                    ]);

                    $wallet->amount = $amountAfter;
                    $wallet->save();

                    $lockedReferral->update([
                        'status' => 'completed',
                        'reward_amount' => $rewardAmount,
                        'rewarded_at' => now(),
                    ]);

                    $disburseContext = [
                        'referrer'  => $referrer,
                        'rewardLog' => $rewardLog,
                        'referral'  => $lockedReferral,
                    ];
                    $rewardedCount++;
                });

                if ($disburseContext) {
                    if ($preferredProvider === 'safehaven' && !$shouldAutoSweep) {
                        UserNgnDisbursementRequested::dispatch(
                            $disburseContext['referrer'],
                            $disburseContext['rewardLog'],
                            $rewardAmount,
                            'referral_bonus',
                            "Referral Bonus - {$disburseContext['rewardLog']->transaction_reference}"
                        );
                    }

                    $disburseContext['referrer']->notify(
                        new ReferralRewardNotification((float) $rewardAmount, $disburseContext['referral'])
                    );

                    $this->info("✓ Rewarded ₦{$rewardAmount} to referrer ID {$disburseContext['referrer']->id}");
                }

            } catch (\Throwable $e) {
                Log::error('Referral reward processing failed', [
                    'referral_id' => $referral->id,
                    'error' => $e->getMessage(),
                ]);

                $this->error("✗ Failed to reward referrer ID {$referral->referrer_id}: {$e->getMessage()}");
            }
        }

        $this->info("Referral processing complete. Rewarded {$rewardedCount} referrer(s).");
    }

}

