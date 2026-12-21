<?php

namespace App\Http\Controllers\v1\Webhook;

use App\Events\PushNotificationEvent;
use App\Helpers\Utility;
use App\Http\Controllers\Controller;
use App\Models\KoraPayTransaction;
use App\Models\PlatformFee;
use App\Models\Referral;
use App\Models\ReferralReward;
use App\Models\Settings;
use App\Models\TransactionFee;
use App\Models\TransactionLog;
use App\Models\User;
use App\Models\VirtualAccount;
use App\Models\Wallet;
use App\Notifications\KoraPayFundedWallet;
use App\Notifications\KoraPayPayoutFailed;
use App\Notifications\KoraPayTransferSuccessful;
use App\Services\KoraPayService;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class KoraPayWebhookController extends Controller
{
    private const PROVIDER = 'korapay';
    private const SCALE = 2;

    public function __construct(private readonly KoraPayService $koraPayService)
    {
    }

    /**
     * Fail-closed KoraPay webhook handler.
     * Signature: HMAC-SHA256 (hex) of json_encode($payload['data'], JSON_UNESCAPED_SLASHES) using secret_key.
     */
    public function handle(Request $request): JsonResponse
    {
        $secretKey = (string) config('services.korapay.secret_key', '');
        if ($secretKey === '') {
            Log::channel('korapay')->error('KoraPay webhook denied: secret_key not configured', [
                'ip' => $request->ip(),
            ]);
            return response()->json(['status' => false, 'message' => 'Unauthorized'], 401);
        }

        $providedSignature = (string) $request->header('x-korapay-signature', '');
        if ($providedSignature === '') {
            Log::channel('korapay')->warning('KoraPay webhook denied: missing x-korapay-signature header', [
                'ip' => $request->ip(),
            ]);
            return response()->json(['status' => false, 'message' => 'Unauthorized'], 401);
        }

        $previousPrecision = ini_get('serialize_precision');
        ini_set('serialize_precision', '-1');
        try {
            $payload = json_decode($request->getContent(), true);
            if (!is_array($payload) || !isset($payload['data']) || !is_array($payload['data'])) {
                return response()->json(['status' => false, 'message' => 'Invalid payload'], 400);
            }

            $expectedSignature = hash_hmac(
                'sha256',
                json_encode($payload['data'], JSON_UNESCAPED_SLASHES),
                $secretKey
            );
        } finally {
            if ($previousPrecision !== false) {
                ini_set('serialize_precision', (string) $previousPrecision);
            }
        }

        if (!hash_equals($expectedSignature, $providedSignature)) {
            Log::channel('korapay')->warning('KoraPay webhook denied: invalid signature', [
                'ip'    => $request->ip(),
                'event' => $payload['event'] ?? null,
            ]);
            return response()->json(['status' => false, 'message' => 'Unauthorized'], 401);
        }

        $event = (string) ($payload['event'] ?? '');
        $data = $payload['data'];
        $reference = (string) ($data['reference'] ?? $data['payment_reference'] ?? '');

        if ($reference === '') {
            return response()->json(['status' => false, 'message' => 'Missing reference'], 400);
        }

        // Durable webhook idempotency check via payment_webhook_events
        $eventKey = self::PROVIDER . ":{$event}:{$reference}";
        $inboxId = null;
        if (Schema::hasTable('payment_webhook_events')) {
            $existingEvent = DB::table('payment_webhook_events')
                ->where('provider', self::PROVIDER)
                ->where('event_key', $eventKey)
                ->first();

            if ($existingEvent && $existingEvent->status === 'processed') {
                return response()->json(['status' => true, 'message' => 'Already processed'], 200);
            }

            if (!$existingEvent) {
                $inboxId = DB::table('payment_webhook_events')->insertGetId([
                    'provider'        => self::PROVIDER,
                    'event_key'       => $eventKey,
                    'event_type'      => $event,
                    'reference'       => $reference,
                    'status'          => 'received',
                    'attempts'        => 1,
                    'last_attempt_at' => now(),
                    'payload'         => json_encode([
                        'event'     => $event,
                        'reference' => $reference,
                        'status'    => $data['status'] ?? null,
                    ]),
                    'created_at'      => now(),
                    'updated_at'      => now(),
                ]);
            } else {
                $inboxId = $existingEvent->id;
            }
        }

        $result = match ($event) {
            'charge.success'   => $this->handleChargeSuccess($reference, $data),
            'transfer.success' => $this->handleTransferUpdate($reference, 'success'),
            'transfer.failed'  => $this->handleTransferUpdate($reference, 'failed'),
            default            => 'ignored_unsupported_event',
        };

        if ($inboxId !== null) {
            DB::table('payment_webhook_events')
                ->where('id', $inboxId)
                ->update([
                    'status'       => $result === 'manual_review_required' ? 'needs_review' : 'processed',
                    'result'       => $result,
                    'processed_at' => now(),
                    'updated_at'   => now(),
                ]);
        }

        return response()->json(['status' => true, 'message' => 'Webhook acknowledged'], 200);
    }

    private function handleChargeSuccess(string $reference, array $data): string
    {
        // Re-verify charge directly with KoraPay before crediting value
        $verified = $this->koraPayService->verifyCharge($reference);
        if (!$verified['status'] || strtolower((string) ($verified['data']['status'] ?? '')) !== 'success') {
            Log::channel('korapay')->warning('KoraPay charge verification did not confirm success', [
                'reference' => $reference,
            ]);
            return 'verification_failed';
        }

        $verifiedData = $verified['data'];
        $accountNumber = $verifiedData['virtual_bank_account']['account_number']
            ?? $data['virtual_bank_account_details']['virtual_bank_account']['account_number']
            ?? null;

        if (!$accountNumber) {
            return 'ignored_missing_account_number';
        }

        $virtualAccount = VirtualAccount::where('provider', self::PROVIDER)
            ->where('account_number', $accountNumber)
            ->first();

        if (!$virtualAccount || !$virtualAccount->user) {
            Log::channel('korapay')->warning('KoraPay virtual account or user not found for deposit', [
                'reference' => $reference,
            ]);
            return 'manual_review_required';
        }

        $amount = $this->dec($verifiedData['amount_paid'] ?? $verifiedData['amount'] ?? 0);
        if (bccomp($amount, '0.00', self::SCALE) <= 0) {
            return 'ignored_invalid_amount';
        }

        $user = $virtualAccount->user;
        $creditedLog = null;
        $senderName = $verifiedData['virtual_bank_account']['payer_bank_account']['account_name']
            ?? $data['virtual_bank_account_details']['payer_bank_account']['account_name']
            ?? 'External source';

        $outcome = DB::transaction(function () use (
            $virtualAccount,
            $user,
            $reference,
            $amount,
            $verifiedData,
            $data,
            $senderName,
            &$creditedLog
        ) {
            // Secondary pessimistic deduplication guard on both korapay_transactions & transaction_logs
            if (
                KoraPayTransaction::where('reference', $reference)->lockForUpdate()->exists() ||
                TransactionLog::where('provider', self::PROVIDER)->where('transaction_reference', $reference)->lockForUpdate()->exists()
            ) {
                return 'duplicate_ignored';
            }

            $wallet = Wallet::where('user_id', $user->id)->lockForUpdate()->first();
            if (!$wallet) {
                return 'manual_review_required';
            }

            $user->setRelation('wallet', $wallet);

            // 1. Calculate platform deposit fee & pre-credit tier wallet balance limit check (Nomba parity)
            $feeCalculation = $this->calculateTransactionFee(self::PROVIDER, 'deposit', (float) $amount);
            $preCreditTierCheck = $this->checkWalletTierLimit($user, $amount);

            // 2. Credit full deposit amount first
            $before = $this->dec($wallet->amount);
            $after = bcadd($before, $amount, self::SCALE);
            $wallet->amount = $after;
            $wallet->save();

            KoraPayTransaction::create([
                'user_id'        => $user->id,
                'reference'      => $reference,
                'type'           => 'payin',
                'status'         => 'success',
                'amount'         => $amount,
                'fee'            => $this->dec($verifiedData['fee'] ?? 0),
                'currency'       => $verifiedData['currency'] ?? 'NGN',
                'account_number' => $virtualAccount->account_number,
                'narration'      => 'Received from ' . $senderName,
            ]);

            $creditedLog = TransactionLog::create([
                'user_id'               => $user->id,
                'wallet_id'             => $wallet->id,
                'type'                  => 'credit',
                'amount'                => $amount,
                'amount_before'         => $before,
                'amount_after'          => $after,
                'category'              => 'external_bank_deposit',
                'service_type'          => 'external_bank_deposit',
                'purpose'               => 'wallet_funding',
                'payable_type'          => Wallet::class,
                'payable_id'            => $wallet->id,
                'provider'              => self::PROVIDER,
                'channel'               => 'virtual_account',
                'status'                => 'successful',
                'transaction_reference' => $reference,
                'description'           => 'Received from ' . $senderName,
                'currency'              => $verifiedData['currency'] ?? 'NGN',
                'provider_response'     => [
                    'data'              => $data,
                    'tier_check_result' => $preCreditTierCheck,
                ],
            ]);

            // 3. Post-credit tier wallet balance limit check (locks wallet if tier limit exceeded)
            $wallet->refresh();
            $user->setRelation('wallet', $wallet);
            $postCreditTierCheck = $this->checkWalletTierLimit($user, '0.00');

            Log::channel('korapay')->info('KoraPay virtual account funded successfully', [
                'transaction_id'         => $creditedLog->id,
                'user_id'                => $user->id,
                'amount'                 => $amount,
                'pre_credit_tier_check'  => $preCreditTierCheck,
                'post_credit_tier_check' => $postCreditTierCheck,
            ]);

            // 4. Deduct platform deposit fee & record PlatformFee (if configured in transaction_fees)
            $this->processFeeTransaction($creditedLog, $feeCalculation, self::PROVIDER);

            return 'success';
        });

        if ($outcome !== 'success' || !$creditedLog) {
            return $outcome;
        }

        // 5. First-deposit referral bonus (Nomba parity)
        if (Settings::get('referral_status', 'inactive') === 'active') {
            $this->processReferralReward($user, $creditedLog, (float) $amount);
        }

        // 6. Push + Mail + In-App Database notifications (outside DB transaction)
        $notifySender = $senderName !== 'External source' ? $senderName : 'Someone';
        $this->dispatchUserAlerts(
            $user->id,
            'Transaction Notification',
            "{$notifySender} just sent you ₦" . number_format((float) $amount, 2),
            ['category' => 'transaction', 'type' => 'wallet_funding', 'reference' => $reference, 'amount' => $amount],
            new KoraPayFundedWallet($creditedLog, ['sender_name' => $notifySender])
        );

        return 'success';
    }

    private function handleTransferUpdate(string $reference, string $expectedStatus): string
    {
        $verified = $this->koraPayService->verifyPayout($reference);
        if (!$verified['status']) {
            return 'verification_failed';
        }

        $actualStatus = strtolower((string) ($verified['data']['status'] ?? ''));
        if ($actualStatus !== $expectedStatus) {
            return 'status_mismatch';
        }

        $notifiableUserId = null;
        $txAmount = '0.00';
        $recipient = '';

        $outcome = DB::transaction(function () use ($reference, $actualStatus, &$notifiableUserId, &$txAmount, &$recipient) {
            $koraTx = KoraPayTransaction::where('reference', $reference)->lockForUpdate()->first();
            if (!$koraTx || $koraTx->status !== 'processing') {
                return 'duplicate_or_stale_ignored';
            }

            $koraTx->status = $actualStatus;
            $koraTx->save();

            $notifiableUserId = $koraTx->user_id;
            $txAmount = $this->dec($koraTx->amount);
            $recipient = $koraTx->account_name ?: ($koraTx->account_number ?: 'recipient');

            if ($actualStatus === 'success') {
                TransactionLog::where('transaction_reference', $reference)->update(['status' => 'successful']);
                return 'success';
            }

            if ($actualStatus === 'failed' && $koraTx->user_id) {
                $originalLog = TransactionLog::where('transaction_reference', $reference)->lockForUpdate()->first();
                if ($originalLog) {
                    $originalLog->update(['status' => 'failed']);
                }

                $wallet = Wallet::where('user_id', $koraTx->user_id)->lockForUpdate()->first();
                if ($wallet) {
                    $refundBefore = $this->dec($wallet->amount);
                    $refundAfter = bcadd($refundBefore, $txAmount, self::SCALE);
                    $wallet->amount = $refundAfter;
                    $wallet->save();

                    if (!TransactionLog::where('transaction_reference', 'payout_refund:' . $reference)->exists()) {
                        TransactionLog::create([
                            'user_id'               => $koraTx->user_id,
                            'wallet_id'             => $wallet->id,
                            'type'                  => 'credit',
                            'category'              => 'refund',
                            'service_type'          => 'payout_refund',
                            'image'                 => method_exists(Utility::class, 'getAppLogo') ? Utility::getAppLogo() : null,
                            'amount'                => $txAmount,
                            'amount_before'         => $refundBefore,
                            'amount_after'          => $refundAfter,
                            'status'                => 'successful',
                            'provider'              => self::PROVIDER,
                            'channel'               => 'internal',
                            'currency'              => 'NGN',
                            'transaction_reference' => 'payout_refund:' . $reference,
                            'description'           => 'Payout refund',
                            'payload'               => json_encode([
                                'source'                  => 'korapay_webhook',
                                'original_transaction_id' => $originalLog?->id,
                            ]),
                        ]);
                    }
                }

                return 'success';
            }

            return 'ignored';
        });

        if ($outcome === 'success' && $notifiableUserId) {
            $txLog = TransactionLog::where('transaction_reference', $reference)->first();
            if ($actualStatus === 'success') {
                $this->dispatchUserAlerts(
                    $notifiableUserId,
                    'Transfer Successful',
                    "Your transfer of ₦" . number_format((float) $txAmount, 2) . " to {$recipient} was successful.",
                    ['category' => 'transaction', 'type' => 'bank_transfer', 'status' => 'successful', 'reference' => $reference],
                    $txLog ? new KoraPayTransferSuccessful($txLog, ['recipient' => $recipient]) : null
                );
            } elseif ($actualStatus === 'failed') {
                $this->dispatchUserAlerts(
                    $notifiableUserId,
                    'Transfer Failed & Refunded',
                    "Your transfer of ₦" . number_format((float) $txAmount, 2) . " to {$recipient} failed and has been refunded to your wallet.",
                    ['category' => 'transaction', 'type' => 'bank_transfer', 'status' => 'failed', 'reference' => $reference],
                    $txLog ? new KoraPayPayoutFailed($txLog, ['recipient' => $recipient]) : null
                );
            }
        }

        return $outcome;
    }

    /* ================================================================== *
     |  PLATFORM DEPOSIT FEES / TIER WALLET LIMIT / REFERRAL (Nomba Parity)
     * ================================================================== */

    public function calculateTransactionFee(string $provider, string $type, float $amount): array
    {
        try {
            $feeRule = TransactionFee::where('provider', $provider)
                ->where('type', $type)
                ->where('min', '<=', $amount)
                ->where('max', '>=', $amount)
                ->first();

            if (!$feeRule) {
                return [
                    'success'        => true,
                    'message'        => "No fee structure configured for {$provider} {$type} - proceeding with zero fee",
                    'fee'            => 0.0,
                    'fee_percentage' => 0,
                    'fee_rule_id'    => null,
                ];
            }

            return [
                'success'        => true,
                'message'        => 'Fee calculated successfully',
                'fee'            => (float) $feeRule->fee,
                'fee_percentage' => $feeRule->fee,
                'fee_rule_id'    => $feeRule->id,
                'amount_range'   => [
                    'min' => $feeRule->min,
                    'max' => $feeRule->max,
                ],
            ];
        } catch (\Throwable $e) {
            Log::channel('korapay')->error('KoraPay fee calculation error - proceeding with zero fee', [
                'provider' => $provider,
                'type'     => $type,
                'amount'   => $amount,
                'error'    => $e->getMessage(),
            ]);

            return [
                'success'        => true,
                'message'        => 'Fee calculation failed - proceeding with zero fee',
                'fee'            => 0.0,
                'fee_percentage' => 0,
                'fee_rule_id'    => null,
            ];
        }
    }

    private function processFeeTransaction(TransactionLog $transaction, array $feeCalculation, string $provider): void
    {
        $feeAmount = $this->dec($feeCalculation['fee'] ?? 0);
        if (!($feeCalculation['success'] ?? false) || bccomp($feeAmount, '0.00', self::SCALE) <= 0) {
            return;
        }

        $wallet = Wallet::where('id', $transaction->wallet_id)->lockForUpdate()->first();
        if (!$wallet) {
            return;
        }

        $feeOldBalance = $this->dec($wallet->amount);
        // Guard against underflow on unsigned decimal wallet column
        if (bccomp($feeOldBalance, $feeAmount, self::SCALE) < 0) {
            Log::channel('korapay')->warning('Skipped KoraPay deposit fee: wallet balance lower than fee', [
                'transaction_id' => $transaction->id,
                'wallet_balance' => $feeOldBalance,
                'fee_amount'     => $feeAmount,
            ]);
            return;
        }

        $feeNewBalance = bcsub($feeOldBalance, $feeAmount, self::SCALE);
        $wallet->amount = $feeNewBalance;
        $wallet->save();

        $feeTransaction = TransactionLog::create([
            'user_id'               => $transaction->user_id,
            'wallet_id'             => $wallet->id,
            'type'                  => 'debit',
            'amount'                => $feeAmount,
            'image'                 => method_exists(Utility::class, 'getAppLogo') ? Utility::getAppLogo() : null,
            'category'              => 'charges',
            'transaction_reference' => 'fee:' . $transaction->transaction_reference,
            'service_type'          => 'transaction_fee',
            'amount_before'         => $feeOldBalance,
            'amount_after'          => $feeNewBalance,
            'status'                => 'successful',
            'provider'              => $provider,
            'channel'               => $provider,
            'currency'              => 'NGN',
            'description'           => 'Charges',
            'payload'               => json_encode([
                'parent_transaction_id' => $transaction->id,
                'fee_calculation'       => $feeCalculation,
                'processed_at'          => now(),
            ]),
        ]);

        PlatformFee::create([
            'transaction_id'   => $transaction->id,
            'user_id'          => $transaction->user_id,
            'fee_amount'       => $feeAmount,
            'fee_percentage'   => $feeCalculation['fee_percentage'] ?? 0,
            'provider'         => $provider,
            'transaction_type' => 'deposit',
        ]);

    }

    public function checkWalletTierLimit(User $user, float|string $newAmount = 0): array
    {
        try {
            $wallet = $user->wallet;
            if (!$wallet) {
                return ['success' => false, 'message' => 'User wallet not found', 'wallet_locked' => false];
            }

            $tier = $user->tier;
            if (!$tier) {
                return ['success' => false, 'message' => 'User tier not found', 'wallet_locked' => false];
            }

            $currentBalance = $this->dec($wallet->amount);
            $potentialBalance = bcadd($currentBalance, $this->dec($newAmount), self::SCALE);
            $tierWalletLimit = $tier->wallet_balance !== null ? $this->dec($tier->wallet_balance) : null;

            if ($tierWalletLimit === null) {
                return [
                    'success'           => true,
                    'message'           => 'No wallet limit set for tier',
                    'wallet_locked'     => false,
                    'current_balance'   => $currentBalance,
                    'potential_balance' => $potentialBalance,
                    'tier_limit'        => null,
                ];
            }

            if (bccomp($potentialBalance, $tierWalletLimit, self::SCALE) > 0) {
                $wallet->update([
                    'status'             => 'locked',
                    'has_exceeded_limit' => true,
                ]);

                $excess = bcsub($potentialBalance, $tierWalletLimit, self::SCALE);
                Log::channel('korapay')->warning('Wallet locked due to tier limit exceeded on KoraPay deposit', [
                    'user_id'           => $user->id,
                    'wallet_id'         => $wallet->id,
                    'tier_name'         => $tier->name,
                    'tier_limit'        => $tierWalletLimit,
                    'current_balance'   => $currentBalance,
                    'potential_balance' => $potentialBalance,
                    'excess_amount'     => $excess,
                ]);

                return [
                    'success'           => false,
                    'message'           => "Wallet locked: Balance exceeds {$tier->name} tier limit of ₦" . number_format((float) $tierWalletLimit, 2),
                    'wallet_locked'     => true,
                    'current_balance'   => $currentBalance,
                    'potential_balance' => $potentialBalance,
                    'tier_limit'        => $tierWalletLimit,
                    'excess_amount'     => $excess,
                ];
            }

            return [
                'success'           => true,
                'message'           => 'Wallet balance within tier limit',
                'wallet_locked'     => false,
                'current_balance'   => $currentBalance,
                'potential_balance' => $potentialBalance,
                'tier_limit'        => $tierWalletLimit,
                'remaining_limit'   => bcsub($tierWalletLimit, $potentialBalance, self::SCALE),
            ];
        } catch (\Throwable $e) {
            Log::channel('korapay')->error('Error checking wallet tier limit on KoraPay deposit', [
                'user_id' => $user->id ?? null,
                'error'   => $e->getMessage(),
            ]);

            return [
                'success'       => false,
                'message'       => 'Error checking wallet tier limit: ' . $e->getMessage(),
                'wallet_locked' => false,
            ];
        }
    }

    private function processReferralReward(User $referee, TransactionLog $transaction, float $amount): void
    {
        $referralFee = (float) Settings::get('referral_fee', 0);
        $minimumDeposit = (float) Settings::get('referral_minimum_deposit_amount', 0);

        if ($referralFee <= 0 || $amount < $minimumDeposit) {
            return;
        }

        try {
            $referral = Referral::where('referred_id', $referee->id)->first();
            if (!$referral) {
                return;
            }

            DB::transaction(function () use ($referral, $referee, $transaction, $amount, $referralFee) {
                $lockedReferral = Referral::where('id', $referral->id)->lockForUpdate()->first();
                if (!$lockedReferral) {
                    return;
                }

                if (
                    ReferralReward::where('referral_id', $lockedReferral->id)->lockForUpdate()->exists() ||
                    ReferralReward::where('transaction_id', $transaction->id)->lockForUpdate()->exists()
                ) {
                    return;
                }

                $referrer = User::find($lockedReferral->referrer_id);
                if (!$referrer || !$referrer->wallet) {
                    return;
                }

                $referrerWallet = Wallet::where('id', $referrer->wallet->id)->lockForUpdate()->first();
                if (!$referrerWallet) {
                    return;
                }

                $oldBalance = $this->dec($referrerWallet->amount);
                $feeDecimal = $this->dec($referralFee);
                $newBalance = bcadd($oldBalance, $feeDecimal, self::SCALE);

                $rewardTransaction = TransactionLog::create([
                    'user_id'               => $referrer->id,
                    'wallet_id'             => $referrerWallet->id,
                    'amount'                => $feeDecimal,
                    'amount_before'         => $oldBalance,
                    'amount_after'          => $newBalance,
                    'currency'              => 'NGN',
                    'description'           => "Referral bonus for {$referee->first_name} {$referee->last_name}'s first deposit",
                    'status'                => 'successful',
                    'type'                  => 'credit',
                    'category'              => 'referral_reward',
                    'service_type'          => 'referral_bonus',
                    'purpose'               => 'referral_reward',
                    'payable_type'          => Wallet::class,
                    'payable_id'            => $referrerWallet->id,
                    'provider'              => 'system',
                    'transaction_reference' => Utility::txRef('referral', 'system'),
                    'channel'               => 'referral_program',
                    'provider_response'     => [
                        'referral_id'            => $lockedReferral->id,
                        'referee_transaction_id' => $transaction->id,
                        'referee_deposit_amount' => $amount,
                        'note'                   => 'First eligible deposit reward',
                    ],
                ]);

                $referrerWallet->amount = $newBalance;
                $referrerWallet->save();

                try {
                    ReferralReward::create([
                        'referrer_id'            => $referrer->id,
                        'referee_id'             => $referee->id,
                        'referral_id'            => $lockedReferral->id,
                        'transaction_id'         => $transaction->id,
                        'reward_transaction_id'  => $rewardTransaction->id,
                        'reward_amount'          => $referralFee,
                        'referee_deposit_amount' => $amount,
                        'status'                 => 'paid',
                        'rewarded_at'            => now(),
                    ]);

                    $this->dispatchUserAlerts(
                        $referrer->id,
                        'Referral Bonus Received!',
                        "You've earned ₦" . number_format($referralFee, 2) . " referral bonus from {$referee->first_name}'s first deposit!",
                        ['category' => 'transaction', 'type' => 'referral_reward']
                    );
                } catch (QueryException $e) {
                    if (($e->errorInfo[1] ?? null) == 1062 || str_contains($e->getMessage(), 'Duplicate entry')) {
                        $referrerWallet->amount = $oldBalance;
                        $referrerWallet->save();
                        $rewardTransaction->update(['status' => 'failed']);
                        return;
                    }
                    throw $e;
                }
            });
        } catch (\Throwable $e) {
            Log::channel('korapay')->error('Error processing referral reward on KoraPay deposit', [
                'error'          => $e->getMessage(),
                'referee_id'     => $referee->id,
                'transaction_id' => $transaction->id,
            ]);
        }
    }

    private function dispatchUserAlerts(
        int $userId,
        string $title,
        string $message,
        array $options = [],
        ?Notification $notification = null
    ): void {
        try {
            $user = User::find($userId);
            if ($user) {
                event(new PushNotificationEvent($user, $title, $message, $options));
                if ($notification) {
                    $user->notify($notification);
                }
            }
        } catch (\Throwable $e) {
            Log::channel('korapay')->error('KoraPay user alert failed', [
                'user_id' => $userId,
                'error'   => $e->getMessage(),
            ]);
        }
    }

    private function dec(float|int|string|null $value): string
    {
        return number_format((float) ($value ?? 0), self::SCALE, '.', '');
    }
}
