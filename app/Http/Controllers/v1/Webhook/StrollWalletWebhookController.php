<?php

namespace App\Http\Controllers\v1\Webhook;

use App\Helpers\UsdtLogger;
use App\Helpers\VirtualLogger;
use App\Http\Controllers\Controller;
use App\Models\TransactionLog;
use App\Models\UsdtTransaction;
use App\Models\UsdtWallet;
use App\Models\User;
use App\Models\UserVirtualCard;
use App\Models\VirtualCard;
use App\Models\Wallet;
use App\Notifications\UsdtWalletCredited;
use App\Notifications\VirtualCardAccoutCreatedSucessfully;
use App\Notifications\VirtualCardTerminatedNotification;
use App\Notifications\VirtualCardTopupSuccessfulNotification;
use App\Notifications\VirtualCardWithdrawalFailedNotification;
use App\Notifications\VirtualCardWithdrawalSuccessfulNotification;
use App\Services\CardWebhookService;
use App\Services\StrollWalletSettlementService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class StrollWalletWebhookController extends Controller
{
    protected CardWebhookService $cardWebhookService;
    public StrollWalletSettlementService $revenue;

    public function __construct(CardWebhookService $cardWebhookService, StrollWalletSettlementService $revenue)
    {
        $this->cardWebhookService = $cardWebhookService;
        $this->revenue = $revenue;
    }

    /**
     * @throws \Throwable
     */
    public function handle(Request $request)
    {
        $payload = $request->all();
        VirtualLogger::log('Webhook received:', $payload);

        if (isset($payload['type']) && isset($payload['action']) && $payload['action'] === 'receive_usdt') {
            return $this->handleStrowalletWebhook($payload);
        }

        if (isset($payload['authorization.request'])) {
            return $this->handleNairaAuthorization($payload);
        }
        if (isset($payload['transaction.created'])) {
            return $this->handleNairaTransactionCreated($payload);
        }
        if (isset($payload['transaction.refund'])) {
            return $this->handleNairaTransactionRefund($payload);
        }

        $event = $payload['event'] ?? null;
        switch ($event) {
            case 'virtualcard.created.success':
            case 'virtualcard.created.complete':
                $this->handleCardCreated($payload);
                break;
            case 'virtualcard.topup.complete':
            case 'virtualcard.topup.success':
                $this->handleCardTopupSuccess($payload);
                break;

            case 'virtualcard.withdrawal.success':
                $this->handleWithdrawalSuccess($payload);
                break;
            case 'virtualcard.withdrawal.declined':
            case 'virtualcard.withdrawal.failed':
                $this->handleWithdrawalFailed($payload);
                break;
            case 'virtualcard.transaction.declined':
                $this->handleTransactionDeclined($payload);
                break;
            case 'virtualcard.transaction.crossborder':
                $this->handleCrossBorder($payload);
                break;
            case 'virtualcard.transaction.declined.terminated':
                $this->handleCardTerminated($payload);
                break;
            default:
                Log::warning("Unhandled event type", ['event' => $event, 'payload' => $payload]);
                break;
        }

        return response()->json(['status' => 'received'], 200);
    }

    /**
     * Handle Strowallet webhook for USDT transactions
     */
    private function handleStrowalletWebhook(array $payload)
    {
        UsdtLogger::log('Processing Strowallet Webhook:', $payload);

        if (($payload['type'] ?? null) !== 'credit') {
            return response()->json(['success' => false, 'message' => 'Not a credit transaction'], 200);
        }

        $address = $payload['address'] ?? null;
        $amount = $payload['amount'] ?? null;
        $hash = $payload['hash'] ?? null;
        $reference = $payload['reference'] ?? null;

        if (!$address || !$amount || !$hash) {
            return response()->json(['success' => false, 'message' => 'Invalid payload: missing address, amount, or hash'], 400);
        }

        try {
            return DB::transaction(function () use ($address, $amount, $hash, $reference, $payload) {
               # Idempotency Check: See if this transaction has already been processed.
                $existingTransaction = UsdtTransaction::where('hash', $hash)
                    ->orWhere(function ($query) use ($reference) {
                        if ($reference) {
                            $query->where('reference', $reference);
                        }
                    })
                    ->lockForUpdate()# Lock to prevent race conditions on check
                    ->first();

                if ($existingTransaction) {
                    UsdtLogger::log('Duplicate webhook skipped:', ['hash' => $hash, 'reference' => $reference]);
                    return response()->json(['success' => true, 'message' => 'Duplicate transaction ignored']);
                }

                $wallet = UsdtWallet::where('address', $address)->lockForUpdate()->first();

                if (!$wallet) {
                    UsdtLogger::log('Wallet not found for address:', ['address' => $address]);
                    return response()->json(['success' => false, 'message' => 'Wallet not found'], 404);
                }

               # Proceed with crediting the wallet
                $oldBalance = $wallet->balance;
                $wallet->balance = bcadd($wallet->balance, $amount, 8);
                $wallet->last_synced_at = now();
                $wallet->save();

               # Log the new transaction
                UsdtTransaction::create([
                    'usdt_wallet_id' => $wallet->id,
                    'hash'           => $hash,
                    'reference'      => $reference,
                    'type'           => $payload['type'],
                    'action'         => $payload['action'] ?? null,
                    'chain'          => $payload['chain'] ?? null,
                    'amount'         => $amount,
                    'amount_before'  => $oldBalance,
                    'amount_after'   => $wallet->balance,
                    'fees'           => $payload['fees'] ?? 0,
                    'channel'        => $payload['channel'] ?? null,
                    'description'    => $payload['description'] ?? null,
                    'confirmations'  => $payload['confirmations'] ?? null,
                ]);

               # Notify the user
                $this->notifyUserOfCredit($wallet->user, $amount, $oldBalance, $wallet->balance);

                return response()->json([
                    'success' => true,
                    'message' => 'Wallet credited successfully',
                    'data' => [
                        'wallet_id' => $wallet->id,
                        'new_balance' => $wallet->balance,
                    ]
                ], 200);

            });
        } catch (\Throwable $e) {
            Log::error('Strowallet webhook processing failed', [
                'error' => $e->getMessage(),
                'payload' => $payload,
            ]);
           # Return a server error to signal the webhook provider to retry
            return response()->json(['success' => false, 'message' => 'An internal error occurred.'], 500);
        }
    }

    /**
     * Notify user of USDT wallet credit
     */
    private function notifyUserOfCredit($user, $amount, $oldBalance, $newBalance)
    {
        try {
            $user->notify(new UsdtWalletCredited([
                'amount' => $amount,
                'old_balance' => $oldBalance,
                'new_balance' => $newBalance,
                'currency' => 'USDT',
            ]));

            UsdtLogger::log('User notification sent', [
                'user_id' => $user->id,
                'amount' => $amount,
                'new_balance' => $newBalance,
            ]);
        } catch (\Exception $e) {
            Log::error('Failed to send USDT credit notification', [
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    protected function handleNairaAuthorization(array $payload)
    {
        try {
            Log::info('Naira Card Authorization Request', ['payload' => $payload]);
            VirtualLogger::log('Naira Card Authorization Request:', $payload);

            $result = $this->cardWebhookService->handleAuthorization($payload);
            return response()->json($result, 200);
        } catch (\Exception $e) {
            Log::error('Naira Card Authorization Error', [
                'error' => $e->getMessage(),
                'payload' => $payload
            ]);
            return response()->json(['APPROVE' => 'NO', 'reason' => 'System error'], 200);
        }
    }

    protected function handleNairaTransactionCreated(array $payload)
    {
        try {
            Log::info('Naira Transaction Created', ['payload' => $payload]);
            VirtualLogger::log('Naira Transaction Created:', $payload);

            $result = $this->cardWebhookService->handleTransactionCreated($payload);
            return response()->json($result, 200);
        } catch (\Exception $e) {
            Log::error('Naira Transaction Created Error', [
                'error' => $e->getMessage(),
                'payload' => $payload
            ]);
            return response()->json(['success' => false, 'message' => 'Error processing transaction'], 200);
        }
    }

    protected function handleNairaTransactionRefund(array $payload)
    {
        try {
            Log::info('Naira Transaction Refund', ['payload' => $payload]);
            VirtualLogger::log('Naira Transaction Refund:', $payload);

            $result = $this->cardWebhookService->handleTransactionRefund($payload);
            return response()->json($result, 200);
        } catch (\Exception $e) {
            Log::error('Naira Transaction Refund Error', [
                'error' => $e->getMessage(),
                'payload' => $payload
            ]);
            return response()->json(['success' => false, 'message' => 'Error processing refund'], 200);
        }
    }
    protected function handleCardCreated(array $data): void
    {
        try {
            VirtualLogger::log('Virtual Card activation  verified successfully:', $data);
            $virtualCard = UserVirtualCard::where('card_id', $data['cardId'])->first();
            if (!$virtualCard) {
                VirtualLogger::log('Virtual card not found:', ['cardId' => $data['cardId']]);
                return;
            }
            $virtualCard->update([
                'status' =>  'successful',
                'reference'        => $data['reference'] ?? null,
                'card_status' => 'active',
                'api_response' => $data,
            ]);

            VirtualLogger::log('Virtual card updated successfully:', [
                'id' => $virtualCard->id,
                'status' => $virtualCard->status
            ]);
            $user = $virtualCard->user;
            if ($user) {
                $user->notify(new VirtualCardAccoutCreatedSucessfully($virtualCard));
                VirtualLogger::log('Notification sent to user:', ['user_id' => $user->id]);
            } else {
                VirtualLogger::log('No user found for virtual card:', [
                    'cardId' => $data['cardId'],
                    'virtual_card_id' => $virtualCard->id
                ]);
            }
        } catch (\Exception $e) {
            VirtualLogger::log('Error handling card created webhook:', [
                'error' => $e->getMessage(),
                'line' => $e->getLine(),
                'file' => $e->getFile(),
                'data' => $data
            ]);
        }
    }




    protected function handleCardTopupSuccess(array $data): void
    {
        try {
            VirtualLogger::log('Virtual Card top-up successful:', $data);
            $virtualCard = UserVirtualCard::where('card_id', $data['cardId'])->first();
            if (!$virtualCard) {
                VirtualLogger::log('Virtual card not found during top-up:', [
                    'cardId' => $data['cardId']
                ]);
                return;
            }

            # 2️ Update transaction log status from "pending" to "success"
            $transaction = TransactionLog::where('transaction_reference', $data['reference'])
                ->where('user_id', $virtualCard->user_id)
                ->first();

            if ($transaction) {
                # 2️ Idempotency check BEFORE mutating status so notifications still fire on first delivery
                if ($transaction->status === 'successful') {
                    VirtualLogger::log('Top-up already processed, skipping duplicate webhook:', [
                        'transaction_id' => $transaction->id,
                        'reference' => $data['reference'],
                        'cardId' => $data['cardId'],
                    ]);
                    return;
                }

                # 3️ Update transaction log status from "pending" to "successful"
                $transaction->update([
                    'status' => 'successful',
                    'metadata' => json_encode([
                        'webhook_id' => $data['id'] ?? null,
                        'completed_at' => now(),
                        'narrative' => $data['narrative'] ?? null,
                    ]),
                ]);

                VirtualLogger::log('Transaction log updated to success:', [
                    'transaction_id' => $transaction->id,
                    'reference' => $data['reference'],
                    'amount' => $data['amount'],
                ]);
            } else {
                VirtualLogger::log('Transaction log not found for reference:', [
                    'reference' => $data['reference'],
                    'cardId' => $data['cardId'],
                ]);
            }

            VirtualLogger::log('Virtual card top-up record updated successfully:', [
                'id' => $virtualCard->id,
                'status' => $virtualCard->status,
                'amount' => $data['amount'] ?? null,
            ]);

            $user = $virtualCard->user;

            if ($user) {
                $user->notify(new VirtualCardTopupSuccessfulNotification($virtualCard, $data['amount']));
                VirtualLogger::log('Top-up notification sent to user:', [
                    'user_id' => $user->id,
                    'card_id' => $virtualCard->card_id,
                    'amount' => $data['amount']
                ]);
            } else {
                VirtualLogger::log('No user found for virtual card during top-up:', [
                    'cardId' => $data['cardId'],
                    'virtual_card_id' => $virtualCard->id
                ]);
            }

        } catch (\Exception $e) {
            VirtualLogger::log('Error handling virtual card top-up webhook:', [
                'error' => $e->getMessage(),
                'line' => $e->getLine(),
                'file' => $e->getFile(),
                'data' => $data
            ]);
        }
    }


    protected function handleWithdrawalSuccess(array $data): void
    {
        $reference = $data['reference'] ?? null;
        $webhookId = $data['id'] ?? null;

        if (!$reference) {
            VirtualLogger::log('[WITHDRAWAL-WEBHOOK] Webhook received but missing transaction reference', [
                'webhook_id' => $webhookId,
            ]);
            return;
        }

        VirtualLogger::log('[WITHDRAWAL-WEBHOOK] Processing withdrawal webhook', [
            'reference'  => $reference,
            'webhook_id' => $webhookId,
        ]);

        $afterCommit = null;

        try {
            DB::transaction(function () use ($data, $reference, $webhookId, &$afterCommit) {
                $transaction = TransactionLog::where('transaction_reference', $reference)
                    ->where('category', 'virtual_card_withdrawal')
                    ->where('status', 'pending')
                    ->lockForUpdate()
                    ->first();

                if (!$transaction) {
                    VirtualLogger::log('[WITHDRAWAL-WEBHOOK] Transaction skipped: Not found or already processed', [
                        'reference'  => $reference,
                        'webhook_id' => $webhookId,
                    ]);
                    return;
                }

                $user     = User::find($transaction->user_id);
                $metadata = json_decode($transaction->metadata ?? '[]', true) ?: [];
                $fee      = (string) ($transaction->charges ?? '0');
                $currency = strtoupper($transaction->currency ?? 'NGN');

                VirtualLogger::log('[WITHDRAWAL-WEBHOOK] Pending transaction locked', [
                    'reference'      => $reference,
                    'transaction_id' => $transaction->id,
                    'currency'       => $currency,
                    'gross_amount'   => (string) $transaction->amount,
                    'fee'            => $fee,
                ]);

                if ($currency === 'NGN') {
                    $wallet = Wallet::where('user_id', $transaction->user_id)->lockForUpdate()->first();
                    if (!$wallet) {
                        throw new \RuntimeException("NGN wallet not found for transaction #{$transaction->id}");
                    }

                    # Use OUR stored NGN amounts, never the provider's USD amount
                    $netAmount = bcsub((string) $transaction->amount, $fee, 2);
                    if (bccomp($netAmount, '0.00', 2) < 0) {
                        $netAmount = '0.00';
                    }

                    $before = bcadd((string) $wallet->amount, '0', 2);
                    $wallet->amount = bcadd($before, $netAmount, 2);
                    $wallet->save();
                    $after = (string) $wallet->amount;

                    VirtualLogger::log('[WITHDRAWAL-WEBHOOK] NGN user wallet credited', [
                        'reference'    => $reference,
                        'net_credited' => $netAmount,
                    ]);

                    # In isolated SafeHaven sub-account mode (preferred_provider = safehaven, should_sweep = 0),
                    # disburse the net NGN proceeds from safehaven_revenue_account -> User's SafeHaven VA.
                    # Never sweep the fee OUT of the user's VA (fee was already netted from the withdrawal).
                    $preferredProvider = strtolower(trim((string) \App\Models\Settings::get('preferred_provider', '')));
                    $shouldAutoSweep = filter_var(\App\Models\Settings::get('should_sweep', false), FILTER_VALIDATE_BOOLEAN);

                    if ($preferredProvider === 'safehaven' && !$shouldAutoSweep && $user && bccomp($netAmount, '0.00', 2) > 0) {
                        $freshTx = $transaction;
                        $afterCommit = fn () => \App\Events\UserNgnDisbursementRequested::dispatch(
                            $user,
                            $freshTx,
                            $netAmount,
                            'virtual_card_withdrawal',
                            "Virtual Card NGN Withdrawal - {$reference}"
                        );
                    }
                } else {
                    # 1. Credited amount to the user comes strictly from the provider webhook payload
                    $netAmount = (string) ($data['credited'] ?? '0');

                    $platformFee = (string) ($transaction->charges ?? '0');

                    $credit = UsdtWallet::credit($transaction->user_id, $netAmount);
                    $before = $credit['before'];
                    $after  = $credit['after'];

                    VirtualLogger::log('[WITHDRAWAL-WEBHOOK] USDT user wallet credited', [
                        'reference'    => $reference,
                        'net_credited' => $netAmount,
                    ]);

                    # 3. If your platform charged a fee, sweep THAT specific fee into your revenue account
                    if (bccomp($platformFee, '0', 8) > 0) {
                        $afterCommit = fn () => $this->revenue->dispatchUsdtToNgnSweep($platformFee, $user, $transaction);
                    }
                }

                # Status change is what makes the credit idempotent
                $existingPayload = is_array($transaction->payload) ? $transaction->payload : [];
                $updates = [
                    'status'        => 'successful',
                    'amount_before' => $before,
                    'amount_after'  => $after,
                    'payload'       => array_merge($existingPayload, [
                        'webhook_id'      => $webhookId,
                        'completed_at'    => now()->toDateTimeString(),
                        'provider_amount' => (string) ($data['amount'] ?? ''),
                        'charges'         => $fee,
                        'net_credited'    => $netAmount,
                    ]),
                ];

                if ($currency === 'NGN') {
                    $updates['fee_sweep_status'] = 'skipped_no_fee';
                }

                $transaction->update($updates);

                VirtualLogger::log('[WITHDRAWAL-WEBHOOK] Transaction marked successful', [
                    'reference'      => $reference,
                    'transaction_id' => $transaction->id,
                ]);
            });
        } catch (\Throwable $e) {
            VirtualLogger::error('[WITHDRAWAL-WEBHOOK] Withdrawal processing failed', [
                'reference'  => $reference,
                'webhook_id' => $webhookId,
                'error'      => $e->getMessage(),
            ]);
            throw $e;   # let the controller return 5xx so the provider retries (safe now that it's idempotent)
        }

        # AFTER commit, isolated: a sweep failure can never undo or block the credit
        if ($afterCommit) {
            try {
                VirtualLogger::log('[WITHDRAWAL-WEBHOOK] Triggering post-commit revenue sweep', [
                    'reference' => $reference,
                ]);
                $afterCommit();
            } catch (\Throwable $e) {
                VirtualLogger::error('[WITHDRAWAL-WEBHOOK] Revenue sweep failed after withdrawal credit', [
                    'reference' => $reference,
                    'error'     => $e->getMessage(),
                ]);
            }
        }
    }
    protected function handleWithdrawalFailed(array $data): void
    {
        try {
            VirtualLogger::log('Virtual Card withdrawal failed:', $data);

           # Find the pending transaction
            $transaction = TransactionLog::where('transaction_reference', $data['reference'])
                ->where('category', 'virtual_card_withdrawal')
                ->where('status', 'pending')
                ->first();

            if (!$transaction) {
                VirtualLogger::log('Transaction not found for failed withdrawal webhook:', [
                    'reference' => $data['reference'] ?? 'N/A',
                ]);
                return;
            }

           # Update transaction to failed
            $transaction->update([
                'status' => 'failed',
                'metadata' => json_encode([
                    'webhook_id' => $data['id'] ?? null,
                    'failed_at' => now(),
                    'failure_reason' => $data['message'] ?? 'Withdrawal failed',
                ]),
            ]);

            VirtualLogger::log('Transaction marked as failed:', [
                'transaction_id' => $transaction->id,
                'reference' => $data['reference'],
            ]);

           # Notify user of failure
            $user = User::find($transaction->user_id);
            if ($user) {
                $user->notify(new VirtualCardWithdrawalFailedNotification([
                    'amount' => $data['amount'] ?? 0,
                    'reference' => $data['reference'],
                    'reason' => $data['message'] ?? 'Withdrawal failed',
                ]));
            }

        } catch (\Exception $e) {
            VirtualLogger::log('Error handling withdrawal failed webhook:', [
                'error' => $e->getMessage(),
                'data' => $data
            ]);
        }
    }

    protected function handleTransactionDeclined(array $data)
    {
       # Handle declined transaction
    }

    protected function handleCrossBorder(array $data)
    {
       # Log or sync fee-related data
    }

    protected function handleCardTerminated(array $data): void
    {
        try {
            VirtualLogger::log('Virtual Card termination webhook received:', $data);

            $virtualCard = UserVirtualCard::where('card_id', $data['cardId'])->first();

            if (!$virtualCard) {
                VirtualLogger::log('Virtual card not found during termination:', [
                    'cardId' => $data['cardId']
                ]);
                return;
            }

            # 1️⃣ Update the virtual card record as terminated
            $virtualCard->update([
                'status' => 'terminated',
                'balance' => $data['balanceBeforeTermination'] ?? $virtualCard->balance,
                'terminated_at' => now(),
            ]);

            VirtualLogger::log('Virtual card marked as terminated:', [
                'id' => $virtualCard->id,
                'card_id' => $virtualCard->card_id,
                'balance_before_termination' => $data['balanceBeforeTermination'] ?? null,
            ]);

            # 2️⃣ Update related transaction log, if one exists
            $transaction = TransactionLog::where('transaction_reference', $data['transactionReference'] ?? $data['reference'])
                ->where('user_id', $virtualCard->user_id)
                ->first();

            if ($transaction) {
                $transaction->update([
                    'status' => 'terminated',
                    'metadata' => json_encode([
                        'webhook_id' => $data['id'] ?? null,
                        'event' => $data['event'] ?? null,
                        'completed_at' => now(),
                        'balance_before_termination' => $data['balanceBeforeTermination'] ?? null,
                    ]),
                ]);

                VirtualLogger::log('Transaction log updated to terminated:', [
                    'transaction_id' => $transaction->id,
                    'reference' => $data['reference'] ?? null,
                    'transactionReference' => $data['transactionReference'] ?? null,
                ]);
            } else {
                VirtualLogger::log('Transaction log not found for termination reference:', [
                    'reference' => $data['reference'] ?? null,
                    'transactionReference' => $data['transactionReference'] ?? null,
                    'cardId' => $data['cardId'],
                ]);
            }

            # 3️⃣ Notify the user
            $user = $virtualCard->user;

            if ($user) {
                $user->notify(new VirtualCardTerminatedNotification($data));

                VirtualLogger::log('Termination notification sent to user:', [
                    'user_id' => $user->id,
                    'card_id' => $virtualCard->card_id,
                    'balance_before_termination' => $data['balanceBeforeTermination'] ?? null,
                ]);
            } else {
                VirtualLogger::log('No user found for virtual card during termination:', [
                    'cardId' => $data['cardId'],
                    'virtual_card_id' => $virtualCard->id,
                ]);
            }
        } catch (\Exception $e) {
            VirtualLogger::log('Error handling virtual card termination webhook:', [
                'error' => $e->getMessage(),
                'line' => $e->getLine(),
                'file' => $e->getFile(),
                'data' => $data,
            ]);
        }
    }
}
