<?php

namespace App\Http\Controllers\v1\Payment;

use App\Helpers\PaymentLogger;
use App\Helpers\Utility;
use App\Http\Controllers\Controller;
use App\Http\Requests\NinePsbTransferRequest;
use App\Http\Requests\NombaTransferRequest;
use App\Models\NinePsbTransaction;
use App\Models\PlatformFee;
use App\Models\TransactionLog;
use App\Models\VirtualAccount;
use App\Models\Wallet;
use App\Services\NinePaymentService;
use Exception;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;


class NinePsbTransferController extends Controller
{
    protected NinePaymentService $nineService;

    private string $merchantId = 'YOUR_MERCHANT_ID';
    private string $merchantName = 'YOUR_MERCHANT_NAME';

    public function __construct(NinePaymentService $nineService)
    {
        $this->nineService = $nineService;
    }

    /**
     * Entry point: transfer to other bank (9PSB -> Other bank via NIP)
     *
     * @throws Exception
     */
    public function transferToBank(NinePsbTransferRequest $request)
    {
        $validated = $request->validated();

        Utility::ensureIsNotRateLimited();

        $result = $this->processTransfer($validated);

        if ($result['success']) {
            return response()->json([
                'success' => true,
                'message' => 'Transfer successful',
                'data' => $result['data'] ?? []
            ]);
        }

        return response()->json($result, $result['status'] ?? 422);
    }

