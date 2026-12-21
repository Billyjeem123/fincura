<?php

namespace App\Http\Controllers\v1\Webhook;

use App\Events\PushNotificationEvent;
use App\Helpers\KycLogger;
use App\Helpers\PaymentLogger;
use App\Helpers\Utility;
use App\Http\Controllers\Controller;
use App\Models\NinePsbTransaction;
use App\Models\Referral;
use App\Models\ReferralReward;
use App\Models\Settings;
use App\Models\TransactionFee;
use App\Models\TransactionLog;
use App\Models\User;
use App\Models\VirtualAccount;
use App\Models\Wallet;
use App\Notifications\NINEPsbAccountUpgradeNotification;
use App\Notifications\SafeHavenFundedWallet;
use App\Notifications\SafeHavenTransferSuccessful;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Response;


class NINEPSBWebhookController extends Controller
{
    /**
     * Handle 9PSB webhook notifications
     * Supports: transfer (inflow) and account-upgrade events
     */
    public function handle9PSBWebhook(Request $request)
    {
        try {
            # Fail-closed webhook authentication
            $expectedSecret = (string) config('services.nine_psb.webhook_secret', env('NINE_PSB_WEBHOOK_SECRET', ''));
            $providedToken = (string) ($request->header('X-9PSB-Webhook-Secret') ?? $request->query('token', ''));
            if ($expectedSecret === '' || $providedToken === '' || !hash_equals($expectedSecret, $providedToken)) {
                PaymentLogger::warning('9PSB webhook denied: invalid or missing secret', ['ip' => $request->ip()]);
                return response()->json(['status' => false, 'message' => 'Unauthorized'], 401);
            }

            # Get the event type from query param
            $eventType = $request->query('event');

            # Get payload
            $payload = $request->all();

            if (empty($payload)) {
                $payload = json_decode($request->getContent(), true);
            }

            PaymentLogger::log("9PSB webhook received", [
                'event' => $eventType,
                'payload' => $payload ?? []
            ]);

            /**
             *  DYNAMIC BODY ASSIGNMENT
             * If 'payload' exists (Transfer), use it.
             * If not (Account Upgrade), use the root payload.
             */
            $body = isset($payload['payload']) ? $payload['payload'] : $payload;

            if (!is_array($body) || empty($body)) {
                PaymentLogger::error('9PSB webhook invalid payload');
                return $this->webhookResponse(true, 'Invalid payload');
            }

            /**
             * Extract reference using private method
             * For 'transfer', this is extracted from narration.
             * For 'account-upgrade', this might be null (handled below).
             */
            $reference = $this->extractReference($body['narration'] ?? null);

            # Check for idempotency (Only for transfers where reference exists)
            if ($eventType === 'transfer' && $reference && $this->isAlreadyProcessed($reference)) {
                PaymentLogger::log('Webhook already processed', ['reference' => $reference, 'event' => $eventType]);
                return $this->webhookResponse(true, 'Webhook already processed');
            }

            # Route to appropriate handler based on event type
            $result = match($eventType) {
                'transfer' => $this->handleTransferNotification($body, $reference),
                'account-upgrade', 'account_upgrade' => $this->handleAccountUpgradeNotification($body),
                default => ['success' => true, 'message' => 'Event not supported']
            };

            # Return the required 9PSB acknowledgment format

            return  $this->webhookResponse(true, 'Acknowledged');

        } catch (\Exception $e) {
            PaymentLogger::error('9PSB webhook processing failed', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);

            return $this->webhookResponse(true, 'Internal server error');
        }
    }
    /**
     * Handle transfer/inflow notification
     * Supports both SHORT and LONG formats
     */
    private function handleTransferNotification(array $payload, string $reference): array
    {
        try {
           #  ── 1. Extract & cast fields ────────────────────────────────────────
            $amount         = (float)($payload['amount'] ?? 0);
            $accountNumber  = $payload['accountnumber'] ?? null;
            $sourceAccount  = $payload['sourceaccount'] ?? null;
            $sourceBank     = $payload['sourcebank'] ?? null;
            $senderName     = $payload['sendername'] ?? 'Unknown';
            $nipSessionId   = $payload['nipsessionid'] ?? null;
            $transactionRef = $payload['transactionref'] ?? null;
            $orderRef       = $payload['orderref'] ?? null;
            $narration      = $payload['narration'] ?? '';
            $merchant       = $payload['merchant'] ?? null;

           #  ── 2. Validate required fields ─────────────────────────────────────
            if (!$accountNumber || !$transactionRef || $amount <= 0) {
                PaymentLogger::error('9PSB transfer missing required fields', [
                    'accountNumber'  => $accountNumber,
                    'transactionRef' => $transactionRef,
                    'amount'         => $amount,
                ]);
               #  Return 200 so 9PSB stops retrying a permanently bad payload
                return ['success' => true, 'message' => 'Missing required fields'];
            }

            #  ── 3. Skip internal transfers (Billvault refunds) ────────────────

            if ($this->isInternalTransfer($senderName, $narration)) {

                PaymentLogger::log('REFUND INTERNAL TRANSFER DETECTED (SKIPPED CREDIT)', [
                    'amount'          => $amount,
                    'accountNumber'   => $accountNumber,
                    'senderName'      => $senderName,
                    'transactionRef'  => $transactionRef,
                    'narration'       => $narration,

                    'raw_payload'     => $payload,
                ]);

                return ['success' => true, 'message' => 'Internal transfer skipped'];
            }

           #  ── 4. Resolve account & user ────────────────────────────────────────
            $virtualAccount = VirtualAccount::where('account_number', $accountNumber)
                ->with(['user.wallet'])
                ->first();


            if (!$virtualAccount || !$virtualAccount->user) {
                PaymentLogger::error('9PSB: Virtual account not found', [
                    'accountNumber' => $accountNumber,
                ]);
                return ['success' => true, 'message' => 'Account not found'];
            }

            $user = $virtualAccount->user;

            if (!$user->wallet) {
                PaymentLogger::error('9PSB: Wallet not found', ['user_id' => $user->id]);
                return ['success' => true, 'message' => 'Wallet not found'];
            }

           #  ── 5. Tier check (informational, outside DB transaction) ────────────
            $tierCheck = $this->checkWalletTierLimit($user, $amount);

           #  ── 6. Core financial transaction (keep it tight & fast) ─────────────
            $transaction = DB::transaction(function () use (
                $user, $amount, $senderName, $transactionRef, $orderRef,
                $nipSessionId, $sourceAccount, $sourceBank, $narration,
                $merchant, $accountNumber, $payload, $reference, $tierCheck
            ) {
               #  Lock the wallet row to prevent concurrent balance corruption
                $wallet = $user->wallet()->lockForUpdate()->firstOrFail();

                $oldBalance = $wallet->amount;
                $newBalance = $oldBalance + $amount;

               #  Second idempotency check inside the lock to close the race window
                if (NinePSBTransaction::where('reference', $transactionRef)->exists()) {
                    PaymentLogger::log('9PSB race-condition duplicate caught inside lock', [
                        'transactionRef' => $transactionRef,
                    ]);
                    return null;#  Signal "already done" to outer scope
                }

               #  Record the transaction log
                $transaction = TransactionLog::create([
                    'user_id'               => $user->id,
                    'wallet_id'             => $wallet->id,
                    'amount'                => $amount,
                    'amount_before'         => $oldBalance,
                    'amount_after'          => $newBalance,
                    'currency'              => 'NGN',
                    'description'           => "Received from {$senderName}",
                    'status'                => 'successful',
                    'type'                  => 'credit',
                    'category'              => 'external_bank_deposit',
                    'service_type'          => 'external_bank_deposit',
                    'purpose'               => 'wallet_funding',
                    'payable_type'          => Wallet::class,
                    'payable_id'            => $wallet->id,
                    'provider'              => '9psb',
                    'transaction_reference' => $reference,
                    'channel'               => 'bank_transfer',
                    'paid_at'               => now(),
                    'provider_response'     => json_encode([
                        'data'            => $payload,
                        'tier_check_result' => $tierCheck,
                    ]),
                ]);

               #  Record 9PSB-specific row (unique index on `reference` is the hard guard)
                NinePSBTransaction::create([
                    'transaction_id'  => $transaction->id,
                    'user_id'         => $user->id,
                    'event_type'      => 'transfer',
                    'reference'       => $transactionRef,
                    'order_id'        => $orderRef,
                    'merchant_tx_ref' => $transactionRef,
                    'amount'          => $amount,
                    'currency'        => 'NGN',
                    'payment_method'  => 'bank_transfer',
                    'channel'         => $sourceBank,
                    'transaction_type'=> 'credit',
                    'status'          => 'success',
                    'paid_at'         => now(),
                    'customer_id'     => $sourceAccount,
                    'customer_data'   => json_encode([
                        'sender_name'    => $senderName,
                        'sender_account' => $sourceAccount,
                        'sender_bank'    => $sourceBank,
                        'merchant'       => $merchant,
                        'narration'      => $narration,
                    ]),
                    'wallet_id'       => (string)$wallet->id,
                    'wallet_balance'  => $newBalance,
                ]);

               #  Credit the wallet using the locked instance (not a fresh query)
                $wallet->amount = $newBalance;
                $wallet->save();

                return $transaction;
            });

            if ($transaction === null) {
                return ['success' => true, 'message' => 'Already processed'];
            }

            try {
                $feeCalculation = $this->calculateTransactionFee('9psb', 'deposit', $amount);
                $this->processFeeTransaction($transaction, $feeCalculation, '9psb');

                # Process referral if enabled
                $isActivated = Settings::get('referral_status', 'inactive');
                if ($isActivated === 'active') {
                    $this->processReferralReward($user, $transaction, $amount);
                }

            } catch (\Throwable $e) {
                PaymentLogger::error('9PSB fee processing failed (non-fatal)', [
                    'transaction_id' => $transaction->id,
                    'error'          => $e->getMessage(),
                ]);
            }

            $this->sendNotifications(
                $user,
                $transaction,
                $payload,
                'virtual_account_funding_completed'
            );

            $this->sendPushNotification(
                $user,
                'Transaction Notification',
                "{$senderName} just sent you ₦" . number_format($amount, 2)
            );
            $postCreditTierCheck = $this->checkWalletTierLimit($user->fresh(), 0);

            PaymentLogger::log('Virtual account funded successfully', [
                'transaction_id'         => $transaction->id,
                'user_id'                => $user->id,
                'amount'                 => $amount,
                'pre_credit_tier_check'  => $tierCheck,
                'post_credit_tier_check' => $postCreditTierCheck,
            ]);

            return ['success' => true, 'message' => 'Transfer processed successfully'];

        } catch (\Throwable $e) {
            PaymentLogger::error('9PSB transfer processing failed', [
                'reference' => $reference ?? null,
                'error'     => $e->getMessage(),
                'trace'     => $e->getTraceAsString(),
            ]);

            return ['success' => true, 'message' => 'Processing failed'];
        }
    }

