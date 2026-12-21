<?php

namespace App\Http\Controllers\v1\Webhook;

use App\Events\PushNotificationEvent;
use App\Helpers\PaymentLogger;
use App\Helpers\Utility;
use App\Http\Controllers\Controller;
use App\Models\NombaTransaction;
use App\Models\PlatformFee;
use App\Models\Referral;
use App\Models\ReferralReward;
use App\Models\Settings;
use App\Models\TransactionFee;
use App\Models\TransactionLog;
use App\Models\User;
use App\Models\VirtualAccount;
use App\Models\Wallet;
use App\Notifications\NombaFundedWallet;
use App\Notifications\NombaPaymentFailed;
use App\Notifications\NombaPaymentReversed;
use App\Notifications\NombaPayoutFailed;
use App\Notifications\NombaPayoutRefunded;
use App\Notifications\NombaTransferSuccessful;
use App\Notifications\NombaVirtualAccountDepositNotification;
use App\Services\ActivityTracker;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

class NombaWebhookController extends Controller
{
    private const SUPPORTED_EVENTS = [
        'payment_success',
        'payout_success',
        'payment_failed',
        'payment_reversal',
        'payout_failed',
        'payout_refund'
    ];

    private const STATUS_MAP = [
        'payment_success' => 'success',
        'payout_success' => 'success',
        'payment_failed' => 'failed',
        'payment_reversal' => 'reversed',
        'payout_failed' => 'failed',
        'payout_refund' => 'refunded',
    ];

    const SIGNATURE_HEADER = 'nomba-signature';
    const TIMESTAMP_HEADER = 'nomba-timestamp';

    private const PROVIDER = 'nomba';
    private const INBOX_TABLE = 'payment_webhook_events';
    private const MAX_ATTEMPTS = 8;
    private const SCALE = 2;
    private const OPEN_STATES = ['pending', 'processing'];
    private const DEBITED_STATES = ['success', 'successful'];
    private const RETRY_LATER = 503;
    private const SETTLED_STATES = ['processed', 'needs_review', 'dead'];

    public function __construct(private ActivityTracker $tracker)
    {
    }

    /* ================================================================== *
     |  ENTRY POINT
     * ================================================================== */