    /**
     * Process transfer
     *
     * @param array $data
     * @return array
     * @throws Exception
     */
    public function processTransfer(array $data): array
    {
        $user = Auth::user();
        $reference = $this->generateReference();

        $payload = [
            'amount' => (float) $data['amount'],
            'accountNumber' => $data['account_number'],
            'accountName' => $data['account_name'],
            'bankCode' => $data['bank_code'],
            'merchantTxRef' => $reference,
            'narration' => $data['narration'] ?? '',
        ];

        #  1. Verify PIN
        if (!$this->verifyTransactionPin($user, $data['transaction_pin'])) {
            return [
                'success' => false,
                'message' => "Invalid transaction PIN",
                'data' => [],
                'status' => 403
            ];
        }

        #  2. Check limits
        [$limitOk, $limitMessage] = TransactionLog::checkLimits($user, $payload['amount']);
        if (!$limitOk) {
            return [
                'success' => false,
                'message' => $limitMessage,
                'data' => [],
                'status' => 422
            ];
        }

        #  3. Verify user has a 9PSB virtual account BEFORE locking wallet funds
        $ninePsbAccount = VirtualAccount::where('user_id', $user->id)
            ->where('provider', '9psb')
            ->first();
        if (!$ninePsbAccount) {
            return [
                'success' => false,
                'message' => 'You do not have a 9PSB wallet account. Please complete KYC to create one.',
                'data' => [],
                'status' => 422
            ];
        }

        #  4. Fee calculation
        $feeCalculation = $this->calculateTransactionFee('9psb', 'transfer', $payload['amount']);
        $totalAmount = $payload['amount'] + ($feeCalculation['fee'] ?? 0);

        #  5. Lock wallet
        $wallet = $this->lockWalletForBankTransfer($user, $totalAmount, $reference);

        #  6. Create transaction log
        $transaction = $this->createTransactionLog($user, $payload, $reference, 'pending');

        #  7. Create provider-specific transaction record
        $this->createNinePsbTransaction($transaction, $reference, $payload, 'pending');


        #  8. Build 9PSB payload per docs: wallet_other_banks

        $firstVirtualAccount = $user->virtual_accounts->first();
        $firstAccountNumber = $firstVirtualAccount?->account_number;
        $firstAccountName   = $firstVirtualAccount?->account_name;


        $ninePayload = [
            'customer' => [
                'account' => [
                    'bank' => $payload['bankCode'],          # e.g., "120001"
                    'name' => $payload['accountName'],        # e.g., "receiver John Doe"
                    'number' => $payload['accountNumber'],   # beneficiary account
                    'senderaccountnumber' => $firstAccountNumber, # sender account
                    'sendername' => $firstAccountName   # sender name
                ]
            ],
            'narration' => $payload['narration'],           # e.g., "Test Transfer"
            'order' => [
                'amount' => (string) $payload['amount'],    # e.g., "1000"
                'country' => 'NGA',
                'currency' => 'NGN',
                'description' => $payload['description'] ?? 'TEST TRANSFER'
            ],
            'transaction' => [
                'reference' => $reference                  # e.g., "202412170543900000"
            ],
            'merchant' => [
                'isFee' => false,
//                'merchantFeeAccount' => $payload['merchantFeeAccount'] ?? '1100015137',
//                'merchantFeeAmount' => $payload['merchantFeeAmount'] ?? '16.13'
            ]
        ];


        #  8. Call 9PSB
        try {
                $response = $this->nineService->makeAuthenticatedRequest('POST', '/waas/api/v1/wallet_other_banks', $ninePayload);
            if ($response && $response->successful()) {
                $resp = $response->json();

                #  9PSB uses responseCode (00 success) and or status field
                $responseCode = $resp['responseCode'] ?? ($resp['data']['responseCode'] ?? null);
                $status = $resp['status'] ?? null;

                #  Successful immediate
                if (($responseCode === '00') || (strtoupper($status) === 'SUCCESS')) {
                    $balanceBeforeTotal = $wallet->fresh()->amount;
                    $this->debitAndUnlockWallet($wallet, $totalAmount, $reference);
                    $this->updateTransactionSuccess($transaction, $resp);

                    $balanceAfterTotal = $wallet->fresh()->amount;
                    $this->recordFeeTransactionOnly($transaction, $feeCalculation, '9psb', $balanceBeforeTotal, $balanceAfterTotal);

                    PaymentLogger::log('9PSB Transfer initiated successfully', ['user_id' => $user->id, 'reference' => $reference, 'response' => $resp]);

                    return [
                        'success' => true,
                        'message' => 'Transfer initiated successfully',
                        'data' => $resp['data'] ?? $resp
                    ];
                }

                #  Codes that require TSQ per docs: 09, 96, 97, 99, 98 and 96 appears twice — include known ones
                $tsqRequiredCodes = ['09', '96', '97', '99', '98'];
                if (in_array($responseCode, $tsqRequiredCodes, true) || strtoupper($status) === 'PENDING') {
                    #  Immediately attempt TSQ
                    $tsqResult = $this->performTsq($reference, $payload['amount'], 'OTHER_BANKS', $payload['accountNumber']);

                    if ($tsqResult['success']) {
                        #  Treat as success if TSQ confirmed success
                        $balanceBeforeTotal = $wallet->fresh()->amount;
                        $this->debitAndUnlockWallet($wallet, $totalAmount, $reference);
                        $this->updateTransactionSuccess($transaction, $tsqResult['response']);
                        $balanceAfterTotal = $wallet->fresh()->amount;
                        $this->recordFeeTransactionOnly($transaction, $feeCalculation, '9psb', $balanceBeforeTotal, $balanceAfterTotal);

                        return [
                            'success' => true,
                            'message' => 'Transfer confirmed by TSQ',
                            'data' => $tsqResult['response']['data'] ?? $tsqResult['response']
                        ];
                    }

                    #  TSQ did not confirm success -> leave as pending; will be resolved via settlement/reconciliation
                    #  Unlock funds? Doc states reversal only by settlement if TSQ cannot return 00 — so we keep pending and return status
                    PaymentLogger::error('9PSB transfer returned pending and TSQ did not confirm success', ['reference' => $reference, 'user_id' => $user->id, 'initial_response' => $resp, 'tsq' => $tsqResult]);

                    return [
                        'success' => false,
                        'message' => 'Transfer is pending. TSQ did not confirm success. It will be reconciled via settlement if required.',
                        'data' => $resp,
                        'status' => 202
                    ];
                }

                #  Generic API failure: unlock funds and mark failed
                $errorData = $resp;
                #  Unlock funds
                $this->unlockFundsOnFailure($wallet, $totalAmount, $reference);
                $this->updateTransactionFailed($transaction, $errorData['message'] ?? 'Transfer failed');

                return [
                    'success' => false,
                    'message' => 'Transfer failed',
                    'error' => $errorData,
                    'status' => $response->status()
                ];
            }

            #  No response or unsuccessful HTTP
            $errorPayload = $response ? $response->body() : 'No response from 9PSB';
//            echo json_encode($errorPayload);
            #  Attempt unlock
            $this->unlockFundsOnFailure($wallet, $totalAmount, $reference);
            $this->updateTransactionFailed($transaction, $errorPayload);

            return [
                'success' => false,
                'message' => 'Transfer failed - no response from provider',
                'error' => $errorPayload,
                'status' => $response ? $response->status() : 500
            ];
        } catch (Exception $e) {
            #  Emergency cleanup: unlock funds
            try {
                if (isset($wallet) && $totalAmount > 0) {
                    $this->unlockFundsOnFailure($wallet, $totalAmount, $reference);
                }
            } catch (Exception $unlockEx) {
                PaymentLogger::error('Failed to unlock funds after 9PSB transfer exception', [
                    'user_id' => $user->id,
                    'reference' => $reference,
                    'error' => $unlockEx->getMessage()
                ]);
            }

            PaymentLogger::error('9PSB transfer to bank failed', [
                'user_id' => $user->id,
                'reference' => $reference,
                'payload' => $payload,
                'exception' => $e->getMessage(),
            ]);

            if (isset($transaction)) {
                $this->updateTransactionFailed($transaction, $e->getMessage());
            }

            return [
                'success' => false,
                'message' => 'An unexpected error occurred during the transfer.',
                'error' => $e->getMessage(),
                'status' => 500
            ];
        }
    }