    /**
     * Handle account upgrade notification
     */
    /**
     * Handle account upgrade notification with dynamic step-down logic
     */



    private function handleAccountUpgradeNotification(array $payload): \Illuminate\Http\JsonResponse|array
    {
        try {
            $accountNumber = $payload['accountNumber'] ?? null;
            $status = $payload['status'] ?? null;
            $message = $payload['message'] ?? 'No reason provided by bank';

            // 1. Find User & Account
            $virtualAccount = VirtualAccount::where('account_number', $accountNumber)
                ->with(['user.wallet'])
                ->first();

            if (!$virtualAccount || !$virtualAccount->user) {
                return ['success' => true, 'message' => 'Account not found'];
            }

            $user = $virtualAccount->user;
            $targetTier = $user->kyc?->tier ?? 'tier_2';

            DB::transaction(function () use ($user, $virtualAccount, $status, $message, $targetTier) {

                if (strtolower($status) === 'approved') {
                    // --- FINAL UPGRADE SUCCESS ---
                    $virtualAccount->update([
                        'upgrade_status' => 'approved',
                        'upgrade_message' => $message,
                        'upgraded_at' => now()
                    ]);

                    $user->update([
                        'account_level' => $targetTier,
                        'kyc_status' => 'verified'
                    ]);

                    if ($user->wallet) {
                        $user->wallet->update([
                            'has_exceeded_limit' => false,
                            'status' => 'active'
                        ]);
                    }

                } else {
                    // --- UPGRADE DECLINED BY BANK ---
                    $virtualAccount->update([
                        'upgrade_status' => 'declined',
                        'upgrade_message' => $message,
                    ]);
                    $user->update([
                        'kyc_status' => 'rejected'
                    ]);
                    KycLogger::log("Tier Upgrade " . ucfirst($status) . ": " . strtoupper($targetTier) . " for " . $user->email, [
                        'reason' => $message,
                    ]);


                }
            });

            $this->dispatchUpgradeNotifications($user, $status, $message, $accountNumber,  $targetTier);

            return response()->json(['success' => true, 'message' => 'Acknowledged']);

        } catch (\Throwable $e) {
            KycLogger::error('9PSB final upgrade webhook failure', ['error' => $e->getMessage()]);
            return response()->json(['success' => false], 500);
        }
    }

