<?php

namespace App\Http\Controllers\v1\Payment;

use App\Exceptions\APIException;
use App\Helpers\PaymentLogger;
use App\Helpers\Utility;
use App\Http\Controllers\Controller;
use App\Http\Requests\GlobalRequest;
use App\Models\TransactionLog;
use App\Models\User;
use App\Services\ActivityTracker;
use App\Services\FraudDetectionService;
use App\Services\PaystackTransferService;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;

class PaystackTransferController extends Controller
{
    private PaystackTransferService $transferService;
    private FraudDetectionService $fraudDetection;
    public ActivityTracker $tracker;

    public function __construct(
        PaystackTransferService $transferService,
        FraudDetectionService $fraudDetection,
        ActivityTracker $tracker
    ) {
        $this->transferService = $transferService;
        $this->fraudDetection = $fraudDetection;
        $this->tracker = $tracker;
    }

    public function transferToBank(GlobalRequest $request): JsonResponse|array
    {
        $user = Auth::user();
        $validated = $request->validated();
        $idempotencyKey = $request->attributes->get('idempotency_key');

        Utility::ensureIsNotRateLimited();

        # 1. Verify PIN
        if (!$this->verifyTransactionPin($user, $validated['transaction_pin'])) {
            return Utility::outputData(false, 'Invalid transaction PIN', null, 403);
        }

        # 2. Authenticity & Idempotency check
        $authCheck = $this->verifyTransactionAuthenticity($user, $validated, $idempotencyKey);
        if ($authCheck) {
            return Utility::outputData(
                $authCheck['success'],
                $authCheck['message'],
                $authCheck['data'] ?? null,
                $authCheck['success'] ? 200 : 400
            );
        }

        # 3. Transaction limits check
        [$limitOk, $limitMessage] = TransactionLog::checkLimits($user, $validated['amount']);
        if (!$limitOk) {
            return Utility::outputData(false, $limitMessage, [], 403);
        }

        # 4. Duplicate & Fraud checks
        try {
            $this->isDuplicateTransfer($user, $validated['amount'], $validated['account_number'], $validated['bank_code']);
            $this->performFraudChecks($user, $validated['amount'], $validated['account_number']);
        } catch (Exception $e) {
            return Utility::outputData(false, $e->getMessage(), [], $e->getCode() ?: 400);
        }

        # 5. Acquire Wallet Lock and process transfer
        return Utility::executeWithWalletLock(function () use ($user, $validated, $idempotencyKey) {

            $transferData = [
                'amount'          => $validated['amount'],
                'account_number'  => $validated['account_number'],
                'bank_code'       => $validated['bank_code'],
                'account_name'    => $validated['account_name'],
                'bank_name'       => $validated['bank_name'] ?? null,
                'narration'       => $validated['narration'] ?? '',
                'idempotency_key' => $idempotencyKey,
            ];

            $result = $this->transferService->transferToBank($user, $transferData);

            return Utility::outputData(
                $result['success'],
                $result['message'] ?? ($result['success'] ? 'Transfer successful' : 'Transfer failed'),
                $result['data'] ?? null,
                $result['success'] ? 200 : 400
            );

        }, 'TRANSFER', $idempotencyKey);
    }

    public function getBanks()
    {
        return $this->transferService->getBanks();
    }

    public function resolveAccount(GlobalRequest $request): JsonResponse
    {
        $validated = $request->validated();

        return $this->transferService->resolveAccountNumber(
            $validated['account_number'],
            $validated['bank_code']
        );
    }

    private function verifyTransactionPin($user, string $pin): bool
    {
        return password_verify($pin, $user->pin);
    }

    public function verifyTransferStatus($reference)
    {
        return $this->transferService->verifyTransfer($reference);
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

        if ($exists) throw new Exception('Potential duplicate detected. Please wait 5 minutes.', 429);
    }

    private function performFraudChecks(User $sender, float $amount, string $identifier = null): void
    {
        $fraudCheck = $this->fraudDetection->checkTransaction($sender, $amount, 'debit', [
            'recipient' => $identifier
        ]);

        if (!$fraudCheck['passed']) {
            throw new Exception($fraudCheck['message'] ?? 'Blocked by security policy.', 403);
        }
    }

    protected function verifyTransactionAuthenticity(User $user, array $data, ?string $idempotencyKey): ?array
    {
        if ($idempotencyKey) {
            $existingTransaction = TransactionLog::where('idempotency_key', $idempotencyKey)->first();

            if ($existingTransaction) {
                PaymentLogger::log('Idempotent request detected', [
                    'user_id'                 => $user->id,
                    'idempotency_key'         => $idempotencyKey,
                    'existing_transaction_id' => $existingTransaction->id
                ]);

                return [
                    'success' => true,
                    'message' => 'Transaction already processed',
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