    /**
     * Perform TSQ (Transaction Status Query) against 9PSB
     *
     * Tries once immediately; you may choose to queue additional retries.
     *
     * @param string $transactionId
     * @param float $amount
     * @param string $transactionType
     * @param string $accountNo
     * @return array
     */
    private function performTsq(string $transactionId, float $amount, string $transactionType, string $accountNo): array
    {
        try {
            # ✅ CORRECT TSQ PAYLOAD
            $tsqPayload = [
                'transactionId' => $transactionId,
                'amount' => (int) $amount,  # ✅ Integer is correct
                'transactionType' => $transactionType,
                'transactionDate' => now()->format('Y-m-d'),  # ✅ Date only, not datetime
                'accountNo' => $accountNo
            ];

            $response = $this->nineService->makeAuthenticatedRequest('POST', '/waas/api/v1/wallet_requery', $tsqPayload);

            if ($response && $response->successful()) {
                $resp = $response->json();
                $responseCode = $resp['responseCode'] ?? null;
                $status = $resp['status'] ?? null;

                if ($responseCode === '00' || strtoupper($status) === 'SUCCESS') {
                    return ['success' => true, 'response' => $resp];
                }

                return ['success' => false, 'response' => $resp];
            }

            return ['success' => false, 'response' => null];
        } catch (Exception $e) {
            PaymentLogger::error('TSQ call failed', ['transactionId' => $transactionId, 'error' => $e->getMessage()]);
            return ['success' => false, 'response' => null];
        }
    }

    /**
     * Unlock funds when transfer fails (emergency cleanup)
     */
    private function unlockFundsOnFailure(Wallet $wallet, float $amount, string $reference): void
    {
        $affected = Wallet::where('id', $wallet->id)
            ->where('locked_amount', '>=', $amount)
            ->decrement('locked_amount', $amount);

        if ($affected > 0) {
            PaymentLogger::log('Funds unlocked after transfer failure', [
                'wallet_id' => $wallet->id,
                'unlocked_amount' => $amount,
                'reference' => $reference
            ]);
        }
    }