    /**
     * Helper to handle notifications based on tier context
     */
    private function dispatchUpgradeNotifications($user, $status, $message, $accountNumber,    $tier): void
    {
        try {
            $isApproved = (strtolower($status) === 'approved');
            $tierLabel = str_replace('_', ' ', ucfirst($tier));

            # Push Notification: Make it sound final
            $title = $isApproved ? "🎉 Upgrade Successful!" : "⚠️ Upgrade Declined";
            $body = $isApproved
                ? "Great news! Your account is now active at $tierLabel."
                : "Your $tierLabel upgrade request was declined. Reason: $message";

            $this->sendPushNotification($user, $title, $body);
            $this->sendNotifications($user, null, [
                'status' => $status,
                'tier' => $tierLabel,
                'account_number' => $accountNumber,
                'message'  => $message,
                'is_final' => true
            ], 'account_upgrade_notification');

        } catch (\Throwable $e) {
            KycLogger::error('9PSB notification dispatch failed', [
                'user_id' => $user->id,
                'error' => $e->getMessage()
            ]);
        }
    }

    /**
     * Send notifications (push and in-app)
     */
    private function sendNotifications($user, TransactionLog $transaction=null, array $data, string $eventType): void
    {
        if (!$user) return;

        try {
            match ($eventType) {
                'virtual_account_funding_completed' => $user->notify(new SafeHavenFundedWallet($transaction, $data)),
                'account_upgrade_notification' => $user->notify(new NINEPsbAccountUpgradeNotification($data)),
                default => null
            };

           // $this->trackWebhookEvent($eventType, $transaction, $data);
        } catch (\Exception $e) {
            PaymentLogger::error('9psb webhook notification sending failed', [
                'error' => Utility::getExceptionDetails($e)
            ]);
        }
    }