    public function nombaWebhook(Request $request): Response
    {
        # 1. Authenticate BEFORE trusting or storing anything from the body
        if (!self::verifyNombaSignature($request)) {
            PaymentLogger::warning('Invalid Nomba webhook signature', [
                'ip' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);
            return response('Unauthorized', 401);
        }

        $payload = json_decode($request->getContent(), true);
        if (!is_array($payload)) {
            return response('Invalid payload structure', 400);
        }

        $eventType = $payload['event_type'] ?? null;
        $txId = data_get($payload, 'data.transaction.transactionId');

        PaymentLogger::log('Nomba webhook received', ['event_type' => $eventType, 'transaction_id' => $txId]);

        # 2. Ack unsupported/malformed payloads safely
        if (!in_array($eventType, self::SUPPORTED_EVENTS, true)) {
            PaymentLogger::log('Unsupported webhook event', ['event' => $eventType]);
            return response('Event not supported', 200);
        }

        if (!$txId) {
            PaymentLogger::error('Nomba webhook without transactionId', ['event' => $eventType]);
            return response('Missing transaction id', 200);
        }

        try {
            # 3. Durable store with unique event key (event_type + transactionId)
            $eventId = $this->ingestEvent($eventType, "{$eventType}:{$txId}", $payload);

            # 4. Process transactionally
            $result = $this->processInboxEvent($eventId);

            return response($result['status'], $result['http']);

        } catch (Throwable $e) {
            PaymentLogger::error('Nomba webhook failed before processing', ['error' => $e->getMessage()]);
            return response('Internal server error', 500);
        }
    }

    /* ================================================================== *
     |  INBOX (Idempotency & Retries)
     * ================================================================== */

    private function ingestEvent(string $eventType, string $eventKey, array $payload): int
    {
        DB::table(self::INBOX_TABLE)->insertOrIgnore([
            'provider' => self::PROVIDER,
            'event_key' => $eventKey,
            'event_type' => $eventType,
            'reference' => $this->getTransactionReference($payload),
            'request_id' => $payload['requestId'] ?? null,
            'payload' => json_encode($payload),
            'status' => 'received',
            'attempts' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return (int)DB::table(self::INBOX_TABLE)
            ->where('provider', self::PROVIDER)
            ->where('event_key', $eventKey)
            ->value('id');
    }

    private function processInboxEvent(int $eventId): array
    {
        try {
            $work = DB::transaction(function () use ($eventId) {
                $row = DB::table(self::INBOX_TABLE)->where('id', $eventId)->lockForUpdate()->first();

                if (!$row) {
                    throw new \RuntimeException("Webhook inbox row {$eventId} not found");
                }

                if (in_array($row->status, self::SETTLED_STATES, true)) {
                    return ['status' => 'duplicate_ignored', '_settled' => true];
                }

                $payload = json_decode($row->payload, true) ?: [];
                $work = $this->routeEvent($row->event_type, $payload);
                $review = ($work['status'] ?? '') === 'manual_review_required';

                DB::table(self::INBOX_TABLE)->where('id', $eventId)->update([
                    'status' => $review ? 'needs_review' : 'processed',
                    'result' => $work['status'] ?? 'success',
                    'attempts' => DB::raw('attempts + 1'),
                    'last_error' => null,
                    'next_retry_at' => null,
                    'last_attempt_at' => now(),
                    'processed_at' => now(),
                    'updated_at' => now(),
                ]);

                return $work;
            }, 3);

        } catch (Throwable $e) {
            return $this->recordInboxFailure($eventId, $e);
        }

        if (!empty($work['_settled'])) {
            return ['http' => 200, 'status' => 'duplicate_ignored'];
        }

        # Execute side effects strictly post-commit
        if (isset($work['after']) && is_callable($work['after'])) {
            try {
                ($work['after'])();
            } catch (Throwable $e) {
                PaymentLogger::error('Nomba post-commit side effect failed', [
                    'event_id' => $eventId,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return ['http' => 200, 'status' => (string)($work['status'] ?? 'success')];
    }

    private function recordInboxFailure(int $eventId, Throwable $e): array
    {
        $attempts = (int)DB::table(self::INBOX_TABLE)->where('id', $eventId)->value('attempts') + 1;
        $dead = $attempts >= self::MAX_ATTEMPTS;

        DB::table(self::INBOX_TABLE)->where('id', $eventId)->update([
            'status' => $dead ? 'dead' : 'failed',
            'attempts' => $attempts,
            'last_error' => mb_substr(get_class($e) . ': ' . $e->getMessage(), 0, 500),
            'last_attempt_at' => now(),
            'next_retry_at' => $dead ? null : now()->addSeconds(min(30 * (2 ** $attempts), 3600)),
            'updated_at' => now(),
        ]);

        PaymentLogger::error($dead ? 'Nomba webhook event DEAD' : 'Nomba webhook event failed, will retry', [
            'event_id' => $eventId,
            'attempts' => $attempts,
            'error' => $e->getMessage(),
        ]);

        return [
            'http' => $e->getCode() === self::RETRY_LATER ? 503 : 500,
            'status' => $dead ? 'dead' : 'retry_later',
        ];
    }

    public function reprocessStuck(int $limit = 200): int
    {
        $rows = DB::table(self::INBOX_TABLE)
            ->where('provider', self::PROVIDER)
            ->whereIn('status', ['received', 'failed'])
            ->where(fn($q) => $q->whereNull('next_retry_at')->orWhere('next_retry_at', '<=', now()))
            ->where('updated_at', '<', now()->subMinute())
            ->orderBy('id')
            ->limit($limit)
            ->pluck('id');

        foreach ($rows as $id) {
            $this->processInboxEvent((int)$id);
        }

        $stuck = DB::table(self::INBOX_TABLE)
            ->where('provider', self::PROVIDER)
            ->whereIn('status', ['needs_review', 'dead'])
            ->whereNull('alerted_at')
            ->get();

        foreach ($stuck as $row) {
            PaymentLogger::error('Nomba webhook needs attention', [
                'event_id' => $row->id, 'type' => $row->event_type, 'reference' => $row->reference,
                'status' => $row->status, 'result' => $row->result, 'error' => $row->last_error,
            ]);
            DB::table(self::INBOX_TABLE)->where('id', $row->id)->update(['alerted_at' => now()]);
        }

        return $rows->count();
    }

    public function replayEvent(int $eventId): array
    {
        $canReplay = DB::transaction(function () use ($eventId) {
            $row = DB::table(self::INBOX_TABLE)
                ->where('id', $eventId)
                ->where('provider', self::PROVIDER)
                ->lockForUpdate()
                ->first();

            if (!$row) {
                return false;
            }

            // Never replay an already processed event (prevents double credits / duplicate payouts)
            if ($row->status === 'processed') {
                return 'processed';
            }

            DB::table(self::INBOX_TABLE)->where('id', $eventId)->update([
                'status'        => 'failed',
                'attempts'      => 0,
                'next_retry_at' => null,
                'alerted_at'    => null,
                'updated_at'    => now(),
            ]);

            return true;
        });

        if ($canReplay === 'processed') {
            return ['http' => 200, 'status' => 'duplicate_ignored'];
        }

        if (!$canReplay) {
            return ['http' => 404, 'status' => 'not_found'];
        }

        return $this->processInboxEvent($eventId);
    }

    /* ================================================================== *
     |  ROUTING (Includes Reference Validation & Strict Signature Guards)
     * ================================================================== */


    private function routeEvent(string $eventType, array $data): array
    {
        $reference = $this->getTransactionReference($data);

        if (!$reference) {
            PaymentLogger::log('No reference found in webhook payload', ['event' => $eventType]);
            return ['status' => 'ignored_invalid_payload'];
        }

        # 🔒 SECURE REFERENCE LOOKUP & CROSS-VERIFICATION
        $signedTxId  = $data['data']['transaction']['transactionId'] ?? null;
        $orderRef    = $data['data']['order']['orderReference'] ?? null;
        $merchantRef = $data['data']['transaction']['merchantTxRef'] ?? null;

        // 1. Locate local record using candidate references across transaction_logs
        $txnId = TransactionLog::whereIn('transaction_reference', array_filter([$orderRef, $merchantRef]))
            ->where('provider', self::PROVIDER)
            ->value('id');

        // Fallback: Check nomba_transactions if signedTxId is provided
        if (!$txnId && $signedTxId) {
            $nombaRef = NombaTransaction::where('order_id', $signedTxId)
                ->orWhere('transaction_id', $signedTxId)
                ->value('merchant_tx_ref');

            if ($nombaRef) {
                $txnId = TransactionLog::where('transaction_reference', $nombaRef)
                    ->where('provider', self::PROVIDER)
                    ->value('id');
            }
        }

        $transaction = $txnId ? TransactionLog::whereKey($txnId)->lockForUpdate()->first() : null;

        if (!$transaction) {
            if ($eventType === 'payment_success' && $this::isVirtualAccountFunding($data)) {
                return $this->handleVirtualAccountFunding($data, $reference);
            }

            throw new \RuntimeException("Nomba {$eventType}: no local transaction for {$reference} yet", self::RETRY_LATER);
        }

        // 2. Cross-verify using NombaTransaction mapping table on forward events.
        //    Refund/reversal events may legitimately carry a new Nomba refund/reversal transactionId
        //    while referencing the original merchantTxRef / orderReference.
        if ($signedTxId && !in_array($eventType, ['payout_refund', 'payment_reversal'], true)) {
            $storedNombaId = NombaTransaction::where('reference', $transaction->transaction_reference)->value('order_id');

            if ($storedNombaId && $storedNombaId !== 'null' && $storedNombaId !== $signedTxId) {
                PaymentLogger::error('Mismatch between signed transactionId and local record', [
                    'local_id'           => $transaction->id,
                    'stored_provider_id' => $storedNombaId,
                    'webhook_signed_id'  => $signedTxId,
                ]);
                return ['status' => 'manual_review_required'];
            }
        }

        return match ($eventType) {
            'payment_success'  => $this->handlePaymentSuccess($transaction, $data),
            'payment_failed'   => $this->handlePaymentFailed($transaction, $data),
            'payment_reversal' => $this->handlePaymentReversal($transaction, $data),
            'payout_success'   => $this->handlePayoutSuccess($transaction, $data),
            'payout_failed'    => $this->handlePayoutFailed($transaction, $data),
            'payout_refund'    => $this->handlePayoutRefund($transaction, $data),
            default            => ['status' => 'ignored_unsupported_event'],
        };
    }

    /* ================================================================== *
     |  COLLECTIONS (Money IN)
     * ================================================================== */

    private function handlePaymentSuccess(TransactionLog $txn, array $data): array
    {
        if ($txn->status === 'successful') {
            return ['status' => 'duplicate_ignored'];
        }

        if (!in_array($txn->status, [...self::OPEN_STATES, 'failed'], true)) {
            return ['status' => 'stale_ignored'];
        }

        $amount = $this->dec($this->getTransactionAmount($data));

        if (bccomp($amount, $this->dec($txn->amount), self::SCALE) !== 0) {
            PaymentLogger::error('Nomba payment_success amount differs from recorded amount', [
                'transaction_id' => $txn->id, 'recorded' => $txn->amount, 'webhook' => $amount,
            ]);
            return ['status' => 'manual_review_required'];
        }

        if ($txn->type === 'credit') {
            $wallet = $this->lockWallet($txn->wallet_id);
            if (!$wallet) {
                throw new \RuntimeException("Wallet missing for transaction {$txn->id}", self::RETRY_LATER);
            }

            [$old, $new] = $this->applyDelta($wallet, $amount);
            $txn->amount_before = $old;
            $txn->amount_after = $new;
        }

        $txn->status = 'successful';
        $txn->provider_response = ($data);
        $txn->save();

        $this->syncNombaTransaction($txn, $data, 'success');
        $this->processFeeTransaction($txn, $this->calculateTransactionFee('nomba', 'deposit', $amount), 'nomba');

        return [
            'status' => 'success',
            'after' => function () use ($txn, $data, $amount) {
                $this->sendNotifications($txn->user, $txn, $data, 'wallet_funding_completed');
                $this->sendPushNotification(
                    $txn->user,
                    'Transaction Notification',
                    "Your account has been credited with ₦" . number_format((float)$amount, 2)
                );
            },
        ];
    }

    private function handlePaymentFailed(TransactionLog $txn, array $data): array
    {
        if ($txn->status === 'failed') {
            return ['status' => 'duplicate_ignored'];
        }

        if (!in_array($txn->status, self::OPEN_STATES, true)) {
            return ['status' => 'stale_ignored'];
        }

        $txn->update([
            'status' => 'failed',
            'provider_response' => ($data),
        ]);
        $this->syncNombaTransaction($txn, $data, 'failed');

        return [
            'status' => 'success',
            'after' => function () use ($txn, $data) {
                $this->sendNotifications($txn->user, $txn, $data, 'payment_failed');
                $this->sendPushNotification(
                    $txn->user,
                    'Transaction Failed',
                    "Your payment of ₦" . number_format((float)$txn->amount, 2) . " could not be processed"
                );
            },
        ];
    }

    private function handlePaymentReversal(TransactionLog $txn, array $data): array
    {
        if ($txn->status === 'reversed') {
            return ['status' => 'duplicate_ignored'];
        }
        if ($txn->status === 'refunded') {
            return ['status' => 'stale_ignored'];
        }

        $amount = $this->dec($this->getTransactionAmount($data));

        if ($txn->status === 'successful' && $txn->type === 'credit') {
            $recorded = $this->dec($txn->amount);

            if (bccomp($amount, $recorded, self::SCALE) !== 0) {
                return ['status' => 'manual_review_required'];
            }

            $wallet = $this->lockWallet($txn->wallet_id);
            if (!$wallet) {
                throw new \RuntimeException("Wallet missing for reversal on transaction {$txn->id}", self::RETRY_LATER);
            }

            if (bccomp($this->dec($wallet->amount), $recorded, self::SCALE) < 0) {
                PaymentLogger::error('Insufficient balance for reversal', [
                    'transaction_id' => $txn->id,
                    'wallet_balance' => $wallet->amount,
                    'reversal_amount' => $recorded,
                ]);
                return ['status' => 'manual_review_required'];
            }

            [$old, $new] = $this->applyDelta($wallet, '-' . $recorded);
            $this->recordAdjustment($txn, $wallet, 'debit', 'payment_reversal', $recorded, $old, $new, 'reversed payment');
        }

        $txn->update([
            'status' => 'reversed',
            'provider_response' => ($data),
        ]);
        $this->syncNombaTransaction($txn, $data, 'reversed');

        return [
            'status' => 'success',
            'after' => function () use ($txn, $data, $amount) {
                $this->sendNotifications($txn->user, $txn, $data, 'payment_reversed');
                $this->sendPushNotification(
                    $txn->user,
                    'Payment Reversed',
                    "Your payment of ₦" . number_format((float)$amount, 2) . " has been reversed"
                );
            },
        ];
    }

    /* ================================================================== *
     |  PAYOUTS (Money OUT)
     * ================================================================== */

    private function handlePayoutSuccess(TransactionLog $txn, array $data): array
    {
        if (in_array($txn->status, self::DEBITED_STATES, true)) {
            return ['status' => 'duplicate_ignored'];
        }
        if ($txn->status === 'refunded') {
            return ['status' => 'stale_ignored'];
        }
        if (!empty($this->payloadOf($txn)['lock_released'])) {
            PaymentLogger::error('Nomba payout_success arrived after lock was already released', [
                'transaction_id' => $txn->id,
                'reference'      => $txn->transaction_reference,
            ]);
            return ['status' => 'manual_review_required'];
        }

        if ($txn->type === 'debit') {
            $wallet = $this->lockWallet($txn->wallet_id);
            if (!$wallet) {
                throw new \RuntimeException("Wallet missing for payout settlement on transaction {$txn->id}", self::RETRY_LATER);
            }

            $total = $this->payoutTotal($txn);
            $amount = $this->dec($txn->amount);
            $fee = bcsub($total, $amount, self::SCALE);

            [$old, $new] = $this->settleLockedDebit($wallet, $total);

            $txn->amount_before = $old;
            $txn->amount_after = bcsub($old, $amount, self::SCALE);
        }

        $txn->status = 'successful';
        $txn->provider_response = ($data);
        $txn->save();
        $this->syncNombaTransaction($txn, $data, 'success');

        if (isset($fee) && bccomp($fee, '0', self::SCALE) > 0) {
            $this->createCompletedFeeTransaction(
                $txn->user,
                $txn,
                $fee,
                'fee:' . $txn->transaction_reference,
                ['success' => true, 'fee' => $fee, 'fee_percentage' => 0, 'fee_type' => 'flat'],
                'nomba',
                $txn->amount_after,
                $new
            );
        }

        return [
            'status' => 'success',
            'after' => function () use ($txn, $data) {
                $this->sendNotifications($txn->user, $txn, $data, 'external_bank_transfer_completed');

                $amount = number_format((float)$txn->amount, 2);
                $recipient = $data['data']['customer']['recipientName'] ?? 'recipient';
                $this->sendPushNotification(
                    $txn->user,
                    'Transaction Notification',
                    "₦{$amount} successfully sent to {$recipient}"
                );
            },
        ];
    }

    private function handlePayoutFailed(TransactionLog $txn, array $data): array
    {
        if ($txn->status === 'failed') {
            return ['status' => 'duplicate_ignored'];
        }
        if (!in_array($txn->status, self::OPEN_STATES, true)) {
            return ['status' => 'stale_ignored'];
        }

        $txn->update([
            'status' => 'failed',
            'provider_response' => ($data),
            'reason' => $data['data']['transaction']['failureReason'] ?? 'Payout failed',
        ]);
        $this->syncNombaTransaction($txn, $data, 'failed');

        return [
            'status' => 'success',
            'after' => function () use ($txn, $data) {
                $this->sendNotifications($txn->user, $txn, $data, 'payout_failed');
                $this->sendPushNotification(
                    $txn->user,
                    'Transfer Failed',
                    "Your transfer of ₦" . number_format((float)$txn->amount, 2) . " could not be processed. Your refund is being processed."
                );
            },
        ];
    }

    private function handlePayoutRefund(TransactionLog $txn, array $data): array
    {
        if ($txn->status === 'refunded') {
            return ['status' => 'duplicate_ignored'];
        }

        if ($txn->type !== 'debit') {
            return ['status' => 'manual_review_required'];
        }

        if (!empty($this->payloadOf($txn)['lock_released'])) {
            return ['status' => 'manual_review_required'];
        }

        $refund = $this->payoutTotal($txn);

        if (bccomp($this->dec($this->getTransactionAmount($data)), $this->dec($txn->amount), self::SCALE) !== 0) {
            PaymentLogger::error('Nomba payout_refund amount differs from recorded amount', [
                'transaction_id' => $txn->id,
                'recorded' => $txn->amount,
                'webhook' => $this->getTransactionAmount($data),
            ]);
            return ['status' => 'manual_review_required'];
        }

        $wallet = $this->lockWallet($txn->wallet_id);
        if (!$wallet) {
            throw new \RuntimeException("Wallet missing for payout refund on transaction {$txn->id}", self::RETRY_LATER);
        }

        if (in_array($txn->status, self::DEBITED_STATES, true)) {
            [$old, $new] = $this->applyDelta($wallet, $refund);
            $this->recordAdjustment($txn, $wallet, 'credit', 'payout_refund', $refund, $old, $new, 'payout refund');
        } else {
            $this->releaseLock($wallet, $refund);
        }

        $txn->update([
            'status' => 'refunded',
            'provider_response' => ($data),
            'reason' => $data['data']['transaction']['refundReason'] ?? 'Payout refunded',
        ]);
        $this->syncNombaTransaction($txn, $data, 'refunded');

        return [
            'status' => 'success',
            'after' => function () use ($txn, $data, $refund) {
                $this->sendNotifications($txn->user, $txn, $data, 'payout_refunded');
                $this->sendPushNotification(
                    $txn->user,
                    'Transfer Refunded',
                    "Your transfer of ₦" . number_format((float)$refund, 2) . " has been refunded to your wallet"
                );
            },
        ];
    }

    /* ================================================================== *
     |  VIRTUAL ACCOUNT FUNDING
     * ================================================================== */

    private function handleVirtualAccountFunding(array $data, string $reference): array
    {
        $amount = $this->dec($this->getTransactionAmount($data));
        if (bccomp($amount, '0', self::SCALE) <= 0) {
            return ['status' => 'ignored_invalid_payload'];
        }

        $vaReference = (string) ($data['data']['transaction']['transactionId'] ?? $reference);

        // Secondary pessimistic deduplication guard on transaction_logs (independent of inbox table)
        $existingVaTx = TransactionLog::where('provider', self::PROVIDER)
            ->where('transaction_reference', $vaReference)
            ->lockForUpdate()
            ->first();

        if ($existingVaTx) {
            PaymentLogger::log('Nomba virtual account deposit ignored: already credited in transaction_logs', [
                'reference'      => $vaReference,
                'transaction_id' => $existingVaTx->id,
            ]);
            return ['status' => 'duplicate_ignored'];
        }

        $customerEmail = $data['data']['order']['customerEmail'] ?? null;
        $alias = $data['data']['transaction']['aliasAccountNumber'] ?? null;
        $user = null;

        if (!$customerEmail && $alias) {
            $user = VirtualAccount::where('account_number', $alias)->first()?->user;
        } elseif ($customerEmail) {
            $user = User::where('email', $customerEmail)->first();
        }

        if (!$user || !$user->wallet) {
            PaymentLogger::error('Nomba virtual account deposit cannot be attributed to a user/wallet', [
                'alias' => $alias,
                'customer_email' => $customerEmail,
                'reference' => $vaReference,
                'amount' => $amount,
            ]);
            return ['status' => 'manual_review_required'];
        }

        $wallet = $this->lockWallet($user->wallet->id);
        $user->setRelation('wallet', $wallet);

        $feeCalculation = $this->calculateTransactionFee('nomba', 'deposit', $amount);
        $tierCheck = $this->checkWalletTierLimit($user, $amount);

        try {
            [$old, $new] = $this->applyDelta($wallet, $amount);

            $transaction = TransactionLog::create([
                'user_id' => $user->id,
                'wallet_id' => $wallet->id,
                'amount' => $amount,
                'amount_before' => $old,
                'amount_after' => $new,
                'currency' => $this->getCurrency($data),
                'description' => 'Received from ' . ($data['data']['customer']['senderName'] ?? 'External source'),
                'status' => 'successful',
                'type' => 'credit',
                'category' => 'external_bank_deposit',
                'service_type' => 'external_bank_deposit',
                'purpose' => 'wallet_funding',
                'payable_type' => 'App\\Models\\Wallet',
                'payable_id' => $wallet->id,
                'provider' => 'nomba',
                'image' => Utility::getBankLogoByCode($data['data']['customer']['bankCode'] ?? null),
                'transaction_reference' => $vaReference,
                'channel' => $this->getPaymentMethod($data),
                'provider_response' => ([
                    'data' => $data,
                    'tier_check_result' => $tierCheck,
                ]),
            ]);
        } catch (UniqueConstraintViolationException $e) {
            return ['status' => 'duplicate_ignored'];
        }

        $this->createNombaTransaction($transaction, $data);

        $wallet->refresh();
        $postCreditTierCheck = $this->checkWalletTierLimit($user, 0);

        PaymentLogger::log('Virtual account funded successfully', [
            'transaction_id' => $transaction->id,
            'user_id' => $user->id,
            'amount' => $amount,
            'pre_credit_tier_check' => $tierCheck,
            'post_credit_tier_check' => $postCreditTierCheck,
        ]);

        $this->processFeeTransaction($transaction, $feeCalculation, 'nomba');

        if (Settings::get('referral_status', 'inactive') === 'active') {
            $this->processReferralReward($user, $transaction, (float)$amount);
        }

        $sender = $data['data']['customer']['senderName'] ?? $data['data']['customer']['billerId'] ?? 'Someone';

        return [
            'status' => 'success',
            'after' => function () use ($user, $transaction, $data, $sender, $amount) {
                $this->sendNotifications($user, $transaction, $data, 'virtual_account_funding_completed');
                $this->sendPushNotification(
                    $user,
                    'Transaction Notification',
                    "{$sender} just sent you ₦" . number_format((float)$amount, 2)
                );
            },
        ];
    }

    /* ================================================================== *
     |  MONEY + RECORD HELPERS
     * ================================================================== */

    private function lockWallet($walletId): ?Wallet
    {
        return $walletId ? Wallet::where('id', $walletId)->lockForUpdate()->first() : null;
    }

    private function applyDelta(Wallet $wallet, string $delta): array
    {
        $old = $this->dec(Wallet::where('id', $wallet->id)->lockForUpdate()->value('amount'));
        Wallet::where('id', $wallet->id)->increment('amount', $delta);
        $new = $this->dec(Wallet::where('id', $wallet->id)->lockForUpdate()->value('amount'));

        return [$old, $new];
    }

    private function settleLockedDebit(Wallet $wallet, string $total): array
    {
        $old = $this->dec(Wallet::where('id', $wallet->id)->lockForUpdate()->value('amount'));

        $affected = DB::update(
            'UPDATE wallets SET amount = amount - ?, locked_amount = locked_amount - ?, updated_at = ? WHERE id = ? AND amount >= ? AND locked_amount >= ?',
            [$total, $total, now(), $wallet->id, $total, $total]
        );

        if ($affected === 0) {
            throw new \RuntimeException("Inconsistent wallet state: cannot settle {$total} for wallet {$wallet->id}");
        }

        $new = $this->dec(Wallet::where('id', $wallet->id)->lockForUpdate()->value('amount'));

        return [$old, $new];
    }

    private function releaseLock(Wallet $wallet, string $total): void
    {
        $affected = Wallet::where('id', $wallet->id)
            ->where('locked_amount', '>=', $total)
            ->decrement('locked_amount', $total);

        if ($affected === 0) {
            throw new \RuntimeException("Inconsistent wallet state: cannot release {$total} lock for wallet {$wallet->id}");
        }
    }

    private function payoutTotal(TransactionLog $txn): string
    {
        return $this->dec($this->payloadOf($txn)['total'] ?? $txn->amount);
    }

    private function payloadOf(TransactionLog $txn): array
    {
        $payload = $txn->payload;

        return is_array($payload) ? $payload : (json_decode((string)$payload, true) ?: []);
    }

    private function dec(mixed $v): string
    {
        if ($v === null || $v === '') {
            return '0.00';
        }
        if (is_int($v) || is_float($v)) {
            $v = number_format((float)$v, self::SCALE, '.', '');
        }
        $v = (string)$v;

        return preg_match('/^-?\d+(\.\d+)?$/', $v) ? bcadd($v, '0', self::SCALE) : '0.00';
    }

    private function paidAt(array $data): Carbon
    {
        $time = data_get($data, 'data.transaction.time');
        return $time ? Carbon::parse($time) : now();
    }

    private function recordAdjustment(
        TransactionLog $original,
        Wallet         $wallet,
        string         $type,
        string         $serviceType,
        string         $amount,
        string         $old,
        string         $new,
        string         $description
    ): void {
        TransactionLog::create([
            'user_id' => $original->user_id,
            'wallet_id' => $wallet->id,
            'type' => $type,
            'category' => $type === 'credit' ? 'refund' : 'reversal',
            'image' => Utility::getAppLogo(),
            'amount' => $amount,
            'transaction_reference' => "{$serviceType}:{$original->transaction_reference}",
            'service_type' => $serviceType,
            'amount_before' => $old,
            'amount_after' => $new,
            'status' => 'successful',
            'provider' => 'system',
            'channel' => 'internal',
            'currency' => 'NGN',
            'description' => $description,
            'payload' => json_encode([
                'source' => 'nomba_webhook',
                'original_transaction_id' => $original->id,
                'provider' => 'system',
                'channel' => 'internal',
            ]),
        ]);
    }

    private function syncNombaTransaction(TransactionLog $txn, array $data, string $status): NombaTransaction
    {
        $signedTxId = $data['data']['transaction']['transactionId'] ?? null;

        $rowId = NombaTransaction::where('reference', $txn->transaction_reference)
            ->when($signedTxId, fn($q) => $q->orWhere('transaction_id', $signedTxId)->orWhere('order_id', $signedTxId))
            ->value('id');

        $row = $rowId ? NombaTransaction::whereKey($rowId)->lockForUpdate()->first() : null;

        if (!$row) {
            return $this->createNombaTransaction($txn, $data);
        }

        $preserveExistingId = in_array($data['event_type'] ?? '', ['payout_refund', 'payment_reversal'], true)
            && !empty($row->order_id)
            && $row->order_id !== $row->reference;

        $row->update([
            'transaction_id' => $preserveExistingId ? $row->transaction_id : ($signedTxId ?? $row->transaction_id),
            'order_id'       => $preserveExistingId ? $row->order_id : ($signedTxId ?? $row->order_id),
            'status'         => $status,
            'event_type'     => $data['event_type'],
            'request_id'     => $data['requestId'] ?? $row->request_id,
            'metadata'       => json_encode($data),
        ]);

        return $row;
    }
    /* ================================================================== *
     |  PAYLOAD HELPERS & CHANNEL MAPPER
     * ================================================================== */

    private function getTransactionReference(array $data): ?string
    {
        return match ($data['event_type'] ?? null) {
            'payment_success' => $data['data']['order']['orderReference']
                ?? $data['data']['transaction']['merchantTxRef']
                ?? $data['data']['transaction']['transactionId']
                ?? null,
            'payout_success', 'payout_failed', 'payout_refund' => $data['data']['transaction']['merchantTxRef']
                ?? $data['data']['transaction']['transactionId']
                ?? null,
            default => $data['data']['transaction']['transactionId']
                ?? $data['data']['transaction']['merchantTxRef']
                ?? null
        };
    }

    private function getOrderId(array $data): ?string
    {
        return match ($data['event_type']) {
            'payment_success' => $data['data']['order']['orderId']
                ?? $data['data']['transaction']['transactionId']
                ?? null,

            'payout_success', 'payout_refund' => $data['data']['transaction']['transactionId'] ?? null,
            default => $data['data']['order']['orderId']
                ?? $data['data']['transaction']['transactionId']
                ?? $data['data']['id']
                ?? null
        };
    }

    private function getTransactionAmount(array $data): float
    {
        return $data['data']['transaction']['transactionAmount'] ??
            $data['data']['order']['amount']
            ?? 0;
    }

    private function getCurrency(array $data): string
    {
        return $data['data']['order']['currency']
            ?? $data['data']['order']['cardCurrency']
            ?? 'NGN';
    }

    /**
     * Maps Nomba multi-channel payment method identifiers accurately based on documentation.
     */
    private function getPaymentMethod(array $data): ?string
    {
        $method = $data['data']['order']['paymentMethod'] ?? null;

        if ($method) {
            return match ($method) {
                'pay_with_stripe_card' => 'international_card',
                'Pay With Volume'       => 'pay_by_bank',
                'card_payment'          => 'card_payment',
                default                 => $method,
            };
        }

        if (isset($data['data']['transaction']['type'])) {
            return match ($data['data']['transaction']['type']) {
                'vact_transfer'    => 'virtual_account',
                'transfer'         => 'bank_transfer',
                'online_checkout'  => 'card_payment',
                default            => $data['data']['transaction']['type'],
            };
        }

        return $data['event_type'] === 'payout_success' ? 'bank_transfer' : null;
    }

    /**
     * 🚨 FIX: Removed 'card_payment' to prevent online checkout cards from triggering VA deposit logic.
     */
    private function isVirtualAccountFunding(array $data): bool
    {
        if (($data['event_type'] ?? '') !== 'payment_success') {
            return false;
        }

        $type = $data['data']['transaction']['type'] ?? null;
        $paymentMethod = $data['data']['order']['paymentMethod'] ?? null;

        return $type === 'vact_transfer'
            || $type === 'bank_transfer'
            || $paymentMethod === 'virtual_account'
            || $paymentMethod === 'bank_transfer';
    }

    private function createNombaTransaction(TransactionLog $transaction, array $data): NombaTransaction
    {
        return NombaTransaction::create([
            'transaction_id' => $data['data']['transaction']['transactionId'] ?? null,
            'event_type' => $data['event_type'],
            'request_id' => $data['requestId'] ?? null,
            'reference' => $this->getTransactionReference($data),
            'order_id' => $this->getOrderId($data),
            'merchant_tx_ref' => $data['data']['transaction']['merchantTxRef'] ?? null,
            'amount' => $this->getTransactionAmount($data),
            'fee' => $data['data']['transaction']['fee'] ?? 0,
            'currency' => $this->getCurrency($data),
            'payment_method' => $this->getPaymentMethod($data),
            'channel' => $data['data']['transaction']['originatingFrom'] ?? 'web',
            'transaction_type' => $data['data']['transaction']['type'] ?? 'unknown',
            'status' => self::STATUS_MAP[$data['event_type']] ?? 'pending',
//            'paid_at' => isset($data['data']['transaction']['time'])
//                ? Carbon::parse($data['data']['transaction']['time']) : now(),
            'card_type' => $data['data']['tokenizedCardData']['cardType'] ?? null,
            'card_last4' => $data['data']['order']['cardLast4Digits']
                ?? substr($data['data']['tokenizedCardData']['cardPan'] ?? '', -4)
                    ?? null,
            'card_issuer' => $data['data']['transaction']['cardIssuer'] ?? null,
            'tokenized_card_data' => isset($data['data']['tokenizedCardData'])
                ? json_encode($data['data']['tokenizedCardData']) : null,
            'wallet_id' => $data['data']['merchant']['walletId'] ?? null,
            'merchant_user_id' => $data['data']['merchant']['userId'] ?? null,
            'wallet_balance' => $data['data']['merchant']['walletBalance'] ?? null,
            'customer_email' => $data['data']['order']['customerEmail'] ?? null,
            'customer_id' => $data['data']['order']['customerId']
                ?? $data['data']['customer']['accountNumber'] ?? null,
            'customer_data' => isset($data['data']['customer'])
                ? json_encode($data['data']['customer']) : null,
            'metadata' => json_encode($data),
            'user_id' => $transaction->user_id,
        ]);
    }

    /* ================================================================== *
     |  NOTIFICATIONS / TRACKING
     * ================================================================== */

    private function sendNotifications($user, TransactionLog $transaction, array $data, string $eventType): void
    {
        if (!$user) return;

        try {
            match ($eventType) {
                'wallet_funding_completed' => $user->notify(new NombaFundedWallet($transaction, $data)),
                'virtual_account_funding_completed' => $user->notify(new NombaVirtualAccountDepositNotification($transaction, $data)),
                'external_bank_transfer_completed' => $user->notify(new NombaTransferSuccessful($transaction, $data)),
                'payment_failed' => $user->notify(new NombaPaymentFailed($transaction, $data)),
                'payment_reversed' => $user->notify(new NombaPaymentReversed($transaction, $data)),
                'payout_failed' => $user->notify(new NombaPayoutFailed($transaction, $data)),
                'payout_refunded' => $user->notify(new NombaPayoutRefunded($transaction, $data)),
                default => null
            };

            $this->trackWebhookEvent($eventType, $transaction, $data);
        } catch (\Exception $e) {
            PaymentLogger::error('Nomba webhook Notification sending failed', [
                'error' => Utility::getExceptionDetails($e)
            ]);
        }
    }

    private function sendPushNotification($user, string $title, string $message): void
    {
        if (!$user) return;

        try {
            $options = ['category' => 'transaction'];
            event(new PushNotificationEvent($user, $title, $message, $options));
            PaymentLogger::log("Push notification sent", ['user_id' => $user->id]);
        } catch (\Throwable $e) {
            PaymentLogger::error("Push notification failed", [
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function trackWebhookEvent(string $eventType, TransactionLog $transaction, array $webhookData): void
    {
        try {
            $trackingData = [
                'user_id' => $transaction->user_id,
                'transaction_id' => $transaction->id,
                'amount' => $transaction->amount,
                'provider' => 'nomba',
                'reference' => $this->getTransactionReference($webhookData),
                'status' => $transaction->status,
                'webhook_event' => $webhookData['event_type'],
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

    /* ================================================================== *
     |  FEES / TIER LIMIT / REFERRAL
     * ================================================================== */

    private function processFeeTransaction($transaction, $feeCalculation, $provider)
    {
        if (!$feeCalculation['success'] || $feeCalculation['fee'] <= 0) {
            return null;
        }

        $wallet = $this->lockWallet($transaction->wallet_id);
        if (!$wallet) {
            throw new \RuntimeException("Wallet missing for fee on transaction {$transaction->id}", self::RETRY_LATER);
        }

        [$feeOldBalance, $feeNewBalance] = $this->applyDelta($wallet, '-' . $this->dec($feeCalculation['fee']));

        $feeTransaction = $this->createCompletedFeeTransaction(
            $transaction->user,
            $transaction,
            $feeCalculation['fee'],
            'fee:' . $transaction->transaction_reference,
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

    private function createCompletedFeeTransaction($user, $mainTransaction, $feeAmount, $reference, $feeCalculation, $provider, $balanceBefore, $balanceAfter)
    {
        $feeTransaction = TransactionLog::create([
            'user_id' => $user->id,
            'wallet_id' => $user->wallet->id,
            'type' => 'debit',
            'amount' => $feeAmount,
            'image' => Utility::getAppLogo(),
            'category' => 'charges',
            'transaction_reference' => $reference,
            'service_type' => 'transaction_fee',
            'amount_before' => $balanceBefore,
            'amount_after' => $balanceAfter,
            'status' => 'successful',
            'provider' => $provider,
            'channel' => $provider,
            'currency' => "NGN",
            'description' => "Charges",
            'payload' => json_encode([
                'parent_transaction_id' => $mainTransaction->id,
                'fee_calculation' => $feeCalculation,
                'processed_at' => now(),
            ]),
        ]);

        PlatformFee::create([
            'transaction_id' => $mainTransaction->id,
            'user_id' => $user->id,
            'fee_amount' => $feeAmount,
            'fee_percentage' => $feeCalculation['fee_percentage'] ?? 0,
            'provider' => $provider,
            'transaction_type' => $this->getTransactionType($mainTransaction),
        ]);

        return $feeTransaction;
    }

    private function getTransactionType($transaction): string
    {
        $typeMapping = [
            'deposit' => 'deposit',
            'transfer' => 'transfer',
            'withdrawal' => 'withdrawal',
            'payment' => 'payment',
        ];

        return $typeMapping[$transaction->category] ?? 'other';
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
                return [
                    'success' => true,
                    'message' => "No fee structure configured for {$provider} {$type} - proceeding with zero fee",
                    'fee' => 0,
                    'fee_percentage' => 0,
                    'fee_rule_id' => null,
                ];
            }

            return [
                'success' => true,
                'message' => 'Fee calculated successfully',
                'fee' => (float)$feeRule->fee,
                'fee_percentage' => $feeRule->fee,
                'fee_rule_id' => $feeRule->id,
                'amount_range' => [
                    'min' => $feeRule->min,
                    'max' => $feeRule->max,
                ],
            ];
        } catch (\Exception $e) {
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

    private function checkWalletTierLimit($user, $newAmount = 0)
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

            if (is_null($tierWalletLimit)) {
                return [
                    'success' => true,
                    'message' => 'No wallet limit set for tier',
                    'wallet_locked' => false,
                    'current_balance' => $currentBalance,
                    'potential_balance' => $potentialBalance,
                    'tier_limit' => null
                ];
            }

            if (bccomp($potentialBalance, $tierWalletLimit, self::SCALE) > 0) {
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
                    'excess_amount' => bcsub($potentialBalance, $tierWalletLimit, self::SCALE)
                ]);

                return [
                    'success' => false,
                    'message' => "Wallet locked: Balance exceeds {$tier->name} tier limit of ₦" . number_format($tierWalletLimit, 2),
                    'wallet_locked' => true,
                    'current_balance' => $currentBalance,
                    'potential_balance' => $potentialBalance,
                    'tier_limit' => $tierWalletLimit,
                    'excess_amount' => bcsub($potentialBalance, $tierWalletLimit, self::SCALE)
                ];
            }

            return [
                'success' => true,
                'message' => 'Wallet balance within tier limit',
                'wallet_locked' => false,
                'current_balance' => $currentBalance,
                'potential_balance' => $potentialBalance,
                'tier_limit' => $tierWalletLimit,
                'remaining_limit' => bcsub($tierWalletLimit, $potentialBalance, self::SCALE)
            ];

        } catch (\Exception $e) {
            PaymentLogger::log('Error checking wallet tier limit', [
                'user_id' => $user->id ?? null,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);

            return [
                'success' => false,
                'message' => 'Error checking wallet tier limit: ' . $e->getMessage(),
                'wallet_locked' => false
            ];
        }
    }

    private function processReferralReward(User $referee, TransactionLog $transaction, float $amount): void
    {
        $referralFee = Settings::get('referral_fee', 0);
        $minimumDeposit = Settings::get('referral_minimum_deposit_amount', 0);

        try {
            if ($amount < $minimumDeposit) {
                return;
            }

            $referral = Referral::where('referred_id', $referee->id)->first();
            if (!$referral) {
                return;
            }

            DB::transaction(function () use ($referral, $referee, $transaction, $amount, $referralFee) {
                $lockedReferral = Referral::where('id', $referral->id)->lockForUpdate()->first();
                if (!$lockedReferral) {
                    return;
                }

                $existingReward = ReferralReward::where('referral_id', $lockedReferral->id)->lockForUpdate()->first();
                if ($existingReward) {
                    return;
                }

                $transactionReward = ReferralReward::where('transaction_id', $transaction->id)->lockForUpdate()->first();
                if ($transactionReward) {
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

                $rewardTransaction = TransactionLog::create([
                    'user_id' => $referrer->id,
                    'wallet_id' => $referrerWallet->id,
                    'amount' => $feeDecimal,
                    'amount_before' => $oldBalance,
                    'amount_after' => bcadd($oldBalance, $feeDecimal, self::SCALE),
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
                    'provider_response' => ([
                        'referral_id' => $lockedReferral->id,
                        'referee_transaction_id' => $transaction->id,
                        'referee_deposit_amount' => $amount,
                        'note' => 'First eligible deposit reward'
                    ])
                ]);

                $referrerWallet->increment('amount', $referralFee);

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

                    $this->sendPushNotification(
                        $referrer,
                        'Referral Bonus Received! 🎉',
                        "You've earned ₦" . number_format($referralFee, 2) . " referral bonus from {$referee->first_name}'s first deposit!"
                    );

                } catch (\Illuminate\Database\QueryException $e) {
                    if ($e->errorInfo[1] == 1062 || str_contains($e->getMessage(), 'Duplicate entry')) {
                        $referrerWallet->decrement('amount', $referralFee);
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
                'referee_id' => $referee->id,
                'transaction_id' => $transaction->id
            ]);
        }
    }

    /* ================================================================== *
     |  SIGNATURE VERIFICATION (Dual-Check: Raw Body & Reconstructed Spec)
     * ================================================================== */

    public static function verifyNombaSignature(Request $request): bool
    {
        try {
            $receivedSignature = $request->header(self::SIGNATURE_HEADER);
            $timestamp = $request->header(self::TIMESTAMP_HEADER);
            $secretKey = config('services.nomba.webhook_secret');

            if (!$receivedSignature || !$timestamp || !$secretKey) {
                PaymentLogger::warning('Nomba webhook missing headers or secret config');
                return false;
            }

            $rawBody = $request->getContent();

            // Check 1: Standard Webhook Raw HTTP Body Digest
            $rawHash = base64_encode(hash_hmac('sha256', $rawBody, $secretKey, true));
            $rawHex = hash_hmac('sha256', $rawBody, $secretKey);

            if (hash_equals($rawHash, $receivedSignature) || hash_equals($rawHex, $receivedSignature)) {
                return true;
            }

            // Check 2: Nomba Formatted Reconstructed Colon String Spec
            $data = json_decode($rawBody, true);
            if (!is_array($data)) {
                return false;
            }

            $transactionResponseCode = $data['data']['transaction']['responseCode'] ?? '';
            if ($transactionResponseCode === "null") {
                $transactionResponseCode = '';
            }

            $hashingPayload = sprintf(
                "%s:%s:%s:%s:%s:%s:%s:%s:%s",
                $data['event_type'] ?? '',
                $data['requestId'] ?? '',
                $data['data']['merchant']['userId'] ?? '',
                $data['data']['merchant']['walletId'] ?? '',
                $data['data']['transaction']['transactionId'] ?? '',
                $data['data']['transaction']['type'] ?? '',
                $data['data']['transaction']['time'] ?? '',
                $transactionResponseCode,
                $timestamp
            );

            $calculatedSignature = base64_encode(
                hash_hmac('sha256', $hashingPayload, $secretKey, true)
            );

            return hash_equals($calculatedSignature, $receivedSignature);

        } catch (\Exception $e) {
            PaymentLogger::error('Error verifying Nomba webhook signature', [
                'message' => $e->getMessage(),
            ]);
            return false;
        }
    }
}
