<?php

namespace App\Http\Controllers\v1\Payment;

use App\Helpers\PaymentLogger;
use App\Helpers\Utility;
use App\Http\Controllers\Controller;
use App\Http\Requests\NombaTransferRequest;
use App\Models\NombaTransaction;
use App\Models\PlatformFee;
use App\Models\TransactionFee;
use App\Models\TransactionLog;
use App\Models\User;
use App\Models\Wallet;
use App\Services\FraudDetectionService;
use App\Services\NombaService;
use Exception;
use GuzzleHttp\Exception\TransferException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;


class NombaTransferController extends Controller
{
    protected NombaService $nombaService;
    protected FraudDetectionService $fraudDetection;

    public function __construct(FraudDetectionService $fraudDetection, NombaService $nombaService)
    {
        $this->nombaService = $nombaService;
        $this->fraudDetection = $fraudDetection;
    }

    public function transferToBank(NombaTransferRequest $request)
    {
        Utility::ensureIsNotRateLimited();

        $result = $this->processTransfer($request->validated());
        $isSuccess = $result['success'] ?? $result['status'] ?? false;

        if ($isSuccess) {
            return response()->json([
                'success' => true,
                'message' => $result['message'] ?? 'Transfer successful',
                'data'    => $result['data'] ?? null
            ]);
        }

        return response()->json([
            'success' => false,
            'message' => $result['message'] ?? 'Transfer failed',
            'data'    => []
        ], $result['status_code'] ?? 400);
    }

