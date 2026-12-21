<?php

namespace App\Http\Controllers\v1\Payment;

use App\Helpers\PaymentLogger;
use App\Helpers\Utility;
use App\Http\Controllers\Controller;
use App\Http\Requests\GlobalRequest;
use App\Models\Settings;
use App\Models\TransactionLog;
use App\Models\User;
use App\Models\Wallet;
use App\Notifications\InAppTransferReceivedNotification;
use App\Notifications\InAppTransferSentNotification;
use App\Services\ActivityTracker;
use App\Services\FraudDetectionService;
use App\Services\SafeHavenApiService;
use App\Services\SafeHavenSettlementService;
use GuzzleHttp\Exception\TransferException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class SecureInAppTransferController extends Controller
{
    private const SAFEHAVEN_BANK_CODE = '090286';

    protected FraudDetectionService $fraudDetection;
    protected ActivityTracker $tracker;
    protected SafeHavenApiService $safeHavenApi;
    protected SafeHavenSettlementService $settlementService;

    public function __construct(
        FraudDetectionService $fraudDetection,
        ActivityTracker $activityTracker,
        SafeHavenApiService $safeHavenApi,
        SafeHavenSettlementService $settlementService
    ) {
        $this->fraudDetection    = $fraudDetection;
        $this->tracker           = $activityTracker;
        $this->safeHavenApi      = $safeHavenApi;
        $this->settlementService = $settlementService;
    }

    /**
     * Primary entry point for In-App Transfers.
     * - Isolated SafeHaven sub-account mode (`should_sweep = 0` & `preferred_provider = safehaven`):
     *   Moves real funds from Sender's SafeHaven VA -> Receiver's SafeHaven VA via 3-phase flow.
     * - Pooled / non-SafeHaven mode:
     *   Executes atomic local ledger transfer between wallets.
     */
    public function InAppTransferNow(GlobalRequest $request): JsonResponse
    {
        $validated      = $request->validated();
        $idempotencyKey = request()->attributes->get('idempotency_key');
        $sender         = Auth::user();

        $rateLimitResponse = Utility::ensureIsNotRateLimited();
        if ($rateLimitResponse instanceof JsonResponse) {
            return $rateLimitResponse;
        }

        try {
            $amountStr = $this->validateAndSanitizeAmount($validated['amount']);
            $amount    = (float) $amountStr;
            $recipient = $this->validateRecipient($validated['identifier'], $sender);

            if (!$this->verifyTransactionPin($sender, $validated['transaction_pin'])) {
                throw new TransferException('Invalid transaction PIN', 401);
            }

            $shouldAutoSweep   = filter_var(Settings::get('should_sweep', false), FILTER_VALIDATE_BOOLEAN);
            $preferredProvider = Settings::get('preferred_provider');
            $useSafeHavenP2p   = !$shouldAutoSweep && $preferredProvider === 'safehaven';

            $lockKey = "transfer_lock:user_{$sender->id}";

            $result = Utility::executeWithWalletLock(function () use (
                $sender,
                $recipient,
                $amount,
                $amountStr,
                $idempotencyKey,
                $validated,
                $useSafeHavenP2p
            ) {
                if ($useSafeHavenP2p) {
                    return $this->executeSafeHavenSubAccountTransfer(
                        $sender,
                        $recipient,
                        $amount,
                        $amountStr,
                        $idempotencyKey,
                        $validated
                    );
                }

                return $this->executeLocalOnlyTransfer(
                    $sender,
                    $recipient,
                    $amount,
                    $amountStr,
                    $idempotencyKey,
                    $validated
                );
            }, 'IN-APP-TRANSFER', $lockKey);

            if (empty($result['success'])) {
                return $this->errorResponse(
                    $result['message'] ?? 'Transfer failed.',
                    (int) ($result['status_code'] ?? 400)
                );
            }

            if (!empty($result['pending'])) {
                return response()->json([
                    'status'  => true,
                    'message' => $result['message'] ?? 'Transfer is processing and will complete shortly.',
                    'data'    => [
                        'reference'   => $result['reference'] ?? null,
                        'new_balance' => $result['new_balance'] ?? null,
                        'state'       => 'processing',
                    ],
                ], 202);
            }

            if (empty($result['duplicate']) && isset($result['sender'], $result['recipient'])) {
                $this->sendTransferNotifications($result);
            }

            return $this->successResponse($result);

        } catch (TransferException $e) {
            return $this->errorResponse($e->getMessage(), $e->getCode() ?: 400);
        } catch (\Illuminate\Database\QueryException $e) {
            if ($e->getCode() == 23000) {
                return $this->errorResponse('Transaction already processed.', 429);
            }
            throw $e;
        } catch (\Exception $e) {
            PaymentLogger::log('[IN-APP-TRANSFER] Transfer engine failure', [
                'user_id' => $sender->id,
                'error'   => $e->getMessage(),
                'trace'   => $e->getTraceAsString(),
            ]);
            return $this->errorResponse('An unexpected error occurred.', 400);
        }
    }

    /**
     * 3-Phase SafeHaven Sub-Account P2P Transfer (Sender SafeHaven VA -> Receiver SafeHaven VA).
     */
    private function executeSafeHavenSubAccountTransfer(
        User $sender,
        User $recipient,
        float $amount,
        string $amountStr,
        ?string $idempotencyKey,
        array $validated
    ): array {
        // Pre-flight 1: Resolve both users' SafeHaven virtual accounts
        $senderVa = $sender->virtual_accounts()
            ->where('provider', 'safehaven')
            ->whereNotNull('account_number')
            ->first();

        $recipientVa = $recipient->virtual_accounts()
            ->where('provider', 'safehaven')
            ->whereNotNull('account_number')
            ->first();

        if (!$senderVa || !preg_match('/^\d{10}$/', (string) $senderVa->account_number)) {
            return [
                'success'     => false,
                'message'     => 'Your SafeHaven funding account is not yet configured.',
                'status_code' => 400,
            ];
        }

        if (!$recipientVa || !preg_match('/^\d{10}$/', (string) $recipientVa->account_number)) {
            return [
                'success'     => false,
                'message'     => 'Recipient does not have an active SafeHaven account to receive transfers.',
                'status_code' => 400,
            ];
        }

        $senderAccount    = trim((string) $senderVa->account_number);
        $recipientAccount = trim((string) $recipientVa->account_number);

        if ($senderAccount === $recipientAccount) {
            return [
                'success'     => false,
                'message'     => 'Self-transfer is not allowed.',
                'status_code' => 400,
            ];
        }

        // Pre-flight 2: Verify Sender's SafeHaven VA liquidity (uses 3-min snapshot cache)
        $liquidity = $this->settlementService->verifyVirtualAccountLiquidity(
            $senderVa,
            $amountStr,
            'payment',
            $sender
        );

        if (!($liquidity['sufficient'] ?? false)) {
            return [
                'success'     => false,
                'message'     => $liquidity['user_message'] ?: 'Insufficient balance in your funding account.',
                'status_code' => 400,
            ];
        }

        // =========================================================================
        // PHASE 1: Fast DB Transaction — Lock Sender, Validate, Pre-Debit & Log Pending
        // =========================================================================
        $phase1 = DB::transaction(function () use (
            $sender,
            $recipient,
            $amount,
            $amountStr,
            $idempotencyKey,
            $validated,
            $senderAccount,
            $recipientAccount
        ) {
            // User-scoped DB idempotency guard
            if (!empty($idempotencyKey)) {
                $existing = TransactionLog::where('user_id', $sender->id)
                    ->where('idempotency_key', $idempotencyKey)
                    ->where('category', 'wallet_transfer_out')
                    ->first();

                if ($existing) {
                    return [
                        'duplicate'   => true,
                        'success'     => in_array($existing->status, ['successful', 'success'], true),
                        'pending'     => $existing->status === 'processing',
                        'reference'   => $existing->transaction_reference,
                        'new_balance' => (float) ($sender->wallet?->fresh()?->amount ?? 0),
                        'message'     => 'Transfer already processed.',
                    ];
                }
            }

            $senderWallet = Wallet::where('user_id', $sender->id)->lockForUpdate()->first();
            $recipientWallet = Wallet::where('user_id', $recipient->id)->first();

            if (!$senderWallet || !$recipientWallet) {
                throw new TransferException('Account wallet not found.', 404);
            }
            if ($senderWallet->status === 'locked') {
                throw new TransferException('Your wallet is restricted.', 423);
            }
            if ($recipientWallet->status === 'locked') {
                throw new TransferException('Recipient wallet is frozen.', 423);
            }

            [$limitOk, $limitMessage] = TransactionLog::checkLimits($sender, $amount, $senderWallet);
            if (!$limitOk) {
                throw new TransferException($limitMessage ?: 'Transaction limit exceeded.', 403);
            }

            $senderBefore = bcadd((string) $senderWallet->amount, '0', 2);
            if (bccomp($senderBefore, $amountStr, 2) < 0) {
                throw new TransferException('Insufficient balance.', 400);
            }

            $this->isDuplicateTransfer($sender, $amount);
            $this->performFraudChecks($sender, $amount, $validated['identifier']);

            $senderAfter = bcsub($senderBefore, $amountStr, 2);
            $affected = DB::table('wallets')
                ->where('id', $senderWallet->id)
                ->where('amount', '>=', $amountStr)
                ->update([
                    'amount'     => $senderAfter,
                    'updated_at' => now(),
                ]);

            if ($affected === 0) {
                throw new TransferException('Insufficient balance.', 400);
            }

            $reference = 'P2P-' . strtoupper(Str::random(10)) . '-' . $sender->id;

            $debitLog = TransactionLog::create([
                'user_id'               => $sender->id,
                'wallet_id'             => $senderWallet->id,
                'type'                  => 'debit',
                'category'              => 'wallet_transfer_out',
                'service_type'          => 'in_app_transfer',
                'amount'                => $amountStr,
                'charges'               => '0.00',
                'amount_before'         => $senderBefore,
                'amount_after'          => $senderAfter,
                'transaction_reference' => $reference,
                'idempotency_key'       => $idempotencyKey ?: null,
                'status'                => 'pending',
                'provider'              => 'safehaven',
                'channel'               => 'internal',
                'currency'              => 'NGN',
                'fee_sweep_status'      => 'skipped_no_fee',
                'ip_address'            => request()->ip(),
                'description'           => "Transfer to {$recipient->first_name}",
                'payload'               => [
                    'p2p_safehaven'     => true,
                    'sender_id'         => $sender->id,
                    'recipient_id'      => $recipient->id,
                    'sender_account'    => $senderAccount,
                    'recipient_account' => $recipientAccount,
                ],
            ]);

            return [
                'duplicate'     => false,
                'debit_log'     => $debitLog,
                'reference'     => $reference,
                'sender_before' => $senderBefore,
                'sender_after'  => $senderAfter,
            ];
        });

        if (!empty($phase1['duplicate'])) {
            return $phase1;
        }

        /** @var TransactionLog $debitLog */
        $debitLog    = $phase1['debit_log'];
        $reference   = $phase1['reference'];
        $senderAfter = $phase1['sender_after'];

        // =========================================================================
        // PHASE 2: SafeHaven Intra-Bank Transfer (Outside DB Transaction)
        // =========================================================================
        try {
            $enquiry   = $this->safeHavenApi->nameEnquiry($recipientAccount, self::SAFEHAVEN_BANK_CODE);
            $sessionId = $enquiry['data']['sessionId'] ?? null;

            if (!is_string($sessionId) || trim($sessionId) === '') {
                $this->refundSenderP2p($debitLog, $sender, $amountStr, 'SafeHaven recipient account verification failed.');
                return [
                    'success'     => false,
                    'message'     => 'Unable to verify recipient SafeHaven account. Please try again.',
                    'status_code' => 400,
                ];
            }

            $transferResult = $this->safeHavenApi->executeTransferWithResponse([
                'session_id'           => $sessionId,
                'debit_account_number' => $senderAccount,
                'account_number'       => $recipientAccount,
                'bank_code'            => self::SAFEHAVEN_BANK_CODE,
                'amount'               => $amountStr,
                'narration'            => "In-App Transfer to {$recipient->first_name}",
                'payment_reference'    => $reference,
                'save_beneficiary'     => false,
            ]);
        } catch (Throwable $e) {
            PaymentLogger::error("[IN-APP-P2P-{$reference}] SafeHaven API exception after pre-debit", [
                'error'     => $e->getMessage(),
                'sender_id' => $sender->id,
            ]);

            $debitLog->update([
                'status'            => 'processing',
                'provider_response' => ['exception' => $e->getMessage()],
            ]);

            return [
                'success'     => true,
                'pending'     => true,
                'reference'   => $reference,
                'new_balance' => (float) $senderAfter,
                'message'     => 'Transfer is being processed and will complete shortly.',
            ];
        }

        // =========================================================================
        // PHASE 3: Post-Dispatch Resolution
        // =========================================================================
        $transportError = (bool) ($transferResult['transport_error'] ?? true);
        $httpStatus     = (int) ($transferResult['http_status'] ?? 0);
        $body           = is_array($transferResult['body'] ?? null) ? $transferResult['body'] : [];
        $bodyStatusCode = isset($body['statusCode']) ? (int) $body['statusCode'] : 0;
        $providerData   = is_array($body['data'] ?? null) ? $body['data'] : [];
        $providerStatus = strtolower(trim((string) ($providerData['status'] ?? '')));
        $responseCode   = trim((string) ($providerData['responseCode'] ?? ($body['responseCode'] ?? '')));

        // 3A. Confirmed immediate completion -> Credit Receiver atomically
        if (
            !$transportError &&
            in_array($httpStatus, [200, 201], true) &&
            in_array($bodyStatusCode, [200, 201], true) &&
            $providerStatus === 'completed' &&
            $responseCode === '00'
        ) {
            DB::transaction(function () use (
                $debitLog,
                $sender,
                $recipient,
                $amountStr,
                $reference,
                $idempotencyKey,
                $senderAccount,
                $recipientAccount,
                $body
            ) {
                $lockedDebit = TransactionLog::whereKey($debitLog->id)->lockForUpdate()->first();
                if (!$lockedDebit || $lockedDebit->status === 'successful') {
                    return;
                }

                $recipientWallet = Wallet::where('user_id', $recipient->id)->lockForUpdate()->firstOrFail();
                $recipientBefore = bcadd((string) $recipientWallet->amount, '0', 2);
                $recipientAfter  = bcadd($recipientBefore, $amountStr, 2);

                DB::table('wallets')
                    ->where('id', $recipientWallet->id)
                    ->update([
                        'amount'     => $recipientAfter,
                        'updated_at' => now(),
                    ]);

                $lockedDebit->update([
                    'status'            => 'successful',
                    'paid_at'           => now(),
                    'provider_response' => $body,
                ]);

                TransactionLog::create([
                    'user_id'               => $recipient->id,
                    'wallet_id'             => $recipientWallet->id,
                    'type'                  => 'credit',
                    'category'              => 'wallet_transfer_in',
                    'service_type'          => 'in_app_transfer',
                    'amount'                => $amountStr,
                    'charges'               => '0.00',
                    'amount_before'         => $recipientBefore,
                    'amount_after'          => $recipientAfter,
                    'transaction_reference' => $reference . '-IN',
                    'idempotency_key'       => $idempotencyKey ? $idempotencyKey . '-IN' : null,
                    'status'                => 'successful',
                    'provider'              => 'safehaven',
                    'channel'               => 'internal',
                    'currency'              => 'NGN',
                    'fee_sweep_status'      => 'skipped_no_fee',
                    'paid_at'               => now(),
                    'ip_address'            => request()->ip(),
                    'description'           => "Received from {$sender->first_name}",
                    'payload'               => [
                        'p2p_safehaven'     => true,
                        'parent_reference'  => $reference,
                        'sender_id'         => $sender->id,
                        'recipient_id'      => $recipient->id,
                        'sender_account'    => $senderAccount,
                        'recipient_account' => $recipientAccount,
                    ],
                    'provider_response'     => $body,
                ]);
            });

            $this->invalidateSnapshotCache($senderVa);
            $this->invalidateSnapshotCache($recipientVa);
            $this->trackTransferActivity($sender, $recipient, $amount, $reference, $idempotencyKey);

            PaymentLogger::log("[IN-APP-P2P-{$reference}] SafeHaven sub-account P2P transfer completed", [
                'sender_id'    => $sender->id,
                'recipient_id' => $recipient->id,
                'amount'       => $amountStr,
            ]);

            return [
                'success'     => true,
                'sender'      => $sender,
                'recipient'   => $recipient,
                'amount'      => $amount,
                'reference'   => $reference,
                'new_balance' => (float) $senderAfter,
            ];
        }

        // 3B. Definitive 4xx rejection (excluding transient 408/425/429 and duplicate code 94) -> Refund Sender
        if (
            !$transportError &&
            $httpStatus >= 400 &&
            $httpStatus < 500 &&
            !in_array($httpStatus, [408, 425, 429], true) &&
            $responseCode !== '94'
        ) {
            $errMsg = (string) ($body['message'] ?? $providerData['responseMessage'] ?? 'Transfer rejected by provider.');
            $this->refundSenderP2p($debitLog, $sender, $amountStr, $errMsg, $body);

            return [
                'success'     => false,
                'message'     => $errMsg,
                'status_code' => 400,
            ];
        }

        // 3C. Timeout / 5xx / 202 / 30 / 94 -> Keep Sender debited in 'processing'; webhook settles Receiver
        $debitLog->update([
            'status'            => 'processing',
            'provider_response' => $body ?: ['http_status' => $httpStatus, 'transport_error' => $transportError],
        ]);

        PaymentLogger::warning("[IN-APP-P2P-{$reference}] Ambiguous SafeHaven response; left in processing", [
            'http_status'   => $httpStatus,
            'response_code' => $responseCode,
        ]);

        return [
            'success'     => true,
            'pending'     => true,
            'reference'   => $reference,
            'new_balance' => (float) $senderAfter,
            'message'     => 'Transfer is being processed and will complete shortly.',
        ];
    }

    /**
     * Local-only atomic in-app transfer (used when global auto-sweep is ON or provider is not SafeHaven).
     */
    private function executeLocalOnlyTransfer(
        User $sender,
        User $recipient,
        float $amount,
        string $amountStr,
        ?string $idempotencyKey,
        array $validated
    ): array {
        return DB::transaction(function () use ($sender, $recipient, $amount, $amountStr, $idempotencyKey, $validated) {
            PaymentLogger::log("[IN-APP-TRANSFER] Processing local transfer for sender {$sender->id} to recipient {$recipient->id} - Amount: {$amountStr}", [
                'correlation_id' => $idempotencyKey,
            ]);

            $wallets         = $this->lockWalletsSequentially($sender, $recipient);
            $senderWallet    = $wallets['sender'];
            $recipientWallet = $wallets['recipient'];

            [$limitOk, $limitMessage] = TransactionLog::checkLimits($sender, $amount, $senderWallet);
            if (!$limitOk) {
                throw new TransferException($limitMessage ?: 'Transaction limit exceeded.', 403);
            }

            $senderBalanceBefore    = bcadd((string) $senderWallet->amount, '0', 2);
            $recipientBalanceBefore = bcadd((string) $recipientWallet->amount, '0', 2);

            if (bccomp($senderBalanceBefore, $amountStr, 2) < 0) {
                throw new TransferException('Insufficient balance.', 400);
            }

            $this->isDuplicateTransfer($sender, $amount);

            $senderBalanceAfter    = bcsub($senderBalanceBefore, $amountStr, 2);
            $recipientBalanceAfter = bcadd($recipientBalanceBefore, $amountStr, 2);

            DB::table('wallets')
                ->where('id', $senderWallet->id)
                ->where('amount', '>=', $amountStr)
                ->update(['amount' => $senderBalanceAfter, 'updated_at' => now()]);

            DB::table('wallets')
                ->where('id', $recipientWallet->id)
                ->update(['amount' => $recipientBalanceAfter, 'updated_at' => now()]);

            $reference = Utility::txRef("in-app", "internal", true, $recipient->first_name);

            $this->logTransferTransaction(
                $sender,
                $recipient,
                $amount,
                $reference,
                $idempotencyKey,
                (float) $senderBalanceBefore,
                (float) $recipientBalanceBefore,
                (float) $senderBalanceAfter,
                (float) $recipientBalanceAfter
            );

            $this->trackTransferActivity($sender, $recipient, $amount, $reference, $idempotencyKey);

            return [
                'success'     => true,
                'sender'      => $sender,
                'recipient'   => $recipient,
                'amount'      => $amount,
                'reference'   => $reference,
                'new_balance' => (float) $senderBalanceAfter,
            ];
        });
    }

    private function refundSenderP2p(
        TransactionLog $debitLog,
        User $sender,
        string $amountStr,
        string $reason,
        ?array $providerBody = null
    ): void {
        DB::transaction(function () use ($debitLog, $sender, $amountStr, $reason, $providerBody) {
            $locked = TransactionLog::whereKey($debitLog->id)->lockForUpdate()->first();
            if (!$locked || $locked->status !== 'pending') {
                return;
            }

            $wallet = Wallet::where('user_id', $sender->id)->lockForUpdate()->first();
            if ($wallet) {
                $restored = bcadd(bcadd((string) $wallet->amount, '0', 2), $amountStr, 2);
                DB::table('wallets')
                    ->where('id', $wallet->id)
                    ->update(['amount' => $restored, 'updated_at' => now()]);
            }

            $locked->update([
                'status'            => 'failed',
                'provider_response' => $providerBody ?? ['error' => $reason],
            ]);
        });
    }

    private function invalidateSnapshotCache(object $virtualAccount): void
    {
        $raw = $virtualAccount->raw_response ?? null;
        if (is_string($raw) && $raw !== '') {
            $raw = json_decode($raw, true);
            if (is_string($raw) && $raw !== '') {
                $raw = json_decode($raw, true);
            }
        }

        $accountId = is_array($raw) ? trim((string) ($raw['_id'] ?? '')) : '';
        if ($accountId !== '') {
            Cache::forget("safehaven:account_snapshot:{$accountId}");
        }
    }

    /**
     * Prevents Deadlocks by sorting User IDs before locking rows
     */
    private function lockWalletsSequentially(User $sender, User $recipient): array
    {
        $ids = collect([$sender->id, $recipient->id])->sort()->values();

        $wallets = Wallet::whereIn('user_id', $ids)
            ->lockForUpdate()
            ->get()
            ->keyBy('user_id');

        $sWallet = $wallets->get($sender->id);
        $rWallet = $wallets->get($recipient->id);

        if (!$sWallet || !$rWallet) {
            throw new TransferException('Account wallet not found.', 404);
        }
        if ($sWallet->status === 'locked') {
            throw new TransferException('Your wallet is restricted.', 423);
        }
        if ($rWallet->status === 'locked') {
            throw new TransferException('Recipient wallet is frozen.', 423);
        }

        return ['sender' => $sWallet, 'recipient' => $rWallet];
    }

    /**
     * Records the dual-entry transaction logs
     */
    private function logTransferTransaction($sender, $recipient, $amount, $ref, $key, $sBef, $rBef, $sAft, $rAft): void
    {
        $common = [
            'transaction_reference' => $ref,
            'idempotency_key'       => $key,
            'status'                => 'successful',
            'currency'              => 'NGN',
            'channel'               => 'internal',
            'fee_sweep_status'      => 'skipped_no_fee',
            'ip_address'            => request()->ip(),
        ];

        TransactionLog::create(array_merge($common, [
            'user_id'       => $sender->id,
            'category'      => 'wallet_transfer_out',
            'wallet_id'     => $sender->wallet->id,
            'type'          => 'debit',
            'amount'        => $amount,
            'amount_before' => $sBef,
            'amount_after'  => $sAft,
            'description'   => "Transfer to {$recipient->first_name}",
        ]));

        TransactionLog::create(array_merge($common, [
            'user_id'               => $recipient->id,
            'wallet_id'             => $recipient->wallet->id,
            'type'                  => 'credit',
            'category'              => 'wallet_transfer_in',
            'transaction_reference' => $ref . '-IN',
            'idempotency_key'       => $key ? $key . '-IN' : null,
            'amount'                => $amount,
            'amount_before'         => $rBef,
            'amount_after'          => $rAft,
            'description'           => "Received from {$sender->first_name}",
        ]));
    }

    private function verifyTransactionPin($user, string $pin): bool
    {
        return password_verify($pin, $user->pin);
    }


    private function validateAndSanitizeAmount($amount): string
    {
        if (!is_numeric($amount) || (float) $amount <= 0) {
            throw new TransferException('Invalid amount.', 400);
        }
        return number_format(round((float) $amount, 2), 2, '.', '');
    }

    private function validateRecipient(string $identifier, User $sender): User
    {
        $recipient = User::where('email', $identifier)->first();
        if (!$recipient) {
            throw new TransferException('Recipient not found.', 404);
        }
        if ($recipient->id === $sender->id) {
            throw new TransferException('Self-transfer is not allowed.', 400);
        }
        return $recipient;
    }

    private function isDuplicateTransfer($sender, $amount): void
    {
        $exists = TransactionLog::where('user_id', $sender->id)
            ->where('category', 'wallet_transfer_out')
            ->where('amount', $amount)
            ->where('created_at', '>', now()->subMinutes(1))
            ->exists();

        if ($exists) {
            throw new TransferException('Potential duplicate detected. Please wait 2 minutes.', 429);
        }
    }

    private function sendTransferNotifications(array $data): void
    {
        try {
            $data['sender']->notify(new InAppTransferSentNotification($data['recipient'], $data['amount'], $data['reference'], $data['new_balance']));
            $data['recipient']->notify(new InAppTransferReceivedNotification($data['sender'], $data['amount'], $data['reference']));
        } catch (\Exception $e) {
            PaymentLogger::error('Notification failure: ' . $e->getMessage());
        }
    }

    private function trackTransferActivity($sender, $recipient, $amount, $ref, $key): void
    {
        $this->tracker->track('wallet_transfer', "Sent ₦$amount to {$recipient->first_name}", [
            'sender_id'       => $sender->id,
            'recipient_id'    => $recipient->id,
            'reference'       => $ref,
            'idempotency_key' => $key,
        ]);
    }

    private function successResponse(array $result): JsonResponse
    {
        return response()->json([
            'status'  => true,
            'message' => 'Transfer successful',
            'data'    => [
                'reference'   => $result['reference'],
                'new_balance' => $result['new_balance'],
            ],
        ], 200);
    }

    private function errorResponse(string $message, int $code): JsonResponse
    {
        return response()->json(['status' => false, 'message' => $message], $code);
    }
}
