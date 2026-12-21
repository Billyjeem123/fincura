<?php

namespace App\Http\Controllers\v1\Payment;

use App\Exceptions\SafeHavenException;
use App\Exceptions\TransferException;
use App\Helpers\PaymentLogger;
use App\Helpers\Utility;
use App\Http\Controllers\Controller;
use App\Http\Requests\SafeHavenTransferRequest;
use App\Models\PlatformFee;
use App\Models\SafeHavenTransaction;
use App\Models\Settings;
use App\Models\TransactionFee;
use App\Models\TransactionLog;
use App\Models\User;
use App\Models\Wallet;
use App\Services\FraudDetectionService;
use App\Services\SafeHavenApiService;
use App\Services\SafeHavenRevenueSweepService;
use App\Services\SafeHavenSettlementService;
use Exception;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;


class SafeHavenTransferController extends Controller
{
    protected SafeHavenApiService $service;
    private SafeHavenRevenueSweepService $revenueSweepService;

    public function __construct(
        SafeHavenApiService          $service,
        SafeHavenRevenueSweepService $revenueSweepService
    )
    {
        $this->service = $service;
        $this->revenueSweepService = $revenueSweepService;
    }

    public function transferToBank(SafeHavenTransferRequest $request)
    {
        Utility::ensureIsNotRateLimited();

        $validated = $request->validated();
        $result = $this->processTransfer($validated);
        $isSuccess = $result['success'] ?? $result['status'] ?? false;

        if ($isSuccess) {
            return response()->json([
                'success' => true,
                'message' => $result['message'] ?? 'Transfer successful',
                'data' => $result['data'] ?? null
            ], 200);
        }

        return response()->json([
            'success' => false,
            'message' => $result['message'] ?? 'Transfer failed',
            'data' => $result['data'] ?? [],
        ], $result['status_code'] ?? 400);
    }