    /**
     * Executes Nomba transfer pipeline with decoupled DB transactions and API calls.
     * @throws Exception
     */
    public function processTransfer(array $data): array
    {
        $user = Auth::user();
        $idempotencyKey = request()->attributes->get('idempotency_key');

        PaymentLogger::log("[TRANSFER] Request received for user {$user->id}", [
            'amount'         => $data['amount'],
            'account'        => $data['account_number'],
            'correlation_id' => $idempotencyKey
        ]);

        $authCheck = $this->verifyTransactionAuthenticity($user, $data, $idempotencyKey);
        if ($authCheck) {
            PaymentLogger::error("[TRANSFER] Auth check failed", ['user_id' => $user->id, 'response' => $authCheck]);
            return $authCheck;
        }

        return Utility::executeWithWalletLock(function () use ($user, $data, $idempotencyKey) {

            $extra = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $data['account_name']));
            $reference = $this->generateReference($extra);

            $payload = [
                'amount'          => $data['amount'],
                'accountNumber'   => $data['account_number'],
                'accountName'     => $data['account_name'],
                'bankCode'        => $data['bank_code'],
                'merchantTxRef'   => $reference,
                'senderName'      => trim($user->first_name . " " . $user->last_name),
                'narration'       => $data['narration'] ?? '',
                'transaction_pin' => $data['transaction_pin'],
            ];

            # 1. Validation & Pre-checks
            if (!$this->verifyTransactionPin($user, $payload['transaction_pin'])) {
                PaymentLogger::warning("[TRANSFER] Invalid PIN attempt", ['user_id' => $user->id, 'reference' => $reference]);
                return ['status' => false, 'message' => "Invalid transaction PIN", 'data' => []];
            }

            [$limitOk, $limitMessage] = TransactionLog::checkLimits($user, $data['amount']);
            if (!$limitOk) {
                PaymentLogger::warning("[TRANSFER] Limit check failed", ['user_id' => $user->id, 'message' => $limitMessage]);
                return ['status' => false, 'message' => $limitMessage, 'data' => []];
            }

            $this->isDuplicateTransfer($user, $data['amount'], $data['account_number'], $data['bank_code']);
            $this->performFraudChecks($user, $data['amount'], $data['account_number']);

            $feeCalculation = $this->calculateTransactionFee('nomba', 'transfer', $payload['amount']);
            $feeAmount = (float) ($feeCalculation['fee'] ?? 0);
            $transferAmount = (float) $data['amount'];
            $totalAmount = (float) bcadd((string) $transferAmount, (string) $feeAmount, 2);

            PaymentLogger::log("[TRANSFER] Pre-processing complete. Attempting wallet lock.", [
                'reference'       => $reference,
                'total_deduction' => $totalAmount,
                'correlation_id'  => $idempotencyKey
            ]);

            // Scope variables across pipeline phases
            $transaction = null;
            $nombaTransaction = null;
            $startingBalance = 0;
            $balanceAfterTransfer = 0;
            $balanceAfterTotal = 0;

            # =========================================================================
            # PHASE 1: ATOMIC PRE-DEBIT & TRANSACTION INITIALIZATION (Fast DB Lock)
            # =========================================================================
            try {
                $preDebitResult = DB::transaction(function () use (
                    $user,
                    $payload,
                    $reference,
                    $transferAmount,
                    $totalAmount
                ) {
                    // Exclusive row-level lock on the user's wallet
                    $wallet = Wallet::where('user_id', $user->id)->lockForUpdate()->first();

                    if (!$wallet) {
                        throw new HttpException(404, "Wallet not found");
                    }

                    $availableBalance = $wallet->amount - $wallet->locked_amount;
                    if ($totalAmount > $availableBalance) {
                        throw new HttpException(422, "Insufficient available balance");
                    }

                    $startingBalance = (float) $wallet->amount;
                    $balanceAfterTransfer = $startingBalance - $transferAmount;
                    $balanceAfterTotal = $startingBalance - $totalAmount;

                    // Atomic wallet debit executed immediately inside fast DB transaction
                    $safeTotal = round((float) $totalAmount, 2);
                    $debitedRows = Wallet::where('id', $wallet->id)
                        ->where('amount', '>=', $safeTotal)
                        ->decrement('amount', $safeTotal);

                    if ($debitedRows === 0) {
                        throw new HttpException(422, "Insufficient available balance");
                    }

                    // Write initial pending transaction logs
                    $transaction = $this->createTransactionLog($user, $payload, $reference, 'pending');
                    $nombaTransaction = $this->createNombaTransaction($transaction, $reference, $payload, 'pending');

                    return [
                        'transaction'          => $transaction,
                        'nombaTransaction'     => $nombaTransaction,
                        'startingBalance'      => $startingBalance,
                        'balanceAfterTransfer' => $balanceAfterTransfer,
                        'balanceAfterTotal'    => $balanceAfterTotal,
                        'walletId'             => $wallet->id,
                    ];
                });

                $transaction = $preDebitResult['transaction'];
                $nombaTransaction = $preDebitResult['nombaTransaction'];
                $startingBalance = $preDebitResult['startingBalance'];
                $balanceAfterTransfer = $preDebitResult['balanceAfterTransfer'];
                $balanceAfterTotal = $preDebitResult['balanceAfterTotal'];

            } catch (Throwable $e) {
                PaymentLogger::error('[NOMBA-TRANSFER] Pre-debit DB transaction failed', [
                    'error'   => $e->getMessage(),
                    'user_id' => $user->id
                ]);

                return [
                    'status'  => false,
                    'message' => $e->getMessage(),
                    'data'    => []
                ];
            }

            # =========================================================================
            # PHASE 2: EXTERNAL API CALL (Executed outside active DB transaction)
            # =========================================================================
            PaymentLogger::log("[TRANSFER] Wallet debited and logs created. Calling Nomba API.", ['reference' => $reference]);

            try {
                $response = $this->nombaService->makeAuthenticatedRequest('POST', '/transfers/bank', $payload);
            } catch (Throwable $apiEx) {
                $response = null;
                PaymentLogger::error("[TRANSFER] Nomba API connection exception", ['error' => $apiEx->getMessage()]);
            }

            # =========================================================================
            # PHASE 3: POST-DISPATCH STATE RESOLUTION (Fast DB Transaction)
            # =========================================================================
            // 3A. Handle Null Response (Timeout / Connection Dropped)
            if (!$response) {
                PaymentLogger::warning("[TRANSFER] No response from Nomba. Marking as Processing.", ['reference' => $reference]);

                $transaction->update([
                    'status'            => 'processing',
                    'provider_response' => 'Timeout or Connection Error'
                ]);

                return [
                    'status'  => true,
                    'message' => 'Transfer is being processed. Please check back shortly.',
                    'data'    => ['reference' => $reference]
                ];
            }

            $resData = $response->json();
            $statusCode = $response->status();
            $nombaCode = $resData['code'] ?? $statusCode;

            try {
                // 3B. Handle Success / Processing (200, 201, 202, '00')
                if (in_array($nombaCode, [200, 201, 202, '00'], true) || in_array($statusCode, [200, 201, 202], true)) {
                    PaymentLogger::log("[TRANSFER] Nomba accepted request.", ['code' => $nombaCode, 'reference' => $reference]);

                    DB::transaction(function () use (
                        $transaction,
                        $resData,
                        $startingBalance,
                        $balanceAfterTransfer,
                        $balanceAfterTotal,
                        $feeAmount,
                        $feeCalculation,
                        $idempotencyKey
                    ) {
                        $this->syncSuccessfulTransaction(
                            $transaction,
                            $resData,
                            $feeCalculation,
                            $startingBalance,
                            $balanceAfterTransfer,
                            $balanceAfterTotal,
                            $feeAmount,
                            $idempotencyKey
                        );
                    });

                    return $this->formatTransferResponse(true, 'Transfer initiated successfully', $resData['data'] ?? []);
                }

                // 3C. Handle Definitive Failures (4xx Client Errors) -> Instant Wallet Refund
                if (in_array($statusCode, [400, 401, 403, 422])) {
                    PaymentLogger::error("[TRANSFER] Definitive failure. Reversing wallet.", [
                        'reference'   => $reference,
                        'status_code' => $statusCode,
                        'response'    => $resData
                    ]);

                    DB::transaction(function () use ($user, $totalAmount, $transaction, $resData) {
                        Wallet::where('user_id', $user->id)->increment('amount', round((float) $totalAmount, 2));

                        $this->updateTransactionFailed($transaction, $resData);
                    });

                    return [
                        'status'      => false,
                        'message'     => $resData['description'] ?? $resData['message'] ?? 'Transfer failed.',
                        'status_code' => $statusCode
                    ];
                }

                // 3D. Handle Provider Server Errors (500s) - Leave debited for webhook reconciliation
                PaymentLogger::error("[TRANSFER] Ambiguous provider error (500). Keeping wallet debited.", [
                    'reference'   => $reference,
                    'status_code' => $statusCode
                ]);

                $transaction->update([
                    'status'            => 'processing',
                    'provider_response' => $response->body()
                ]);

                return [
                    'status'  => true,
                    'message' => 'Provider is currently slow. We will confirm the status shortly.',
                    'data'    => ['reference' => $reference]
                ];

            } catch (Throwable $e) {
                PaymentLogger::error('[NOMBA-TRANSFER] Post-dispatch resolution exception', [
                    'error'     => $e->getMessage(),
                    'reference' => $reference
                ]);

                $transaction->update([
                    'status'            => 'processing',
                    'provider_response' => ['system_error' => $e->getMessage()]
                ]);

                return [
                    'status'  => true,
                    'message' => 'Transfer is processing. We will update the status shortly.',
                    'data'    => ['reference' => $reference]
                ];
            }

        }, 'TRANSFER', $idempotencyKey);
    }

    protected function formatTransferResponse(bool $success, string $message, array $data = []): array
    {
        return [
            'success' => $success,
            'message' => $message,
            'data'    => $data
        ];
    }

    protected function syncSuccessfulTransaction(
        $transaction,
        $responseData,
        $feeCalculation,
        $startingBalance,
        $balanceAfterTransfer,
        $balanceAfterTotal,
        $feeAmount,
        $idempotencyKey
    ): void {
        $user = $transaction->user;

        $this->updateTransactionSuccess($transaction, $responseData, $startingBalance, $balanceAfterTransfer);

        if ($feeAmount > 0) {
            $this->recordFeeTransactionOnly(
                $transaction,
                $feeCalculation,
                'nomba',
                $balanceAfterTransfer,
                $balanceAfterTotal
            );
        }

        PaymentLogger::log("[TRANSFER-SUCCESS] Ref: {$transaction->transaction_reference} for User: {$user->id}", [
            'correlation_id' => $idempotencyKey
        ]);
    }

    private function isDuplicateTransfer($sender, $amount, string $accountNumber, string $bankCode): void
    {
        $exists = TransactionLog::where('user_id', $sender->id)
            ->where('amount', $amount)
            ->where('category', 'external_bank_transfer')
            ->where('payload->accountNumber', $accountNumber)
            ->where('payload->bankCode', $bankCode)
            ->where('created_at', '>', now()->subMinutes(5))
            ->exists();

        if ($exists) {
            throw new HttpException(429, 'Potential duplicate detected. Please wait 5 minutes.');
        }
    }

    private function updateTransactionFailed($transaction, $errorMessage): void
    {
        $walletBalance = $transaction->wallet->fresh()->amount;

        $transaction->update([
            'status'            => 'failed',
            'amount_before'     => $walletBalance,
            'amount_after'      => $walletBalance,
            'provider_response' => array_merge(
                is_array($transaction->payload) ? $transaction->payload : [],
                [
                    'failed_at'     => now()->toDateTimeString(),
                    'error_message' => $errorMessage
                ]
            )
        ]);
    }

    private function generateReference(string $extra): string
    {
        return Utility::txRef("bank-transfer", "nomba", false, $extra);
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
            'user_id'               => $user->id,
            'wallet_id'             => $wallet->id,
            'type'                  => 'debit',
            'category'              => 'external_bank_transfer',
            'amount'                => $transferData['amount'],
            'transaction_reference' => $reference,
            'service_type'          => 'external_bank_transfer',
            'amount_before'         => $wallet->amount,
            'amount_after'          => $wallet->amount,
            'status'                => $status,
            'idempotency_key'       => request()->attributes->get('idempotency_key'),
            'provider'              => 'nomba',
            'channel'               => 'nomba_transfer',
            'currency'              => 'NGN',
            'image'                 => $this->getBankLogoByCode($transferData['bankCode']),
            'description'           => 'Sent to ' . $transferData['accountName'],
            'payload'               => $transferData,
        ]);
    }

    private function performFraudChecks(User $sender, float $amount, string $identifier = null): void
    {
        $fraudCheck = $this->fraudDetection->checkTransaction($sender, $amount, 'debit', [
            'recipient' => $identifier
        ]);

        if (!$fraudCheck['passed']) {
            throw new HttpException(403, $fraudCheck['message'] ?? 'Blocked by security policy.');
        }
    }

    public function getBankLogoByCode($code)
    {
        $banksPath = public_path('banks.json');
        if (file_exists($banksPath)) {
            $banks = json_decode(file_get_contents($banksPath), true) ?? [];
            foreach ($banks as $bank) {
                if (($bank['code'] ?? null) === $code) {
                    return $bank['logo'];
                }
            }
        }

        return request()->image;
    }

    private function createNombaTransaction($transaction, string $reference, array $transferData, string $status)
    {
        return NombaTransaction::create([
            'transaction_id'  => $transaction->id,
            'reference'       => $reference,
            'merchant_tx_ref' => "null",
            'order_id'        => "null",
            'amount'          => $transferData['amount'],
            'status'          => $status,
            'metadata'        => json_encode([
                'type'           => 'transfer',
                'account_number' => $transferData['accountNumber'],
                'account_name'   => $transferData['accountName'],
                'bank_code'      => $transferData['bankCode']
            ]),
        ]);
    }

    private function updateTransactionSuccess($transaction, $transferResponse, $amountBefore, $amountAfter): void
    {
        $transaction->update([
            'status'            => 'success',
            'amount_before'     => $amountBefore,
            'amount_after'      => $amountAfter,
            'provider_response' => array_merge(
                is_array($transaction->payload) ? $transaction->payload : [],
                [
                    'completed_at'   => now()->toDateTimeString(),
                    'nomba_response' => $transferResponse
                ]
            )
        ]);
    }

    private function getTransactionType($transaction): string
    {
        $typeMapping = [
            'deposit'    => 'deposit',
            'transfer'   => 'transfer',
            'withdrawal' => 'withdrawal',
            'payment'    => 'payment',
        ];

        return $typeMapping[$transaction->category] ?? 'other';
    }

    private function recordFeeTransactionOnly($transaction, $feeCalculation, $provider, $balanceBeforeTotal, $balanceAfterTotal): void
    {
        if (!$feeCalculation['success'] || ($feeCalculation['fee'] ?? 0) <= 0) {
            return;
        }

        $feeAmount = (float) $feeCalculation['fee'];

        $feeTransaction = $this->createCompletedFeeTransaction(
            $transaction->user,
            $transaction,
            $feeAmount,
            $transaction->transaction_reference,
            $feeCalculation,
            $provider,
            $balanceBeforeTotal,
            $balanceAfterTotal
        );

        PaymentLogger::log('Fee transaction recorded (wallet already debited)', [
            'fee_transaction_id'    => $feeTransaction->id,
            'parent_transaction_id' => $transaction->id,
            'fee_amount'            => $feeAmount,
            'fee_percentage'        => $feeCalculation['fee_percentage'] ?? 0,
            'balance_before_fee'    => $balanceBeforeTotal,
            'balance_after_fee'     => $balanceAfterTotal,
        ]);
    }

    private function createCompletedFeeTransaction($user, $mainTransaction, $feeAmount, $reference, $feeCalculation, $provider, $balanceBefore, $balanceAfter)
    {
        // Appended -FEE suffix to enforce database unique reference constraints
        $feeTransaction = TransactionLog::create([
            'user_id'               => $user->id,
            'wallet_id'             => $user->wallet->id,
            'type'                  => 'debit',
            'amount'                => $feeAmount,
            'category'              => 'charges',
            'image'                 => Utility::getIconForServiceType('charges'),
            'transaction_reference' => $reference . '-FEE',
            'service_type'          => 'transaction_fee',
            'amount_before'         => $balanceBefore,
            'amount_after'          => $balanceAfter,
            'status'                => 'successful',
            'provider'              => $provider,
            'channel'               => $provider,
            'currency'              => "NGN",
            'description'           => "Charges",
            'paid_at'               => now(),
            'payload'               => [
                'parent_transaction_id' => $mainTransaction->id,
                'fee_calculation'       => $feeCalculation,
                'processed_at'          => now()->toDateTimeString(),
            ],
        ]);

        PlatformFee::create([
            'transaction_id'   => $mainTransaction->id,
            'user_id'          => $user->id,
            'fee_amount'       => $feeAmount,
            'fee_percentage'   => $feeCalculation['fee_percentage'] ?? 0,
            'provider'         => $provider,
            'transaction_type' => $this->getTransactionType($mainTransaction),
        ]);

        return $feeTransaction;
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
                    'success'     => true,
                    'message'     => "No fee structure configured for {$provider} {$type} - proceeding with zero fee",
                    'fee'         => 0,
                    'fee_type'    => 'flat',
                    'fee_rule_id' => null,
                ];
            }

            return [
                'success'      => true,
                'message'      => 'Fee calculated successfully',
                'fee'          => (float) $feeRule->fee,
                'fee_type'     => 'flat',
                'fee_rule_id'  => $feeRule->id,
                'amount_range' => [
                    'min' => $feeRule->min,
                    'max' => $feeRule->max,
                ],
            ];
        } catch (Exception $e) {
            PaymentLogger::error('Fee calculation error - proceeding with zero fee', [
                'provider' => $provider,
                'type'     => $type,
                'amount'   => $amount,
                'error'    => $e->getMessage()
            ]);

            return [
                'success'     => true,
                'message'     => 'Fee calculation failed - proceeding with zero fee',
                'fee'         => 0,
                'fee_type'    => 'flat',
                'fee_rule_id' => null,
            ];
        }
    }

    protected function verifyTransactionAuthenticity(User $user, array $data, ?string $idempotencyKey): ?array
    {
        if ($idempotencyKey) {
            $existingTransaction = TransactionLog::where('user_id', $user->id)
                ->where('idempotency_key', $idempotencyKey)
                ->first();

            if ($existingTransaction) {
                PaymentLogger::log('Idempotent request detected', [
                    'user_id'                 => $user->id,
                    'idempotency_key'         => $idempotencyKey,
                    'existing_transaction_id' => $existingTransaction->id
                ]);

                return [
                    'success' => true,
                    'message' => 'Transaction already processed successfully',
                    'data'    => [
                        'transaction_reference' => $existingTransaction->transaction_reference,
                        'status'                => $existingTransaction->status,
                        'amount'                => $existingTransaction->amount,
                        'category'              => $existingTransaction->category,
                    ],
                ];
            }
        }

        if (!$user->virtual_accounts || $user->virtual_accounts->isEmpty()) {
            return [
                'success' => false,
                'message' => 'User virtual account not found',
            ];
        }

        $firstAccountNumber = $user->virtual_accounts->first()->account_number ?? null;
        if ($firstAccountNumber === $data['account_number']) {
            return [
                'success' => false,
                'message' => 'Self transfer is prohibited',
            ];
        }

        return null;
    }
}