    /**
     * Atomically debit wallet and unlock funds in a single operation
     */
    private function debitAndUnlockWallet(Wallet $wallet, float $amount, string $reference): void
    {
        $safeAmount = round($amount, 2);

        if ($wallet->locked_amount < $safeAmount) {
            throw new Exception('Locked funds are insufficient for this debit.');
        }

        $affected = DB::update(
            'UPDATE wallets SET amount = amount - ?, locked_amount = locked_amount - ?, updated_at = ? WHERE id = ? AND amount >= ? AND locked_amount >= ?',
            [$safeAmount, $safeAmount, now(), $wallet->id, $safeAmount, $safeAmount]
        );

        if ($affected === 0) {
            throw new Exception('Failed to debit wallet - insufficient funds or locked amount');
        }

        PaymentLogger::log('Wallet debited and unlocked successfully', [
            'wallet_id' => $wallet->id,
            'amount_processed' => $amount,
            'reference' => $reference
        ]);
    }

    /**
     * Lock wallet for bank transfer and validate available balance
     */
    public function lockWalletForBankTransfer($sender, float $amount, string $reference): Wallet
    {
        $wallet = Wallet::where('user_id', $sender->id)
            ->lockForUpdate()
            ->first();


        if (!$wallet) {
            throw new Exception('Wallet not found');
        }

        $availableBalance = $wallet->amount - $wallet->locked_amount;
        if ($amount > $availableBalance) {
            throw ValidationException::withMessages([
                'amount' => 'Insufficient available balance.',
            ]);
        }

        $this->lockAmount($wallet, $amount, $reference);

        return $wallet;
    }

    /**
     * Lock amount in wallet during processing
     */
    private function lockAmount(Wallet $wallet, float $amount, string $reference): void
    {
        $wallet->increment('locked_amount', $amount);
        $wallet->refresh();
        PaymentLogger::log('Amount locked in wallet', [
            'wallet_id' => $wallet->id,
            'amount_locked' => $amount,
            'total_locked' => $wallet->locked_amount,
            'reference' => $reference,
        ]);
    }

    /**
     * Update transaction records on failure
     */
    private function updateTransactionFailed($transaction, string $errorMessage): void
    {
        $transaction->update([
            'status' => 'failed',
            'provider_response' => array_merge($transaction->payload ?? [], [
                'failed_at' => now(),
                'error_message' => $errorMessage
            ])
        ]);
    }

    /**
     * Generate unique transfer reference
     */
    private function generateReference(): string
    {
        return Utility::txRef("bank-transfer", "9psb", false);
    }

    /**
     * Verify user's transaction PIN
     */
    private function verifyTransactionPin($user, string $pin): bool
    {
        #  adapt to your hashing method
        return password_verify($pin, $user->pin);
    }

    /**
     * Create transaction log
     */
    private function createTransactionLog($user, array $transferData, string $reference, string $status)
    {
        $payload = $transferData;
        unset($payload['transaction_pin']);

        return TransactionLog::create([
            'user_id' => $user->id,
            'wallet_id' => $user->wallet->id,
            'type' => 'debit',
            'category' => 'external_bank_transfer',
            'amount' => $transferData['amount'],
            'transaction_reference' => $reference,
            'service_type' => 'external_bank_transfer',
            'amount_before' => $user->wallet->amount,
            'amount_after' => $user->wallet->amount - $transferData['amount'],
            'status' => $status,
            'idempotency_key' => request()->attributes->get('idempotency_key'),
            'provider' => '9psb',
            'channel' => '9psb_transfer',
            'currency' => 'NGN',
            'image' => $this->getBankLogoByCode($transferData['bankCode']),
            'description' => 'Sent to ' . $transferData['accountName'],
            'payload' => $payload,
        ]);
    }

