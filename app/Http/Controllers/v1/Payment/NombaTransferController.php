<?php

namespace App\Http\Controllers\v1\Payment;

use App\Helpers\PaymentLogger;
use App\Helpers\Utility;
use App\Http\Controllers\Controller;
use App\Models\NombaTransaction;
use App\Models\TransactionFee;
use App\Models\TransactionLog;
use App\Models\User;
use App\Models\Wallet;
use App\Services\NombaService;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * ───────────────────────────────────────────────────────────────────────────────────────────
 *  ONE-TIME SETUP
 *    ALTER TABLE transaction_logs ADD UNIQUE KEY uq_txlog_user_idem (user_id, idempotency_key);
 *
 *  HOW MONEY MOVES (Aligned with Nomba V2 API & Webhooks):
 *
 *    PHASE 1  (DB transaction, wallet locked)  reserve: wallet.locked_amount += total
 *                                                       transaction_log 'pending' (+ idempotency key)
 *    PHASE 2  (NO DB transaction)              call Nomba POST /v2/transfers/bank
 *    PHASE 3  (DB transaction)                 rejected definitively -> release lock, set 'failed'
 *                                              accepted OR ambiguous  -> set 'processing' (lock stays)
 *
 *    WEBHOOK  payout_success -> wallet.amount -= total, locked_amount -= total, 'successful'
 *             payout_refund  -> lock released (never debited) OR amount credited back (if debited)
 * ───────────────────────────────────────────────────────────────────────────────────────────
 */
class NombaTransferController extends Controller
{
    private const SCALE = 2;
    private const OPEN = ['pending', 'processing'];
    private const PIN_MAX_ATTEMPTS = 5;
    private const PIN_DECAY_SECONDS = 900;

    /**
     * Nomba V2 Codes & Status Alignment:
     * 200: SUCCESS, PENDING_BILLING, NEW, or REFUND
     * 201: PENDING_BILLING (Processing)
     */
    private const SUCCESS_HTTP_CODES = [200, 201];
    private const DEFINITIVE_FAILURE_HTTP = [400, 422]; // 401 & 403 are infrastructure errors, NOT transfer rejections.

    protected NombaService $nombaService;

    public function __construct(NombaService $nombaService)
    {
        $this->nombaService = $nombaService;
    }

    public function transferToBank($data)
    {
        $result = $this->processTransfer($data);

        if ($result['success'] ?? false) {
            return response()->json([
                'success' => true,
                'message' => $result['message'] ?? 'Transfer successful',
                'data' => $result['data'] ?? null,
            ]);
        }

        return response()->json([
            'success' => false,
            'message' => $result['message'] ?? 'Transfer failed',
            'data' => [],
        ], 400);
    }