    /**
     * Check if webhook has already been processed
     */
    private function isAlreadyProcessed(string $reference): bool
    {
        return NinePsbTransaction::where('reference', $reference)
            ->where('status', 'success')
            ->exists();
    }

    /**
     * Return webhook response in 9PSB required format
     */





    /**
     * Check if user's wallet balance exceeds their tier limit and lock wallet if necessary
     *
     * @param User $user
     * @param float $newAmount The new amount that will be added to wallet
     * @return array
     */
    private function checkWalletTierLimit($user, $newAmount = 0): array
    {
        try {
            #  Get user's wallet
            $wallet = $user->wallet;
            if (!$wallet) {
                return [
                    'success' => true,
                    'message' => 'User wallet not found',
                    'wallet_locked' => true
                ];
            }

            #  Get user's tier
            $tier = $user->tier;
            if (!$tier) {
                return [
                    'success' => true,
                    'message' => 'User tier not found',
                    'wallet_locked' => true
                ];
            }

            #  Calculate potential new wallet balance
            $currentBalance = (float) $wallet->amount;
            $potentialBalance = $currentBalance + (float) $newAmount;
            $tierWalletLimit = $tier->wallet_balance !== null ? (float) $tier->wallet_balance : null;

            #  If tier has no wallet limit set, allow transaction
            if (is_null($tierWalletLimit)) {
                return [
                    'success' => true,
                    'message' => 'No wallet limit set for tier',
                    'wallet_locked' => true,
                    'current_balance' => $currentBalance,
                    'potential_balance' => $potentialBalance,
                    'tier_limit' => null
                ];
            }

            #  Check if potential balance exceeds tier limit
            if ($potentialBalance > $tierWalletLimit) {
                #  Lock the wallet
                $wallet->update([
                    'status' => 'locked',
                    'has_exceeded_limit' => true
                ]);

                PaymentLogger::log('Wallet locked due to tier limit exceeded', [
                    'user_id' => $user->id,
                    'wallet_id' => $wallet->id,
                    'tier_name' => $tier->name,
                    'tier_limit' => $tierWalletLimit,
                    'current_balance' => $currentBalance,
                    'potential_balance' => $potentialBalance,
                    'excess_amount' => $potentialBalance - $tierWalletLimit
                ]);

                return [
                    'success' => true,
                    'message' => "Wallet locked: Balance exceeds {$tier->name} tier limit of ₦" . number_format($tierWalletLimit, 2),
                    'wallet_locked' => true,
                    'current_balance' => $currentBalance,
                    'potential_balance' => $potentialBalance,
                    'tier_limit' => $tierWalletLimit,
                    'excess_amount' => $potentialBalance - $tierWalletLimit
                ];
            }

            #  Balance is within tier limit
            return [
                'success' => true,
                'message' => 'Wallet balance within tier limit',
                'wallet_locked' => true,
                'current_balance' => $currentBalance,
                'potential_balance' => $potentialBalance,
                'tier_limit' => $tierWalletLimit,
                'remaining_limit' => $tierWalletLimit - $potentialBalance
            ];

        } catch (\Exception $e) {
            PaymentLogger::log('Error checking wallet tier limit', [
                'user_id' => $user->id ?? null,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);

            return [
                'success' => true,
                'message' => 'Error checking wallet tier limit: ' . $e->getMessage(),
                'wallet_locked' => true
            ];
        }
    }


    private function processReferralReward(User $referee, TransactionLog $transaction, float $amount): void
    {
        $referralFee = Settings::get('referral_fee', 0);
        $minimumDeposit = Settings::get('referral_minimum_deposit_amount', 0);

        try {
            # Check minimum deposit requirement
            if ($amount < $minimumDeposit) {
                PaymentLogger::log('Deposit below minimum for referral reward', [
                    'referee_id' => $referee->id,
                    'amount' => $amount,
                    'minimum_required' => $minimumDeposit
                ]);
                return;
            }

            # Check if user was referred
            $referral = Referral::where('referred_id', $referee->id)->first();

            if (!$referral) {
                PaymentLogger::log('User was not referred by anyone', [
                    'referee_id' => $referee->id
                ]);
                return;
            }

            # ✅ Use database transaction with locks to prevent race conditions
            DB::transaction(function () use ($referral, $referee, $transaction, $amount, $referralFee) {

                # Lock the referral row to prevent concurrent processing
                $lockedReferral = Referral::where('id', $referral->id)
                    ->lockForUpdate()
                    ->first();

                if (!$lockedReferral) {
                    PaymentLogger::log('Referral not found during lock', [
                        'referral_id' => $referral->id
                    ]);
                    return;
                }

                # ✅ Check for existing reward with lock to prevent duplicates
                $existingReward = ReferralReward::where('referral_id', $lockedReferral->id)
                    ->lockForUpdate()
                    ->first();

                if ($existingReward) {
                    PaymentLogger::log('Referral reward already paid - skipping duplicate payment', [
                        'referral_id' => $lockedReferral->id,
                        'referee_id' => $referee->id,
                        'existing_reward_id' => $existingReward->id,
                        'already_paid_at' => $existingReward->rewarded_at,
                        'current_transaction_id' => $transaction->id,
                        'current_amount' => $amount
                    ]);
                    return;
                }

                # ✅ Additional check: ensure this specific transaction hasn't triggered a reward
                $transactionReward = ReferralReward::where('transaction_id', $transaction->id)
                    ->lockForUpdate()
                    ->first();

                if ($transactionReward) {
                    PaymentLogger::log('Transaction already processed for referral reward', [
                        'transaction_id' => $transaction->id,
                        'existing_reward_id' => $transactionReward->id
                    ]);
                    return;
                }

                # Get referrer
                $referrer = User::find($lockedReferral->referrer_id);

                if (!$referrer || !$referrer->wallet) {
                    PaymentLogger::log('Referrer or wallet not found', [
                        'referrer_id' => $lockedReferral->referrer_id,
                        'referral_id' => $lockedReferral->id
                    ]);
                    return;
                }

                # ✅ Lock the referrer's wallet to prevent concurrent balance updates
                $referrerWallet = Wallet::where('id', $referrer->wallet->id)
                    ->lockForUpdate()
                    ->first();

                if (!$referrerWallet) {
                    PaymentLogger::log('Referrer wallet not found during lock', [
                        'wallet_id' => $referrer->wallet->id
                    ]);
                    return;
                }

                $oldBalance = $referrerWallet->amount;

                # Create reward transaction
                $rewardTransaction = TransactionLog::create([
                    'user_id' => $referrer->id,
                    'wallet_id' => $referrerWallet->id,
                    'amount' => $referralFee,
                    'amount_before' => $oldBalance,
                    'amount_after' => $oldBalance + $referralFee,
                    'currency' => 'NGN',
                    'description' => "Referral bonus for {$referee->first_name} {$referee->last_name}'s first deposit",
                    'status' => 'successful',
                    'type' => 'credit',
                    'category' => 'referral_reward',
                    'service_type' => 'referral_bonus',
                    'purpose' => 'referral_reward',
                    'payable_type' => 'App\\Models\\Wallet',
                    'payable_id' => $referrerWallet->id,
                    'provider' => 'system',
                    'transaction_reference' => Utility::txRef("referral", "system"),
                    'channel' => 'referral_program',
                    'paid_at' => now(),
                    'provider_response' => json_encode([
                        'referral_id' => $lockedReferral->id,
                        'referee_transaction_id' => $transaction->id,
                        'referee_deposit_amount' => $amount,
                        'note' => 'First eligible deposit reward'
                    ])
                ]);

                # ✅ Credit the wallet
                $referrerWallet->increment('amount', $referralFee);

                #/ Create referral reward record (this should have unique constraint on referral_id)
                try {
                    $referralReward = ReferralReward::create([
                        'referrer_id' => $referrer->id,
                        'referee_id' => $referee->id,
                        'referral_id' => $lockedReferral->id,
                        'transaction_id' => $transaction->id,
                        'reward_transaction_id' => $rewardTransaction->id,
                        'reward_amount' => $referralFee,
                        'referee_deposit_amount' => $amount,
                        'status' => 'paid',
                        'rewarded_at' => now()
                    ]);

                    PaymentLogger::log('Referral reward paid successfully - FIRST TIME PAYMENT', [
                        'reward_id' => $referralReward->id,
                        'referrer_id' => $referrer->id,
                        'referee_id' => $referee->id,
                        'reward_amount' => $referralFee,
                        'referee_deposit_amount' => $amount,
                        'reward_transaction_id' => $rewardTransaction->id,
                        'referrer_old_balance' => $oldBalance,
                        'referrer_new_balance' => $referrerWallet->fresh()->amount
                    ]);

                    # Send notification to referrer
                    $this->sendPushNotification(
                        $referrer,
                        'Referral Bonus Received! 🎉',
                        "You've earned ₦" . number_format($referralFee, 2) . " referral bonus from {$referee->first_name}'s first deposit!"
                    );

                } catch (\Illuminate\Database\QueryException $e) {
                    # Handle duplicate entry error (if unique constraint exists)
                    if ($e->errorInfo[1] == 1062 || str_contains($e->getMessage(), 'Duplicate entry')) {
                        PaymentLogger::log('Referral reward already paid (caught by unique constraint)', [
                            'referral_id' => $lockedReferral->id,
                            'transaction_id' => $transaction->id,
                            'error' => $e->getMessage()
                        ]);

                        # Rollback the wallet increment since reward creation failed
                        $referrerWallet->decrement('amount', $referralFee);

                        # Mark the transaction as failed
                        $rewardTransaction->update([
                            'status' => 'failed',
                            'reason' => 'Duplicate referral reward detected'
                        ]);

                        return;
                    }

                    throw $e;
                }
            });

        } catch (\Exception $e) {
            PaymentLogger::error('Error processing referral reward', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
                'referee_id' => $referee->id,
                'transaction_id' => $transaction->id
            ]);
        }
    }