    /**
     * Create provider transaction record (you may prefer a dedicated NinePsbTransaction model)
     */
    private function createNinePsbTransaction($transaction, string $reference, array $transferData, string $status): void
    {
        #  Reuse NombaTransaction model or create NinePsbTransaction
        NinePsbTransaction::create([
            'transaction_id' => $transaction->id,
            'reference' => $reference,
            'merchant_tx_ref' => $reference,
            'order_id' => null,
            'amount' => $transferData['amount'],
            'status' => $status,
            'metadata' => json_encode([
                'type' => 'transfer',
                'account_number' => $transferData['accountNumber'],
                'account_name' => $transferData['accountName'],
                'bank_code' => $transferData['bankCode']
            ]),
        ]);
    }

    private function updateTransactionSuccess($transaction, $transferResponse): void
    {
        $transaction->update([
            'status' => 'success',
            'provider_response' => array_merge($transaction->payload ?? [], [
                'completed_at' => now(),
                'provider_response' => $transferResponse
            ])
        ]);
    }

    /**
     * Get bank logo by code (from public banks.json)
     */
    public function getBankLogoByCode($code)
    {
        try {
            $banks = json_decode(file_get_contents(public_path('banks.json')), true);
            foreach ($banks as $bank) {
                if (($bank['code'] ?? '') === $code) {
                    return $bank['logo'] ?? null;
                }
            }
        } catch (Exception $e) {
            PaymentLogger::error('Could not read banks.json: ' . $e->getMessage());
        }

        return request()->image ?? null;
    }

    /**
     * Calculate transaction fee
     */
    private function calculateTransactionFee($provider, $type, $amount): array
    {
        try {
            $feeRule = \App\Models\TransactionFee::where('provider', $provider)
                ->where('type', $type)
                ->where('min', '<=', $amount)
                ->where('max', '>=', $amount)
                ->first();

            if (!$feeRule) {
                return [
                    'success' => true,
                    'message' => "No fee structure configured - proceeding with zero fee",
                    'fee' => 0,
                    'fee_type' => 'flat',
                    'fee_rule_id' => null,
                ];
            }

            return [
                'success' => true,
                'message' => 'Fee calculated successfully',
                'fee' => (float) $feeRule->fee,
                'fee_type' => 'flat',
                'fee_rule_id' => $feeRule->id,
            ];
        } catch (Exception $e) {
            PaymentLogger::error('Fee calculation error', ['error' => $e->getMessage()]);
            return [
                'success' => true,
                'message' => 'Fee calculation failed - proceeding with zero fee',
                'fee' => 0,
                'fee_type' => 'flat',
                'fee_rule_id' => null,
            ];
        }
    }

    /**
     * Record fee transaction without debiting wallet (wallet already debited)
     */
    private function recordFeeTransactionOnly($transaction, $feeCalculation, $provider, $balanceBeforeTotal, $balanceAfterTotal): void
    {
        if (!($feeCalculation['success'] ?? false) || ($feeCalculation['fee'] ?? 0) <= 0) {
            return;
        }

        $transferAmount = $transaction->amount;
        $feeAmount = $feeCalculation['fee'];
        $feeBalanceBefore = $balanceBeforeTotal - $transferAmount;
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
            'fee_transaction_id' => $feeTransaction->id ?? null,
            'parent_transaction_id' => $transaction->id,
            'fee_amount' => $feeAmount,
            'total_debited' => $transferAmount + $feeAmount
        ]);
    }

    /**
     * Create completed fee transaction record
     */
    private function createCompletedFeeTransaction($user, $mainTransaction, $feeAmount, $reference, $feeCalculation, $provider, $balanceBefore, $balanceAfter)
    {
        $feeTransaction = TransactionLog::create([
            'user_id' => $user->id,
            'wallet_id' => $user->wallet->id,
            'type' => 'debit',
            'amount' => $feeAmount,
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
            'paid_at' => now(),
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

    /**
     * Map transaction category to type (used in PlatformFee)
     */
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
}