    public function processTransfer(array $data): array
    {
        $user = Auth::user();
        $idempotencyKey = request()->attributes->get('idempotency_key');

        if (!$idempotencyKey) {
            return $this->fail('An idempotency key is required for transfers.');
        }

        # Amount validation using strict decimal pattern
        $rawAmount = (string)($data['amount'] ?? '');
        if (!preg_match('/^\d+(\.\d{1,2})?$/', $rawAmount)) {
            return $this->fail('Invalid amount.');
        }
        $amount = bcadd($rawAmount, '0', self::SCALE);
        if (bccomp($amount, '0', self::SCALE) <= 0) {
            return $this->fail('Invalid amount.');
        }

        PaymentLogger::log("[TRANSFER] Request received for user {$user->id}", [
            'amount' => $amount,
            'account' => $data['account_number'] ?? null,
            'correlation_id' => $idempotencyKey,
        ]);

        $authCheck = $this->verifyTransactionAuthenticity($user, $data);
        if ($authCheck) {
            PaymentLogger::error('[TRANSFER] Auth check failed', ['user_id' => $user->id, 'response' => $authCheck]);
            return $authCheck;
        }

        # ── Pre-checks (No money locked yet) ──────────────────────────────────────────
        $pinKey = "nomba-transfer-pin:{$user->id}";
        if (RateLimiter::tooManyAttempts($pinKey, self::PIN_MAX_ATTEMPTS)) {
            $minutes = (int)ceil(RateLimiter::availableIn($pinKey) / 60);
            return $this->fail("Too many incorrect PIN attempts. Try again in {$minutes} minute(s).");
        }
        if (!$this->verifyTransactionPin($user, (string)($data['transaction_pin'] ?? ''))) {
            RateLimiter::hit($pinKey, self::PIN_DECAY_SECONDS);
            PaymentLogger::warning('[TRANSFER] Invalid PIN attempt', ['user_id' => $user->id]);
            return $this->fail('Invalid transaction PIN');
        }
        RateLimiter::clear($pinKey);

        $feeCalculation = $this->calculateTransactionFee('nomba', 'transfer', $amount);
        $fee = $this->dec($feeCalculation['fee']);
        $total = bcadd($amount, $fee, self::SCALE);

        $extra = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string)$data['account_name']));
        $reference = $this->generateReference($extra);

        $transferData = [
            'amount' => $amount,
            'accountNumber' => $data['account_number'],
            'accountName' => $data['account_name'],
            'bankCode' => $data['bank_code'],
            'merchantTxRef' => $reference,
            'senderName' => $user->first_name . ' ' . $user->last_name,
            'narration' => $data['narration'] ?? '',
            'fee' => $fee,
            'total' => $total,
        ];

        # ── PHASE 1: Reserve funds & commit transaction record before API call ─────────
        try {
            $reserved = DB::transaction(fn() => $this->reserve($user, $transferData, $total, $reference, $idempotencyKey));
        } catch (QueryException $e) {
            if (($e->errorInfo[1] ?? null) == 1062) {
                $existing = TransactionLog::where('user_id', $user->id)->where('idempotency_key', $idempotencyKey)->first();
                if ($existing) {
                    return $this->replayResponse($existing);
                }
            }
            throw $e;
        }

        if (isset($reserved['error'])) {
            return $this->fail($reserved['error']);
        }
        if (isset($reserved['replay'])) {
            return $this->replayResponse($reserved['replay']);
        }

        /** @var TransactionLog $transaction */
        $transaction = $reserved['transaction'];

        # ── PHASE 2: Call Nomba V2 API (No DB transaction open) ────────────────────────
        PaymentLogger::log('[TRANSFER] Funds reserved. Calling Nomba API v2.', ['reference' => $reference]);

        $nombaPayload = [
            'amount' => (float)$amount,
            'accountNumber' => (string)$transferData['accountNumber'],
            'accountName' => (string)$transferData['accountName'],
            'bankCode' => (string)$transferData['bankCode'],
            'merchantTxRef' => $reference,
            'senderName' => (string)$transferData['senderName'],
            'narration' => (string)$transferData['narration'],
        ];


        $response = null;
        try {
            // POST /v2/transfers/bank
            $response = $this->nombaService->makeAuthenticatedRequest('POST', '/transfers/bank', $nombaPayload);
        } catch (RequestException $e) {
            $response = $e->response;
        } catch (Throwable $e) {
            PaymentLogger::warning('[TRANSFER] Nomba API call threw exception; outcome marked ambiguous.', [
                'reference' => $reference,
                'error' => $e->getMessage()
            ]);
        }

        $outcome = $this->classify($response);
        $resData = $response ? ($response->json() ?? []) : [];

        # ── PHASE 3: Process Outcome ───────────────────────────────────────────────────
        PaymentLogger::log('[TRANSFER] Nomba API call outcome: ', ['outcome' => $outcome, 'response' => $resData]);
        try {
            if ($outcome === 'rejected') {
                $this->recordRejection($transaction->id, $total, $resData);

                $httpStatus = $response ? $response->status() : 400;
                $userMessage = in_array($httpStatus, [401, 403], true)
                    ? 'Transfer service is temporarily unavailable. Please try again shortly.'
                    : ($resData['description'] ?? $resData['message'] ?? 'Transfer failed.');

                return $this->fail($userMessage, [
                    'status_code' => in_array($httpStatus, [401, 403], true) ? 503 : $httpStatus,
                ]);
            }

            $this->recordProcessing($transaction->id, $outcome === 'accepted' ? $resData : [
                'note' => 'Timeout, connection error, HTTP 401/403/5xx or ambiguous provider response'
            ]);
        } catch (Throwable $e) {
            PaymentLogger::error('[TRANSFER] Failed to record outcome after Nomba call. Status remains pending.', [
                'reference' => $reference,
                'outcome' => $outcome,
                'error' => $e->getMessage(),
            ]);
        }

        return [
            'success' => true,
            'status' => true,
            'message' => $outcome === 'accepted'
                ? 'Transfer initiated successfully. We will confirm the final status shortly.'
                : 'Transfer is being processed. Please check back shortly.',
            'data' => [
                'transaction_reference' => $reference,
                'status' => 'processing',
                'amount' => $amount,
            ],
        ];
    }

    /* ================================================================== *
     |  PHASE 1: RESERVATION
     * ================================================================== */

    private function reserve(User $user, array $transferData, string $total, string $reference, string $idempotencyKey): array
    {
        // Lock wallet via user_id index
        $wallet = Wallet::where('user_id', $user->id)->lockForUpdate()->first();
        if (!$wallet) {
            return ['error' => 'Wallet not found'];
        }

        // Enforce tier wallet cap & daily debit limit atomically under the wallet lock
        [$limitOk, $limitMessage] = TransactionLog::checkLimits($user, $transferData['amount'], $wallet);
        if (!$limitOk) {
            PaymentLogger::warning('[TRANSFER] Tier/daily limit check failed', [
                'user_id' => $user->id,
                'amount'  => $transferData['amount'],
                'message' => $limitMessage,
            ]);
            return ['error' => $limitMessage];
        }

        $existing = TransactionLog::where('user_id', $user->id)->where('idempotency_key', $idempotencyKey)->first();
        if ($existing) {
            if (!$this->sameRequest($existing, $transferData)) {
                return ['error' => 'This idempotency key was already used for a different transfer request.'];
            }
            return ['replay' => $existing];
        }

        if ($this->isDuplicateTransfer($user, $transferData['amount'], $transferData['accountNumber'], $transferData['bankCode'])) {
            return ['error' => 'Potential duplicate transfer detected. Please wait 1 minutes before retrying.'];
        }

        $available = bcsub($this->dec($wallet->amount), $this->dec($wallet->locked_amount), self::SCALE);
        if (bccomp($available, $total, self::SCALE) < 0) {
            throw ValidationException::withMessages(['amount' => 'Insufficient available balance.']);
        }

        Wallet::where('id', $wallet->id)->increment('locked_amount', (float)$total);

        $transaction = TransactionLog::create([
            'user_id' => $user->id,
            'wallet_id' => $wallet->id,
            'type' => 'debit',
            'category' => 'external_bank_transfer',
            'amount' => $transferData['amount'],
            'transaction_reference' => $reference,
            'service_type' => 'external_bank_transfer',
            'amount_before' => $wallet->amount,
            'amount_after' => $wallet->amount,
            'status' => 'pending',
            'idempotency_key' => $idempotencyKey,
            'provider' => 'nomba',
            'channel' => 'nomba_transfer',
            'currency' => 'NGN',
            'image' => $this->getBankLogoByCode($transferData['bankCode']),
            'description' => 'Sent to ' . $transferData['accountName'],
            'payload' => $transferData,
        ]);

        NombaTransaction::create([
            'transaction_id'  => $reference, // Updated to Nomba's API-TRANSFER-... ID once returned
            'request_id'      => $idempotencyKey,
            'reference'       => $reference,
            'merchant_tx_ref' => $reference,
            'order_id'        => null,
            'amount'          => $transferData['amount'],
            'status'          => 'pending',
            'user_id'         => $user->id,
            'metadata'        => json_encode([
                'type'           => 'transfer',
                'local_txn_id'   => $transaction->id,
                'account_number' => $transferData['accountNumber'],
                'account_name'   => $transferData['accountName'],
                'bank_code'      => $transferData['bankCode'],
            ]),
        ]);

        return ['transaction' => $transaction];
    }

    private function sameRequest(TransactionLog $existing, array $transferData): bool
    {
        $p = is_array($existing->payload) ? $existing->payload : (json_decode((string)$existing->payload, true) ?: []);

        return bccomp($this->dec($existing->amount), $transferData['amount'], self::SCALE) === 0
            && (string)($p['accountNumber'] ?? '') === (string)$transferData['accountNumber']
            && (string)($p['bankCode'] ?? '') === (string)$transferData['bankCode'];
    }

    private function replayResponse(TransactionLog $existing): array
    {
        $failed = in_array($existing->status, ['failed', 'refunded'], true);

        return [
            'success' => !$failed,
            'status' => !$failed,
            'message' => $failed ? 'Transfer failed.' : 'Transaction already processed.',
            'data' => [
                'transaction_reference' => $existing->transaction_reference,
                'status' => $existing->status,
                'amount' => $existing->amount,
                'category' => $existing->category,
            ],
        ];
    }

    /* ================================================================== *
     |  PHASE 2 & 3 HELPERS
     * ================================================================== */

    /**
     * Aligned with Nomba V2 Response Specifications:
     * - 'accepted'   : HTTP 200/201 with code 200/201 and status SUCCESS / PENDING_BILLING / NEW
     * - 'rejected'   : HTTP 400/422 OR status == 'REFUND'
     * - 'ambiguous'  : HTTP 401/403/5xx, timeouts, network issues, or suspected duplicates
     */


    private function classify($response): string
    {
        if (!$response) {
            return 'ambiguous'; // Timeout / network dropped
        }

        $httpStatus = $response->status();
        $resData = $response->json();
        $responseString = is_array($resData) ? (string)json_encode($resData) : (string)$response->body();

        // 1. Duplicate Reference Error -> Keep staged as ambiguous so we don't release funds prematurely
        if (
            in_array($httpStatus, [400, 403, 409], true)
            && (stripos($responseString, 'duplicate') !== false || stripos($responseString, 'exist') !== false)
        ) {
            PaymentLogger::warning('[TRANSFER] Nomba reported duplicate reference. Staging as ambiguous.', [
                'status' => $httpStatus,
                'response' => $resData,
            ]);
            return 'ambiguous';
        }

        if (!is_array($resData)) {
            return 'ambiguous';
        }

        $code = (string)($resData['code'] ?? $httpStatus);
        $nombaStatus = strtoupper((string)($resData['data']['status'] ?? ''));

        // 2. HTTP 200 & 201 Success / Processing responses
        if (in_array($httpStatus, [200, 201], true) && in_array($code, ['200', '201', '00'], true)) {
            if ($nombaStatus === 'REFUND') {
                return 'rejected';
            }

            return 'accepted';
        }

        // 3. Gateway / Auth / IP Whitelist rejections (401, 403) -> Blocked before execution; safe to reject & unlock funds
        if (in_array($httpStatus, [401, 403], true)) {
            PaymentLogger::error('[TRANSFER] Nomba gateway access/auth rejected (401/403). Releasing user lock.', [
                'status' => $httpStatus,
                'response' => $resData,
            ]);
            return 'rejected';
        }

        // 4. Rate Limits & Server Errors (429, 5xx) -> Outcome uncertain; keep funds staged
        if ($httpStatus === 429 || $httpStatus >= 500) {
            PaymentLogger::warning('[TRANSFER] Nomba rate-limit or 5xx error; marking ambiguous.', [
                'status' => $httpStatus,
                'response' => $resData,
            ]);
            return 'ambiguous';
        }

        // 5. Hard validation/payload errors (400, 422)
        if (in_array($httpStatus, [400, 404, 422], true)) {
            return 'rejected';
        }

        return 'ambiguous';
    }



    private function recordProcessing(int $transactionId, array $providerResponse): void
    {
        DB::transaction(function () use ($transactionId, $providerResponse) {
            $transaction = TransactionLog::whereKey($transactionId)->lockForUpdate()->first();
            if (!$transaction) {
                return;
            }

            $nombaTransferId = $providerResponse['data']['id'] ?? null;

            if ($nombaTransferId) {
                NombaTransaction::where('reference', $transaction->transaction_reference)
                    ->update([
                        'transaction_id' => $nombaTransferId,
                        'order_id'       => $nombaTransferId,
                    ]);
            }

            if ($transaction->status === 'pending') {
                $transaction->update([
                    'status' => 'processing',
                    'provider_response' => [
                        'sent_at' => now()->toISOString(),
                        'nomba_response' => $providerResponse,
                    ],
                ]);

                NombaTransaction::where('reference', $transaction->transaction_reference)
                    ->where('status', 'pending')
                    ->update(['status' => 'processing']);
            }
        });
    }

    /**
     * Safely releases staged locked_amount without induce deadlocks or race conditions.
     */
    private function recordRejection(int $transactionId, string $total, array $resData): void
    {
        DB::transaction(function () use ($transactionId, $total, $resData) {
            $transaction = TransactionLog::whereKey($transactionId)->lockForUpdate()->first();

            if (!$transaction || !in_array($transaction->status, self::OPEN, true)) {
                return;
            }

            // Lock wallet via user_id to match Phase 1 lock strategy and prevent MySQL deadlocks
            $wallet = Wallet::where('user_id', $transaction->user_id)->lockForUpdate()->first();

            if ($wallet) {
                $currentLocked = $this->dec($wallet->locked_amount);
                $releaseAmount = bccomp($currentLocked, $total, self::SCALE) >= 0 ? $total : $currentLocked;

                if (bccomp($releaseAmount, '0.00', self::SCALE) > 0) {
                    Wallet::where('id', $wallet->id)->decrement('locked_amount', (float)$releaseAmount);
                }
            }

            $balance = $wallet ? $wallet->fresh()->amount : $transaction->amount_before;

            $transaction->update([
                'status' => 'failed',
                'amount_before' => $balance,
                'amount_after' => $balance,
                'payload' => array_merge($this->payloadOf($transaction), ['lock_released' => true]),
                'provider_response' => array_merge($this->payloadOf($transaction), [
                    'failed_at' => now()->toISOString(),
                    'error_message' => $resData,
                ]),
            ]);

            NombaTransaction::where('reference', $transaction->transaction_reference)->update(['status' => 'failed']);
        });
    }

    public function alertStuckTransfers(int $minutes = 30): int
    {
        $stuck = TransactionLog::where('provider', 'nomba')
            ->where('category', 'external_bank_transfer')
            ->whereIn('status', self::OPEN)
            ->where('created_at', '<', now()->subMinutes($minutes))
            ->get();

        foreach ($stuck as $transaction) {
            if (Cache::add("nomba-stuck-transfer:{$transaction->id}", 1, 86400)) {
                PaymentLogger::error('[TRANSFER] Transfer has no final status', [
                    'transaction_id' => $transaction->id,
                    'reference' => $transaction->transaction_reference,
                    'status' => $transaction->status,
                    'age_minutes' => $transaction->created_at?->diffInMinutes(now()),
                ]);
            }
        }

        return $stuck->count();
    }

    /* ================================================================== *
     |  CHECKS & SECURITY UTILITIES
     * ================================================================== */

    protected function verifyTransactionAuthenticity(User $user, array $data): ?array
    {
        if (!$user->virtual_accounts || $user->virtual_accounts->isEmpty()) {
            return $this->fail('User virtual account not found');
        }

        if ($user->virtual_accounts->pluck('account_number')->contains($data['account_number'])) {
            return $this->fail('Self transfer is prohibited');
        }

        return null;
    }

    private function isDuplicateTransfer(User $sender, string $amount, string $accountNumber, string $bankCode): bool
    {
        return TransactionLog::where('user_id', $sender->id)
            ->where('amount', $amount)
            ->where('category', 'external_bank_transfer')
            ->where('payload->accountNumber', $accountNumber)
            ->where('payload->bankCode', $bankCode)
            ->whereNotIn('status', ['failed', 'refunded'])
            ->where('created_at', '>', now()->subMinutes(1))
            ->exists();
    }

    private function verifyTransactionPin($user, string $pin): bool
    {
        return $pin !== '' && !empty($user->pin) && password_verify($pin, $user->pin);
    }

    private function generateReference(string $extra)
    {
        return Utility::txRef('bank-transfer', 'nomba', false, $extra);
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
                    'fee' => '0.00',
                    'fee_type' => 'flat',
                    'fee_rule_id' => null,
                ];
            }

            return [
                'success' => true,
                'message' => 'Fee calculated successfully',
                'fee' => $this->dec($feeRule->fee),
                'fee_type' => 'flat',
                'fee_rule_id' => $feeRule->id,
                'amount_range' => ['min' => $feeRule->min, 'max' => $feeRule->max],
            ];
        } catch (\Exception $e) {
            PaymentLogger::error('Fee calculation error - proceeding with zero fee', [
                'provider' => $provider, 'type' => $type, 'amount' => $amount, 'error' => $e->getMessage(),
            ]);

            return ['success' => true, 'message' => 'Fee calculation failed - proceeding with zero fee', 'fee' => '0.00', 'fee_type' => 'flat', 'fee_rule_id' => null];
        }
    }

    public function getBankLogoByCode($code)
    {
        $banks = Cache::remember('banks_json', 3600, fn() => json_decode(file_get_contents(public_path('banks.json')), true) ?: []);

        foreach ($banks as $bank) {
            if (($bank['code'] ?? null) === $code) {
                return $bank['logo'];
            }
        }

        return null; // Secured against untrusted request inputs
    }

    private function payloadOf($transaction): array
    {
        $payload = $transaction->payload;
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

    private function fail(string $message, array $extra = []): array
    {
        return array_merge(['success' => false, 'status' => false, 'message' => $message, 'data' => []], $extra);
    }
}