    /**
     * @throws LockTimeoutException
     */
    public function processTransfer(array $data): array
    {
        $user = Auth::user();
        $idempotencyKey = request()->attributes->get('idempotency_key');

        # 0. Strict input sanity checks (prevents rounding arbitrage & type errors)
        $rawAmount = trim((string) ($data['amount'] ?? ''));
        if (!preg_match('/^\d+(\.\d{1,2})?$/', $rawAmount) || bccomp($rawAmount, '1', 2) < 0) {
            return [
                'success' => false,
                'message' => 'Invalid transfer amount. Maximum of 2 decimal places allowed.',
                'data' => [],
                'status_code' => 422,
            ];
        }
        $normalizedAmount = bcadd($rawAmount, '0', 2);
        $data['amount'] = $normalizedAmount;

        if (!is_string($data['transaction_pin'] ?? null) || trim($data['transaction_pin']) === '') {
            return [
                'success' => false,
                'message' => 'Invalid transaction PIN',
                'data' => [],
                'status_code' => 403,
            ];
        }

        PaymentLogger::log('[SAFEHAVEN-TRANSFER] Initiate transfer pipeline', [
            'correlation_id' => $idempotencyKey,
            'user_id' => $user->id,
            'amount' => $normalizedAmount,
            'account_number' => $data['account_number'] ?? null,
            'bank_code' => $data['bank_code'] ?? null,
        ]);

        $authCheck = $this->verifyTransactionAuthenticity($user, $data, $idempotencyKey);
        if ($authCheck) {
            PaymentLogger::log('[SAFEHAVEN-TRANSFER] Authenticity check failed or idempotency intercept', [
                'correlation_id' => $idempotencyKey,
                'user_id' => $user->id,
                'result' => $authCheck,
            ]);
            return $authCheck;
        }

        return Utility::executeWithWalletLock(function () use ($user, $data, $idempotencyKey, $normalizedAmount) {

            # Re-verify user-scoped idempotency inside the wallet lock to eliminate TOCTOU race
            if ($idempotencyKey) {
                $existingTx = TransactionLog::where('user_id', $user->id)
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();
                if ($existingTx) {
                    return [
                        'success' => true,
                        'message' => 'Transaction already processed successfully',
                        'data' => [
                            'transaction_reference' => $existingTx->transaction_reference,
                            'status' => $existingTx->status,
                            'amount' => $existingTx->amount,
                            'category' => $existingTx->category,
                        ],
                    ];
                }
            }

            $extra = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $data['account_name'] ?? ''));
            $reference = $this->generateReference($extra);

            # 1. Verify PIN
            if (!$this->verifyTransactionPin($user, $data['transaction_pin'])) {
                return [
                    'success' => false,
                    'message' => "Invalid transaction PIN",
                    'data' => [],
                    'status_code' => 403,
                ];
            }

            # 1b. Guard: if a BillVault user's Nomba -> SafeHaven balance migration failed/is still pending,
            # return a friendly message before hitting SafeHaven with an unfunded sub-account.
            $shouldAutoSweep = filter_var(Settings::get('should_sweep', false), FILTER_VALIDATE_BOOLEAN);
            if (
                config('app.name') === 'BillVault'
                && !$shouldAutoSweep
                && !$user->has_received_migration_transfer
                && \App\Models\MigrationRefunds::where('user_id', $user->id)->where('status', 'pending')->exists()
            ) {
                return [
                    'success' => false,
                    'message' => 'Your wallet balance migration is currently in progress. Please try again shortly.',
                    'data' => [],
                    'status_code' => 422,
                ];
            }

            # 2. Check transaction limits
            [$limitOk, $limitMessage] = TransactionLog::checkLimits($user, (float) $normalizedAmount);
            if (!$limitOk) {
                return [
                    'success' => false,
                    'message' => $limitMessage,
                    'data' => [],
                    'status_code' => 422,
                ];
            }

            # 3. Duplicate and fraud checks (fail closed)
            try {
                $this->isDuplicateTransfer($user, $normalizedAmount, $data['account_number'], $data['bank_code']);
            } catch (Throwable $securityEx) {
                PaymentLogger::warning('[SAFEHAVEN-TRANSFER] Blocked by duplicate/fraud check', [
                    'user_id' => $user->id,
                    'reason' => $securityEx->getMessage(),
                ]);
                return [
                    'success' => false,
                    'message' => $securityEx->getMessage(),
                    'data' => [],
                    'status_code' => $securityEx->getCode() === 429 ? 429 : 403,
                ];
            }

            # 4. Calculate fees (fail closed on DB errors)
            try {
                $feeCalculation = $this->calculateTransactionFee('safehaven', 'transfer', $normalizedAmount);
            } catch (Throwable $feeEx) {
                PaymentLogger::error('[SAFEHAVEN-TRANSFER] Fee calculation failed - aborting transfer', [
                    'user_id' => $user->id,
                    'error' => $feeEx->getMessage(),
                ]);
                return [
                    'success' => false,
                    'message' => 'Unable to calculate transfer fee. Please try again.',
                    'data' => [],
                    'status_code' => 500,
                ];
            }

            $feeAmount = bcadd((string) ($feeCalculation['fee'] ?? '0'), '0', 2);
            $totalAmount = bcadd($normalizedAmount, $feeAmount, 2);

            # 5. External lookups BEFORE acquiring DB row lock (Name Enquiry + Bank Name)
            $nameEnquiryResult = $this->service->nameEnquiry(
                $data['account_number'],
                $data['bank_code']
            );

            if (!$nameEnquiryResult || !isset($nameEnquiryResult['data']['sessionId'])) {
                return [
                    'success' => false,
                    'message' => 'Unable to verify account details. Please check and try again.',
                    'data' => [],
                    'status_code' => 422,
                ];
            }

            $sessionId = $nameEnquiryResult['data']['sessionId'];
            $verifiedAccountName = $nameEnquiryResult['data']['accountName'] ?? $data['account_name'];
            $bank_name = $this->service->getBankNameByCode($data['bank_code']);

            #  Variables passed across phases
            $transaction = null;
            $safeHavenTransaction = null;
            $startingBalance = '0.00';
            $balanceAfterTransfer = '0.00';
            $balanceAfterTotal = '0.00';

            # =========================================================================
            # PHASE 1: ATOMIC PRE-DEBIT & TRANSACTION INITIALIZATION (Fast DB Lock)
            # =========================================================================
            try {
                $preDebitResult = DB::transaction(function () use (
                    $feeAmount,
                    $user,
                    $data,
                    $reference,
                    $normalizedAmount,
                    $totalAmount,
                    $sessionId,
                    $verifiedAccountName,
                    $bank_name
                ) {
                    #  Lock wallet row exclusively to check balance safely
                    $wallet = Wallet::where('user_id', $user->id)->lockForUpdate()->first();

                    if (!$wallet) {
                        throw new HttpException(404, "Wallet not found for user ID: {$user->id}");
                    }

                    $startingBalance = bcadd((string) $wallet->amount, '0', 2);

                    if (bccomp($startingBalance, $totalAmount, 2) < 0) {
                        throw new HttpException(422, "Insufficient wallet balance");
                    }

                    $balanceAfterTransfer = bcsub($startingBalance, $normalizedAmount, 2);
                    $balanceAfterTotal = bcsub($startingBalance, $totalAmount, 2);

                    #  Atomic wallet debit with affected-row verification (no raw SQL concatenation)
                    $affected = Wallet::where('id', $wallet->id)
                        ->where('amount', '>=', $totalAmount)
                        ->decrement('amount', (float) $totalAmount);

                    if ($affected !== 1) {
                        throw new HttpException(422, "Insufficient wallet balance");
                    }

                    #  Create pending logs inside transaction
                    $transaction = $this->createTransactionLog($user, [
                        'amount' => $normalizedAmount,
                        'accountNumber' => $data['account_number'],
                        'accountName' => $verifiedAccountName,
                        'bankCode' => $data['bank_code'],
                        'charges' => $feeAmount,
                        'merchantTxRef' => $reference,
                        'total_amount' => $totalAmount,
                        'senderName' => trim($user->first_name . " " . $user->last_name),
                        'narration' => $data['narration'] ?? '',
                        'bank_name' => $bank_name,
                    ], $reference, 'pending');

                    $safeHavenTransaction = $this->createSafeHavenTransaction($transaction, $reference, $data, 'pending');

                    return [
                        'transaction' => $transaction,
                        'safeHavenTransaction' => $safeHavenTransaction,
                        'startingBalance' => $startingBalance,
                        'balanceAfterTransfer' => $balanceAfterTransfer,
                        'balanceAfterTotal' => $balanceAfterTotal,
                        'walletId' => $wallet->id,
                    ];
                });

                $transaction = $preDebitResult['transaction'];
                $safeHavenTransaction = $preDebitResult['safeHavenTransaction'];
                $startingBalance = $preDebitResult['startingBalance'];
                $balanceAfterTransfer = $preDebitResult['balanceAfterTransfer'];
                $balanceAfterTotal = $preDebitResult['balanceAfterTotal'];

            } catch (Throwable $e) {
                PaymentLogger::error('[SAFEHAVEN-TRANSFER] Pre-debit DB transaction failed', [
                    'error' => $e->getMessage(),
                    'user_id' => $user->id
                ]);

                return [
                    'success' => false,
                    'message' => $e instanceof HttpException ? $e->getMessage() : 'Unable to process transfer. Please try again.',
                    'data' => [],
                    'status_code' => $e instanceof HttpException ? $e->getStatusCode() : 500,
                ];
            }

            # =========================================================================
            # PHASE 2: EXTERNAL API CALL (Executed outside active DB transaction)
            # =========================================================================
            $debitAccount = $this->service->resolveDebitAccount($user);
            $transferParams = [
                'session_id' => $sessionId,
                'account_number' => $data['account_number'],
                'bank_code' => $data['bank_code'],
                'amount' => $data['amount'],
                'debit_account_number' => $debitAccount,
                'narration' => $data['narration'] ?? "",
                'payment_reference' => $reference,
                'save_beneficiary' => false,
            ];

            try {
                $response = $this->service->executeTransfer($transferParams);
            } catch (Throwable $apiEx) {
                #  Catch hard network timeout/exceptions, wrap into an ambiguous failure
                $response = [
                    'statusCode' => 500,
                    'message' => 'Provider timeout: ' . $apiEx->getMessage()
                ];
            }

            $statusCode = $response['statusCode'] ?? 500;

            # =========================================================================
            # PHASE 3: POST-DISPATCH STATE RESOLUTION (Fast DB Transaction)
            # =========================================================================
            try {
                #  3A. Hard Rejection by Provider (4xx Client Errors) -> Idempotent Locked Refund
                if (in_array($statusCode, [400, 401, 403, 422], true)) {
                    $errorData = $response ?? ['message' => 'Transfer rejected by provider'];

                    DB::transaction(function () use ($user, $totalAmount, $transaction, $errorData) {
                        $lockedTx = TransactionLog::whereKey($transaction->id)->lockForUpdate()->first();
                        if (!$lockedTx || $lockedTx->status !== 'pending') {
                            return;
                        }

                        $lockedWallet = Wallet::where('user_id', $user->id)->lockForUpdate()->first();
                        if ($lockedWallet) {
                            $lockedWallet->increment('amount', (float) $totalAmount);
                            $this->updateTransactionFailed($lockedTx, $errorData, (float) $lockedWallet->fresh()->amount);
                        } else {
                            $this->updateTransactionFailed($lockedTx, $errorData);
                        }
                    });

                    PaymentLogger::error('[SAFEHAVEN-TRANSFER] Transfer rejected by provider', ['data' => $response]);

                    return [
                        'success' => false,
                        'message' => $errorData['message'] ?? $errorData['error'] ?? 'Transfer failed. Please try again.',
                        'data' => [],
                        'status_code' => 422,
                    ];
                }

                #  3B. Ambiguous/Provider Server Error (5xx or Timeouts) -> Mark Processing (No Refund)
                if (!$response || $statusCode != 200) {
                    $errorData = $response ?? ['message' => 'No response received from SafeHaven'];

                    $transaction->update([
                        'status' => 'processing',
                        'amount_before' => $startingBalance,
                        'amount_after' => $balanceAfterTotal,
                        'provider_response' => $errorData
                    ]);

                    $this->invalidateSafeHavenSnapshot($user);

                    return [
                        'success' => true,
                        'message' => 'Transfer is processing. We will confirm the final status shortly.',
                        'data' => ['reference' => $reference]
                    ];
                }

                #  3C. Transfer Successfully Executed -> Finalize Success Logs
                $responseData = $response['data'] ?? [];

                DB::transaction(function () use (
                    $transaction,
                    $response,
                    $safeHavenTransaction,
                    $startingBalance,
                    $balanceAfterTransfer,
                    $balanceAfterTotal,
                    $feeAmount,
                    $feeCalculation
                ) {

                    $this->updateTransactionSuccess(
                        $transaction,
                        $response,
                        $safeHavenTransaction,
                        $startingBalance,
                        $balanceAfterTotal
                    );

                    if ($feeAmount > 0) {
                        $this->recordFeeTransactionOnly(
                            $transaction,
                            $feeCalculation,
                            'safehaven',
                            $balanceAfterTransfer,
                            $balanceAfterTotal
                        );
                    }
                });

                $this->invalidateSafeHavenSnapshot($user);
                $this->dispatchRevenueSweep($transaction, $feeCalculation, $debitAccount, $reference, $user);

                // Sync SafeHaven outbound VAT (e.g. ₦0.75), Stamp Duty, and NIP Commission absorption
                // immediately using the synchronous POST /transfers response (idempotent with webhook fallback).
                if (!empty($responseData) && is_array($responseData)) {
                    try {
                        app(\App\Services\SafeHavenOutboundSubsidizationService::class)->executeOutboundSubsidy(
                            $responseData,
                            $user,
                            $transaction
                        );
                    } catch (Throwable $subsidyEx) {
                        PaymentLogger::error('[SAFEHAVEN-TRANSFER] Post-transfer outbound subsidy/VAT sync failed (webhook/reconciler will retry)', [
                            'transaction_id' => $transaction->id,
                            'reference'      => $reference,
                            'error'          => $subsidyEx->getMessage(),
                        ]);
                    }
                }

                try {
                    event(new \App\Events\PushNotificationEvent(
                        $user,
                        'Debit Notification',
                        '₦' . number_format((float) $data['amount'], 2) . " successfully sent to {$verifiedAccountName}",
                        ['category' => 'transaction']
                    ));
                } catch (Throwable) {
                }

                return [
                    'success' => true,
                    'message' => 'Transfer completed successfully',
                    'data' => [
                        'reference' => $reference,
                        'amount' => $data['amount'],
                        'fee' => $feeAmount,
                        'total' => $totalAmount,
                        'account_name' => $verifiedAccountName,
                        'account_number' => $data['account_number'],
                        'bank_code' => $data['bank_code'],
                        'transaction_reference' => $responseData['transactionReference'] ?? $reference,
                    ]
                ];

            } catch (Throwable $e) {
                #  Critical Fallback Safety Net: Ensure transaction is logged as processing if post-dispatch update fails
                PaymentLogger::error('[SAFEHAVEN-TRANSFER] Critical post-dispatch update error', [
                    'error' => $e->getMessage(),
                    'reference' => $reference
                ]);

                $transaction->update([
                    'status' => 'processing',
                    'provider_response' => ['system_error' => $e->getMessage()]
                ]);

                return [
                    'success' => true,
                    'message' => 'Transfer dispatched and processing.',
                    'data' => ['reference' => $reference]
                ];
            }

        }, 'TRANSFER', $idempotencyKey);
    }


    private function updateTransactionFailed($transaction, $errorMessage, float $currentBalance = null): void
    {
        $walletBalance = $currentBalance ?? $transaction->wallet->fresh()->amount;

        $transaction->update([
            'status' => 'failed',
            'amount_before' => $walletBalance,
            'amount_after' => $walletBalance,
            'provider_response' => array_merge(
                is_array($transaction->payload) ? $transaction->payload : [],
                [
                    'failed_at' => now()->toDateTimeString(),
                    'error_message' => $errorMessage
                ]
            )
        ]);
    }

    private function isDuplicateTransfer($sender, $amount, string $accountNumber, string $bankCode): void
    {
        $exists = TransactionLog::where('user_id', $sender->id)
            ->where('amount', $amount)
            ->where('category', 'external_bank_transfer')
            ->where('payload->accountNumber', $accountNumber)
            ->where('payload->bankCode', $bankCode)
            ->where('created_at', '>', now()->subMinutes(1))
            ->exists();

        if ($exists) throw new Exception('Potential duplicate detected. Please wait 1 minute.', 429);
    }

    private function generateReference(string $extra): string
    {
        return Utility::txRef("bank-transfer", "safehaven", false, $extra);
    }

    private function verifyTransactionPin($user, string $pin): bool
    {
        return password_verify($pin, $user->pin);
    }

    private function createTransactionLog(User $user, array $transferData, string $reference, string $status)
    {
        unset($transferData['transaction_pin']);
        $wallet = $user->wallet;

        return TransactionLog::create([
            'user_id' => $user->id,
            'wallet_id' => $wallet->id,
            'type' => 'debit',
            'category' => 'external_bank_transfer',
            'charges' => $transferData['charges'],
            'amount' => $transferData['amount'],
            'transaction_reference' => $reference,
            'service_type' => 'external_bank_transfer',
            'amount_before' => $wallet->amount,
            'amount_after' => $wallet->amount,
            'status' => $status,
            'idempotency_key' => request()->attributes->get('idempotency_key'),
            'provider' => 'safehaven',
            'channel' => 'safehaven_transfer',
            'currency' => 'NGN',
            'image' => $this->getBankLogoByCode($transferData['bankCode']),
            'description' => 'Sent to ' . $transferData['accountName'],
            'payload' => $transferData,
        ]);
    }

    private function performFraudChecks(User $sender, float $amount, string $identifier = null): void
    {
        $fraudCheck = $this->fraudDetection->checkTransaction($sender, $amount, 'debit', [
            'recipient' => $identifier
        ]);

        if (!$fraudCheck['passed']) {
            throw new Exception($fraudCheck['message'] ?? 'Blocked by security policy.');
        }
    }

    public function getBankLogoByCode($code)
    {
        $banks = json_decode(file_get_contents(public_path('banks.json')), true);
        foreach ($banks as $bank) {
            if ($bank['code'] === $code) {
                return $bank['logo'];
            }
        }

        return null;
    }

    private function createSafeHavenTransaction($transaction, string $reference, array $transferData, string $status)
    {
        return SafeHavenTransaction::create([
            'transaction_log_id' => $transaction->id,
            'reference' => $reference,
            'merchant_tx_ref' => "null",
            'order_id' => "null",
            'amount' => $transferData['amount'],
            'status' => $status,
            'metadata' => json_encode([
                'type' => 'transfer',
                'account_number' => $transferData['account_number'],
                'account_name' => $transferData['account_name'],
                'bank_code' => $transferData['bank_code']
            ]),
        ]);
    }

    private function updateTransactionSuccess(
        $transaction,
        array $transferResponse,
        $safeHaveTransaction,
        $amountBefore,
        $amountAfter
    ): void
    {
        $data = $transferResponse['data'] ?? [];
        $transaction->update([
            'status' => 'success',
            'amount_before' => $amountBefore,
            'amount_after' => $amountAfter,
            'provider_response' => array_merge(
                is_array($transaction->payload) ? $transaction->payload : [],
                [
                    'completed_at' => now()->toDateTimeString(),
                    'safehaven_response' => $transferResponse
                ]
            )
        ]);

        $safeHaveTransaction->update([
            'session_id' => $data['sessionId'] ?? null,
            'transaction_log_id' => $transaction->id,
            'safe_haven_transaction_id' => $data['_id'] ?? null,
            'payment_reference' => $data['paymentReference'] ?? null,
            'name_enquiry_reference' => $data['nameEnquiryReference'] ?? null,
            'transfer_type' => $data['type'] ?? null,
            'provider' => $data['provider'] ?? null,
            'provider_channel' => $data['providerChannel'] ?? null,
            'credit_account_name' => $data['creditAccountName'] ?? null,
            'credit_account_number' => $data['creditAccountNumber'] ?? null,
            'debit_account_name' => $data['debitAccountName'] ?? null,
            'debit_account_number' => $data['debitAccountNumber'] ?? null,
            'narration' => $data['narration'] ?? null,
            'response_code' => $data['responseCode'] ?? null,
            'response_message' => $data['responseMessage'] ?? null,
            'status' => strtolower($data['status'] ?? 'completed'),
            'is_reversed' => (bool)($data['isReversed'] ?? false),
            'reversal_reference' => $data['reversalReference'] ?? null,
            'approved_at' => now(),
            'metadata' => $transferResponse,
        ]);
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

    private function recordFeeTransactionOnly($transaction, $feeCalculation, $provider, $balanceBeforeTotal, $balanceAfterTotal): void
    {
        if (!$feeCalculation['success'] || ($feeCalculation['fee'] ?? 0) <= 0) {
            return;
        }

        $transferAmount = $transaction->amount;
        $feeAmount = $feeCalculation['fee'];

        $feeBalanceBefore = $balanceBeforeTotal;
        $feeBalanceAfter = $balanceAfterTotal;

        $feeTransaction = $this->createCompletedFeeTransaction(
            $transaction->user,
            $transaction,
            $feeAmount,
            $transaction->transaction_reference,
            $feeCalculation,
            $provider,
            $feeBalanceBefore,
            $feeBalanceAfter
        );

        PaymentLogger::log('Fee transaction recorded (wallet already debited)', [
            'fee_transaction_id' => $feeTransaction->id,
            'parent_transaction_id' => $transaction->id,
            'fee_amount' => $feeAmount,
            'fee_percentage' => $feeCalculation['fee_percentage'] ?? 0,
            'balance_before_fee' => $feeBalanceBefore,
            'balance_after_fee' => $feeBalanceAfter,
            'transfer_amount' => $transferAmount,
            'total_debited' => $transferAmount + $feeAmount
        ]);
    }

    private function createCompletedFeeTransaction($user, $mainTransaction, $feeAmount, $reference, $feeCalculation, $provider, $balanceBefore, $balanceAfter)
    {
        return PlatformFee::create([
            'transaction_id' => $mainTransaction->id,
            'user_id' => $user->id,
            'fee_amount' => $feeAmount,
            'fee_percentage' => $feeCalculation['fee_percentage'] ?? 0,
            'provider' => $provider,
            'transaction_type' => $this->getTransactionType($mainTransaction),
        ]);

    }

    private function calculateTransactionFee($provider, $type, $amount): array
    {
        // Intentionally no catch-to-zero: a DB failure must abort the transfer rather than silently waiving fees.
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
                'fee_type' => 'flat',
                'fee_rule_id' => null,
            ];
        }

        $fee = $feeRule->fee;

        return [
            'success' => true,
            'message' => 'Fee calculated successfully',
            'fee' => (float) $fee,
            'fee_type' => 'flat',
            'fee_rule_id' => $feeRule->id,
            'amount_range' => [
                'min' => $feeRule->min,
                'max' => $feeRule->max,
            ],
        ];
    }

    protected function verifyTransactionAuthenticity(User $user, array $data, ?string $idempotencyKey): ?array
    {
        if ($idempotencyKey) {
            # Scope idempotency lookup strictly to the authenticated user (prevents cross-user IDOR)
            $existingTransaction = TransactionLog::where('user_id', $user->id)
                ->where('idempotency_key', $idempotencyKey)
                ->first();

            if ($existingTransaction) {
                return [
                    'success' => true,
                    'message' => 'Transaction already processed successfully',
                    'data' => [
                        'transaction_reference' => $existingTransaction->transaction_reference,
                        'status' => $existingTransaction->status,
                        'amount' => $existingTransaction->amount,
                        'category' => $existingTransaction->category,
                    ],
                ];
            }
        }

        if (!$user->virtual_accounts || $user->virtual_accounts->isEmpty()) {
            return [
                'success' => false,
                'message' => 'User virtual account not found',
                'status_code' => 422,
            ];
        }

        $targetAccount = (string) ($data['account_number'] ?? '');

        # Block self-transfer across ALL of the user's virtual accounts
        $isOwnAccount = $user->virtual_accounts->contains('account_number', $targetAccount)
            || $user->allVirtualAccounts()->where('account_number', $targetAccount)->exists();

        if ($isOwnAccount) {
            return [
                'success' => false,
                'message' => 'Self transfer is prohibited',
                'status_code' => 422,
            ];
        }

        # Block transfers to internal platform system accounts
        $systemAccounts = array_filter(array_map('strval', [
            Settings::get('safehaven_revenue_account'),
            Settings::get('safehaven_sweep_account'),
            Settings::get('safehaven_fee_absorption_account'),
            config('services.safehaven_api.default_account'),
        ]));

        if ($targetAccount !== '' && in_array($targetAccount, $systemAccounts, true)) {
            return [
                'success' => false,
                'message' => 'Transfer to this destination account is prohibited',
                'status_code' => 422,
            ];
        }

        return null;
    }


    /**
     * @throws Exception
     */
    private function dispatchRevenueSweep($transaction, array $feeCalculation, ?string $creditAccountNumber, string $reference, $user): void
    {
        $fee = $feeCalculation['fee'] ?? 0;

        $this->revenueSweepService->executeTransfer(
            fee: $fee,
            data: [
                'service_type' => $transaction->category ?? 'vending',
                'sub_account_number' => $creditAccountNumber,
                'reference_prefix' => 'SWP',
                'narration' => "Platform Fee Deduction - Txn #{$reference}",
            ],
            user: $user,
            transaction: $transaction
        );
    }

    private function invalidateSafeHavenSnapshot(User $user): void
    {
        SafeHavenSettlementService::invalidateAccountSnapshotForUser($user);
    }


}