    private function calculateTransactionFee($provider, $type, $amount): array
    {
        try {
            $feeRule = TransactionFee::where('provider', $provider)
                ->where('type', $type)
                ->where('min', '<=', $amount)
                ->where('max', '>=', $amount)
                ->first();

            if (!$feeRule) {
               #  No fee structure found - continue with zero fee
                return [
                    'success' => true,
                    'message' => "No fee structure configured for {$provider} {$type} - proceeding with zero fee",
                    'fee' => 0,
                    'fee_percentage' => 0,
                    'fee_rule_id' => null,
                ];
            }

            $fee = $feeRule->fee;

            return [
                'success' => true,
                'message' => 'Fee calculated successfully',
                'fee' => (float)$fee,
                'fee_percentage' => $feeRule->fee,
                'fee_rule_id' => $feeRule->id,
                'amount_range' => [
                    'min' => $feeRule->min,
                    'max' => $feeRule->max,
                ],
            ];
        } catch (\Exception $e) {
            # Even on error, continue with zero fee instead of stopping transaction
            PaymentLogger::error('Fee calculation error - proceeding with zero fee', [
                'provider' => $provider,
                'type' => $type,
                'amount' => $amount,
                'error' => $e->getMessage()
            ]);

            return [
                'success' => true,
                'message' => 'Fee calculation failed - proceeding with zero fee',
                'fee' => 0,
                'fee_percentage' => 0,
                'fee_rule_id' => null,
            ];
        }
    }


    /**
     * Extract reference from narration
     *
     * Example:
     * Transfer from billvault/FCU_BillPay-BKTRF-645992IS
     * Returns:
     * FCU_BillPay-BKTRF-645992IS
     */
    private function extractReference(?string $narration): ?string
    {
        if (!$narration) {
            return null;
        }

        if (str_contains($narration, '/')) {
            $parts = explode('/', $narration);
            return trim(end($parts));
        }

        return null;
    }



    /**
     * Create completed fee transaction record (reusable for all providers)
     */
    private function processFeeTransaction($transaction, $feeCalculation, $provider)
    {
        if (!$feeCalculation['success'] || $feeCalculation['fee'] <= 0) {
            return null;
        }

        $wallet = $transaction->user->wallet;

        # Actually deduct the fee from wallet
        $feeOldBalance = $wallet->fresh()->amount;
        $wallet->decrement('amount', $feeCalculation['fee']);
        $feeNewBalance = $wallet->fresh()->amount;

        $feeTransaction = $this->createCompletedFeeTransaction(
            $transaction->user,
            $transaction,
            $feeCalculation['fee'],
            $transaction->transaction_reference,
            $feeCalculation,
            $provider,
            $feeOldBalance,
            $feeNewBalance
        );

        PaymentLogger::log('Fee deducted and transaction created', [
            'fee_transaction_id' => $feeTransaction->id,
            'parent_transaction_id' => $transaction->id,
            'fee_amount' => $feeCalculation['fee'],
            'fee_percentage' => $feeCalculation['fee_percentage'],
            'wallet_balance_before_fee' => $feeOldBalance,
            'wallet_balance_after_fee' => $feeNewBalance
        ]);

        return $feeTransaction;
    }


    /**
     * Send push notification safely
     */
    private function sendPushNotification($user, string $title, string $message): void
    {
        if (!$user) return;

        try {
            $options = [
                'category' => 'transaction',
            ];

            event(new PushNotificationEvent($user, $title, $message, $options));
            PaymentLogger::log("Push notification sent", ['user_id' => $user->id]);
        } catch (\Throwable $e) {
            PaymentLogger::error("Push notification failed", [
                'error' => $e->getMessage(),
            ]);
        }
    }



    /**
     * Track webhook events
     */
    public function trackWebhookEvent(string $eventType, TransactionLog $transaction, array $webhookData): void
    {
        try {
            $trackingData = [
                'user_id' => $transaction->user_id,
                'transaction_id' => $transaction->id,
                'amount' => $transaction->amount,
                'provider' => '9psb',
                'reference' => $transaction->transaction_reference ?? null,
                'status' => $transaction->status,
                'webhook_type' => $webhookData['type'],
                'processed_at' => now()->toISOString(),
            ];

            $description = $this->getEventDescription($eventType, $transaction, $webhookData);
            $this->tracker->track($eventType, $description, $trackingData);
        } catch (\Exception $e) {
            PaymentLogger::error('Event tracking failed', [
                'error' => $e->getMessage(),
                'transaction_id' => $transaction->id,
                'event_type' => $eventType,
            ]);
        }
    }

    /**
     * Get event description for tracking
     */
    private function getEventDescription(string $eventType, TransactionLog $transaction, array $webhookData): string
    {
        $amount = number_format($transaction->amount, 2);

        return match ($eventType) {
            'wallet_funding_completed' => "Wallet deposit of ₦{$amount} completed successfully",
            'virtual_account_funding_completed' => "Received ₦{$amount} via virtual account",
            'external_bank_transfer_completed' => "Bank transfer of ₦{$amount} completed successfully",
            default => "Transaction of ₦{$amount} processed"
        };
    }

    private function webhookResponse(bool $success, string $message): \Illuminate\Http\JsonResponse
    {
        $responseBody = [
            'success' => $success,
            'code' => $success ? '00' : '99',
            'status' => $success ? 'SUCCESS' : 'FAILED',
            'message' => $message
        ];

        return response()->json($responseBody, 200);
    }


    private function isInternalTransfer(string $senderName = null, string $narration = null): bool
    {
        $senderName = strtoupper(trim($senderName ?? ''));
        $narration  = strtoupper(trim($narration ?? ''));

        return str_contains($senderName, 'BILLVAULT') ||
            str_contains($narration, 'BILLVAULT');
    }
}

