<?php
declare(strict_types=1);

namespace App\Services;

use App\Helpers\BillLogger;
use App\Helpers\FlightLogger;
use App\Helpers\PaymentLogger;
use App\Helpers\VirtualLogger;
use App\Models\FinancialDiscrepancy;
use App\Models\Settings;
use App\Models\TransactionLog;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

class SafeHavenDisbursementService
{
    protected SafeHavenApiService $service;

    protected string $bankCode = '090286';

    private const SAFE_USER_MESSAGE =
        'Service is temporarily unavailable. Please try again in a few minutes.';

    /**
     * TransactionLog statuses eligible for outbound credit/refund/payout (fail-closed).
     */
    private const ELIGIBLE_TX_STATUSES = ['success', 'successful', 'completed', 'reversed', 'refunded'];

    /**
     * Failure classifications proven to be safe, no-debit outcomes eligible for audited retry.
     */
    private const RETRYABLE_FAILURE_CLASSES = [
        'network_timeout',
        'provider_down',
        'pre_dispatch_failure',
        'provider_rejected_retryable',
        'unclassified',
    ];

    public function __construct(SafeHavenApiService $service)
    {
        $this->service = $service;
    }

    /**
     * Disburse funds from the platform's SafeHaven revenue account into the user's
     * SafeHaven virtual account.
     *
     * @param  array  $data   Must contain `transaction_id` and `service_type` (optional `narration`).
     * @param  string $amount Exact outbound NGN amount as a decimal string.
     * @return array{success: bool, status: string, message: string, user_message: string, reference?: ?string}
     */
    public function disburse(array $data, string $amount): array
    {
        $row = null;
        $user = null;
        $revenueAccount = null;
        $paymentReference = null;
        $normalizedAmount = '0.00';
        $serviceType = $data['service_type'] ?? 'payment';
        $customNarration = isset($data['narration']) ? trim((string) $data['narration']) : null;

        $this->log('info', '[SAFEHAVEN-DISBURSE-FLOW] Step 1: Entering disbursement method.', [
            'transaction_id' => $data['transaction_id'] ?? null,
            'amount'         => $amount,
            'service_type'   => $serviceType,
        ], $serviceType);

        try {
            # 1. Validate transaction ID and positive NGN amount
            $transactionId = filter_var($data['transaction_id'] ?? null, FILTER_VALIDATE_INT);
            if ($transactionId === false || $transactionId <= 0) {
                throw new \InvalidArgumentException('A valid positive integer transaction ID is required.');
            }

            $normalizedAmount = $this->normalizeAmount($amount);
            if (bccomp($normalizedAmount, '0.00', 2) <= 0) {
                return [
                    'success'      => true,
                    'status'       => 'skipped_zero_amount',
                    'message'      => 'Skipped: no positive disbursement amount.',
                    'user_message' => '',
                ];
            }

            # Defense-in-depth: only move real NGN between platform SafeHaven account and User VA
            # when preferred_provider === 'safehaven' AND isolated sub-accounts are active (should_sweep = false).
            $preferredProvider = strtolower(trim((string) Settings::get('preferred_provider', '')));
            if ($preferredProvider !== 'safehaven') {
                TransactionLog::whereKey($transactionId)->update(['disbursement_status' => 'skipped_provider']);

                return [
                    'success'      => true,
                    'status'       => 'skipped_provider',
                    'message'      => "Skipped: preferred_provider is '{$preferredProvider}', not 'safehaven'.",
                    'user_message' => '',
                ];
            }

            if (filter_var(Settings::get('should_sweep', false), FILTER_VALIDATE_BOOLEAN)) {
                TransactionLog::whereKey($transactionId)->update(['disbursement_status' => 'skipped']);

                return [
                    'success'      => true,
                    'status'       => 'skipped_auto_sweep',
                    'message'      => 'Skipped: auto-sweep (master pool) is enabled; wallet already credited in-app.',
                    'user_message' => '',
                ];
            }

            # 2. Atomically inspect & claim the transaction with row-level locking
            $claim = DB::transaction(function () use ($transactionId, $normalizedAmount) {
                $transaction = TransactionLog::whereKey($transactionId)
                    ->lockForUpdate()
                    ->first();

                if (!$transaction) {
                    throw new \RuntimeException("Transaction log #{$transactionId} was not found.");
                }

                $status = $transaction->disbursement_status;
                $meta   = $this->decodeMeta($transaction->disbursement_meta);

                # Self-healing recovery for pre-dispatch crash limbo
                if ($status === 'processing' && empty($transaction->disbursement_reference)) {
                    $transaction->update([
                        'disbursement_status' => 'failed',
                        'disbursement_error'  => 'Reset from local processing limbo: pre-dispatch failure without provider reference.',
                        'disbursement_meta'   => array_merge($meta, [
                            'failure_classification' => 'pre_dispatch_failure',
                        ]),
                    ]);

                    $status = 'failed';
                }

                if ($status === 'completed') {
                    return ['claimed' => false, 'reason' => 'already_completed', 'transaction' => $transaction];
                }

                if (in_array($status, ['processing', 'needs_review'], true)) {
                    return ['claimed' => false, 'reason' => $status, 'transaction' => $transaction];
                }

                # Never auto-resubmit if an external transfer was already started
                if (!empty($meta['transfer_started_at'])) {
                    $transaction->update([
                        'disbursement_status' => 'needs_review',
                        'disbursement_error'  => 'Previous disbursement attempt requires provider reconciliation.',
                    ]);

                    return [
                        'claimed'     => false,
                        'reason'      => 'previous_transfer_requires_reconciliation',
                        'transaction' => $transaction,
                    ];
                }

                # Fail-closed validation: ensures local ledger & amount match before moving real cash
                $this->assertTransactionEligibleForDisbursement($transaction, $normalizedAmount);

                $nextAttempt = ((int) ($transaction->disbursement_attempts ?? 0)) + 1;

                $transaction->update([
                    'disbursement_status'   => 'processing',
                    'disbursement_error'    => null,
                    'disbursement_attempts' => $nextAttempt,
                ]);

                return [
                    'claimed'     => true,
                    'transaction' => $transaction,
                    'attempt'     => $nextAttempt,
                ];
            });

            if (!$claim['claimed']) {
                $isCompleted = $claim['reason'] === 'already_completed';

                return [
                    'success'      => $isCompleted,
                    'status'       => $claim['reason'],
                    'message'      => 'Disbursement not submitted: ' . $claim['reason'],
                    'user_message' => $isCompleted ? '' : self::SAFE_USER_MESSAGE,
                ];
            }

            /** @var TransactionLog $row */
            $row     = $claim['transaction'];
            $attempt = (int) $claim['attempt'];
            $user    = $row->user;

            return $this->dispatchClaimedDisbursement(
                row: $row,
                attempt: $attempt,
                amount: $normalizedAmount,
                serviceType: $serviceType,
                customNarration: $customNarration
            );

        } catch (Throwable $exception) {
            $this->log('error', '[SAFEHAVEN-DISBURSE-ERROR] Outbound disbursement failed.', [
                'transaction_id' => $row?->id,
                'error'          => $exception->getMessage(),
                'service_type'   => $serviceType,
            ], $serviceType);

            if ($row) {
                return $this->handleUnexpectedPostClaimException(
                    row: $row,
                    user: $user,
                    revenueAccount: $revenueAccount,
                    paymentReference: $paymentReference,
                    amount: $normalizedAmount,
                    exception: $exception,
                    serviceType: $serviceType
                );
            }

            return [
                'success'      => false,
                'status'       => 'failed',
                'message'      => $exception->getMessage(),
                'user_message' => self::SAFE_USER_MESSAGE,
                'reference'    => null,
            ];
        }
    }

    /**
     * Controlled, audited retry entry point for definitively failed disbursements.
     */
    public function retryFailedDisbursement(int $transactionId, string $amount, string $serviceType = 'payment'): array
    {
        $retryAmount = $this->normalizeAmount($amount);
        if (bccomp($retryAmount, '0.00', 2) <= 0) {
            throw new \InvalidArgumentException('Retry disbursement amount must be greater than zero.');
        }

        $claim = DB::transaction(function () use ($transactionId, $retryAmount) {
            $tx = TransactionLog::whereKey($transactionId)->lockForUpdate()->first();
            if (!$tx) {
                throw new \RuntimeException("TransactionLog #{$transactionId} not found.");
            }

            $status = (string) $tx->disbursement_status;
            $meta   = $this->decodeMeta($tx->disbursement_meta);

            if ($status === 'processing' && empty($tx->disbursement_reference)) {
                $tx->update([
                    'disbursement_status' => 'failed',
                    'disbursement_error'  => 'Reset from local processing limbo: pre-dispatch failure without provider reference.',
                    'disbursement_meta'   => array_merge($meta, [
                        'failure_classification' => 'pre_dispatch_failure',
                    ]),
                ]);

                $status = 'failed';
                $meta   = $this->decodeMeta($tx->disbursement_meta);
            }

            if ($status !== 'failed') {
                return [
                    'allowed' => false,
                    'status'  => $status,
                    'message' => "Only definitively 'failed' disbursements can be retried; current status is '{$status}'.",
                ];
            }

            $failureClass = (string) ($meta['failure_classification'] ?? 'unclassified');
            if (!in_array($failureClass, self::RETRYABLE_FAILURE_CLASSES, true)) {
                return [
                    'allowed' => false,
                    'status'  => 'failed',
                    'message' => "Failure classification '{$failureClass}' is not eligible for automated retry.",
                ];
            }

            $this->assertTransactionEligibleForDisbursement($tx, $retryAmount);

            $history   = $meta['attempt_history'] ?? [];
            $history[] = [
                'attempt'                => $tx->disbursement_attempts,
                'payment_reference'      => $tx->disbursement_reference,
                'name_enquiry_reference' => $meta['name_enquiry_reference'] ?? null,
                'transfer_started_at'    => $meta['transfer_started_at'] ?? null,
                'failed_at'              => $meta['failed_at'] ?? null,
                'failure_classification' => $failureClass,
                'error'                  => $tx->disbursement_error,
                'provider_response'      => $meta['provider_response'] ?? null,
            ];

            unset(
                $meta['transfer_started_at'],
                $meta['failed_at'],
                $meta['failure_classification'],
                $meta['payment_reference'],
                $meta['name_enquiry_reference'],
                $meta['provider_response']
            );
            $meta['attempt_history']    = $history;
            $meta['retry_initiated_at'] = now()->toISOString();

            $nextAttempt = ((int) ($tx->disbursement_attempts ?? 0)) + 1;

            $tx->update([
                'disbursement_status'    => 'processing',
                'disbursement_error'     => null,
                'disbursement_reference' => null,
                'disbursement_attempts'  => $nextAttempt,
                'disbursement_meta'      => $meta,
            ]);

            return [
                'allowed'     => true,
                'transaction' => $tx,
                'attempt'     => $nextAttempt,
            ];
        });

        if (!$claim['allowed']) {
            return [
                'success'      => false,
                'status'       => $claim['status'],
                'message'      => $claim['message'],
                'user_message' => self::SAFE_USER_MESSAGE,
            ];
        }

        /** @var TransactionLog $row */
        $row     = $claim['transaction'];
        $attempt = (int) $claim['attempt'];

        try {
            return $this->dispatchClaimedDisbursement($row, $attempt, $retryAmount, $serviceType);
        } catch (Throwable $exception) {
            return $this->handleUnexpectedPostClaimException(
                row: $row,
                user: $row->user,
                revenueAccount: null,
                paymentReference: $row->disbursement_reference,
                amount: $retryAmount,
                exception: $exception,
                serviceType: $serviceType
            );
        }
    }

    /**
     * Reconciles uncertain / in-flight disbursements against SafeHaven's transfer status endpoint.
     */
    public function reconcile(int $transactionId, string $serviceType = 'payment'): array
    {
        $row = DB::transaction(function () use ($transactionId) {
            $tx = TransactionLog::whereKey($transactionId)->lockForUpdate()->first();
            if (!$tx) {
                throw new \RuntimeException("TransactionLog #{$transactionId} not found.");
            }
            return $tx;
        });

        if ($row->disbursement_status === 'completed') {
            return ['success' => true, 'status' => 'completed', 'message' => 'Already completed.'];
        }

        if (!in_array($row->disbursement_status, ['needs_review', 'processing'], true)) {
            return [
                'success' => false,
                'status'  => (string) $row->disbursement_status,
                'message' => "Transaction is in '{$row->disbursement_status}' state and not awaiting reconciliation.",
            ];
        }

        $meta             = $this->decodeMeta($row->disbursement_meta);
        $paymentReference = trim((string) ($row->disbursement_reference ?: ($meta['payment_reference'] ?? '')));

        if ($paymentReference === '') {
            return [
                'success' => false,
                'status'  => 'needs_review',
                'message' => 'Missing paymentReference; manual investigation required.',
            ];
        }

        $user          = $row->user;
        $userAccount   = $meta['credit_account'] ?? null;
        $rawAmount     = $meta['amount'] ?? $this->resolveStoredDisbursementAmount($row);

        if ($rawAmount === null || trim((string) $rawAmount) === '') {
            return [
                'success'   => false,
                'status'    => 'needs_review',
                'message'   => 'Missing disbursement amount; manual investigation required.',
                'reference' => $paymentReference,
            ];
        }

        $amount = $this->normalizeAmount((string) $rawAmount);
        if (bccomp($amount, '0.00', 2) <= 0) {
            return [
                'success'   => false,
                'status'    => 'needs_review',
                'message'   => 'Non-positive disbursement amount recorded.',
                'reference' => $paymentReference,
            ];
        }

        $statusResult   = $this->service->checkTransferStatus($paymentReference);
        $transportError = (bool) ($statusResult['transport_error'] ?? true);
        $httpStatus     = $statusResult['http_status'] ?? null;
        $body           = is_array($statusResult['body'] ?? null) ? $statusResult['body'] : null;
        $bodyStatusCode = isset($body['statusCode']) ? (int) $body['statusCode'] : 0;

        if (
            $transportError ||
            !in_array($httpStatus, [200, 201], true) ||
            $body === null ||
            !in_array($bodyStatusCode, [200, 201], true)
        ) {
            return [
                'success'   => false,
                'status'    => 'needs_review',
                'message'   => 'SafeHaven did not return a confirmed transfer-status record.',
                'reference' => $paymentReference,
            ];
        }

        $providerData   = is_array($body['data'] ?? null) ? $body['data'] : [];
        $providerStatus = strtolower(trim((string) ($providerData['status'] ?? '')));

        if (in_array($providerStatus, ['created', 'processing', 'pending'], true)) {
            $row->update([
                'disbursement_meta' => array_merge($meta, [
                    'last_reconciled_at'      => now()->toISOString(),
                    'last_reconcile_response' => $body,
                ]),
            ]);

            return [
                'success'   => false,
                'status'    => 'needs_review',
                'message'   => "Transfer is still '{$providerStatus}' at SafeHaven.",
                'reference' => $paymentReference,
            ];
        }

        $eval = $this->evaluateProviderPayload(
            row: $row,
            user: $user,
            userAccount: $userAccount,
            paymentReference: $paymentReference,
            amount: $amount,
            httpStatus: $httpStatus,
            body: $body,
            isReconciliation: true,
            serviceType: $serviceType
        );

        if ($eval['success'] === true) {
            FinancialDiscrepancy::where('transaction_log_id', $row->getKey())
                ->where('sweep_reference', $paymentReference)
                ->whereIn('discrepancy_type', ['disbursement_uncertain_outcome', 'disbursement_duplicate_reference'])
                ->where('status', 'open')
                ->update([
                    'status'           => 'resolved',
                    'resolved_at'      => now(),
                    'resolution_notes' => 'Auto-resolved: SafeHaven status endpoint confirmed disbursement completed.',
                ]);
        }

        return $eval;
    }

    /**
     * Executes name enquiry against the user's SafeHaven account, persists the
     * pre-dispatch marker, and sends POST /transfers from the platform revenue account.
     */
    private function dispatchClaimedDisbursement(
        TransactionLog $row,
        int $attempt,
        string $amount,
        string $serviceType = 'payment',
        ?string $customNarration = null
    ): array {
        $user = $row->user;
        if (!$user) {
            throw new \RuntimeException("Unable to resolve the recipient user of transaction #{$row->id}.");
        }

        # 1. Source: For referral payouts, prefer dedicated safehaven_referral_account if configured;
        # otherwise fall back to the operational safehaven_revenue_account.
        $normalizedServiceType = strtolower(trim($serviceType));
        $referralAccount = in_array($normalizedServiceType, ['referral', 'referral_bonus'], true)
            ? trim((string) Settings::get('safehaven_referral_account', ''))
            : '';

        $revenueAccount = ($referralAccount !== '' && preg_match('/^\d{10}$/', $referralAccount))
            ? $referralAccount
            : trim((string) Settings::get('safehaven_revenue_account', ''));

        if (!preg_match('/^\d{10}$/', $revenueAccount)) {
            throw new \RuntimeException('SafeHaven source disbursement account is missing or invalid.');
        }

        # 2. Destination: User's SafeHaven Virtual Account
        $accountsRelation = method_exists($user, 'provider_virtual_accounts')
            ? $user->provider_virtual_accounts()
            : $user->virtual_accounts();

        $virtualAccount = $accountsRelation
            ->where('provider', 'safehaven')
            ->whereNotNull('account_number')
            ->first();

        if (!$virtualAccount) {
            $this->recordFinancialDiscrepancy(
                user: $user,
                row: $row,
                type: 'missing_virtual_account',
                virtualAccount: null,
                reference: null,
                requiredAmount: $amount,
                errorMessage: "User #{$user->id} is due a disbursement of ₦{$amount} but has no linked SafeHaven virtual account.",
                serviceType: $serviceType
            );

            throw new \RuntimeException("User #{$user->id} has no linked SafeHaven virtual account.");
        }

        $destinationAccount = trim((string) $virtualAccount->account_number);
        if (!preg_match('/^\d{10}$/', $destinationAccount)) {
            throw new \RuntimeException('The recipient SafeHaven virtual account number is invalid.');
        }

        if ($revenueAccount === $destinationAccount) {
            throw new \RuntimeException('Source revenue account and destination user account cannot be the same.');
        }

        $providerAccountId = $this->extractProviderAccountId($virtualAccount);
        $prefix            = $this->resolvePaymentReferencePrefix($serviceType);
        $paymentReference  = "{$prefix}{$row->getKey()}-{$attempt}";

        $this->log('info', '[SAFEHAVEN-DISBURSEMENT] Preparing outbound transfer to user.', [
            'transaction_id'            => $row->id,
            'user_id'                   => $user->id,
            'attempt'                   => $attempt,
            'amount'                    => $amount,
            'payment_reference'         => $paymentReference,
            'revenue_account_last_four' => substr($revenueAccount, -4),
            'user_account_last_four'    => substr($destinationAccount, -4),
            'service_type'              => $serviceType,
        ], $serviceType);

        # 3. Name enquiry on the USER's SafeHaven account (pre-dispatch; safe to retry if it fails)
        $enquiry   = $this->service->nameEnquiry($destinationAccount, $this->bankCode);
        $sessionId = $enquiry['data']['sessionId'] ?? null;

        if (!is_string($sessionId) || trim($sessionId) === '') {
            $this->markFailed(
                row: $row,
                message: 'SafeHaven user virtual account name enquiry failed.',
                failureClass: 'pre_dispatch_failure',
                providerResponse: is_array($enquiry) ? $enquiry : null
            );

            return [
                'success'      => false,
                'status'       => 'failed',
                'message'      => 'Unable to verify recipient SafeHaven account.',
                'user_message' => self::SAFE_USER_MESSAGE,
            ];
        }

        # 4. Persist paymentReference + dispatch marker BEFORE external call
        $row->update([
            'disbursement_reference' => $paymentReference,
            'disbursement_meta'      => array_merge($this->decodeMeta($row->disbursement_meta), [
                'payment_reference'      => $paymentReference,
                'attempt'                => $attempt,
                'name_enquiry_reference' => $sessionId,
                'transfer_started_at'    => now()->toISOString(),
                'debit_account'          => $revenueAccount,     # Platform Revenue Account
                'credit_account'         => $destinationAccount, # User SafeHaven Account
                'amount'                 => $amount,
                'service_type'           => $serviceType,
                'provider_account_id'    => $providerAccountId !== '' ? $providerAccountId : null,
            ]),
        ]);

        # 5. Inverted transfer payload: Debit revenue_account -> Credit user account_number
        $transferParams = [
            'session_id'           => $sessionId,
            'debit_account_number' => $revenueAccount,
            'account_number'       => $destinationAccount,
            'bank_code'            => $this->bankCode,
            'amount'               => $amount,
            'narration'            => $customNarration ?: (ucfirst($serviceType) . ' Credit - TX #' . $row->getKey()),
            'payment_reference'    => $paymentReference,
            'save_beneficiary'     => false,
        ];

        try {
            $result = $this->service->executeTransferWithResponse($transferParams);
        } catch (Throwable $exception) {
            $this->markNeedsReview($row, 'SafeHaven transfer threw exception: ' . $exception->getMessage());

            $this->recordFinancialDiscrepancy(
                user: $user,
                row: $row,
                type: 'disbursement_uncertain_outcome',
                virtualAccount: $destinationAccount,
                reference: $paymentReference,
                requiredAmount: $amount,
                errorMessage: $exception->getMessage(),
                serviceType: $serviceType
            );

            return [
                'success'      => false,
                'status'       => 'needs_review',
                'message'      => 'SafeHaven transfer exception after dispatch.',
                'user_message' => self::SAFE_USER_MESSAGE,
                'reference'    => $paymentReference,
            ];
        }

        $transportError = (bool) ($result['transport_error'] ?? true);
        $httpStatus     = $result['http_status'] ?? null;
        $body           = is_array($result['body'] ?? null) ? $result['body'] : null;

        if ($transportError || $httpStatus === null) {
            $this->markNeedsReview(
                $row,
                'Transport error / no HTTP response received from SafeHaven after dispatch.',
                $result
            );

            $this->recordFinancialDiscrepancy(
                user: $user,
                row: $row,
                type: 'disbursement_uncertain_outcome',
                virtualAccount: $destinationAccount,
                reference: $paymentReference,
                requiredAmount: $amount,
                errorMessage: 'Transport error or null HTTP response from SafeHaven',
                context: ['transport_result' => $result],
                serviceType: $serviceType
            );

            return [
                'success'      => false,
                'status'       => 'needs_review',
                'message'      => 'No HTTP response received from SafeHaven.',
                'user_message' => self::SAFE_USER_MESSAGE,
                'reference'    => $paymentReference,
            ];
        }

        $bodyStatusCode = isset($body['statusCode']) ? (int) $body['statusCode'] : 0;
        $responseCode   = (string) ($body['responseCode'] ?? '');
        $message        = (string) ($body['message'] ?? "HTTP {$httpStatus} with empty/non-JSON body.");

        if (in_array($httpStatus, [408, 425, 429], true) || $httpStatus >= 500 || $body === null) {
            $this->markNeedsReview(
                $row,
                "Uncertain SafeHaven response (HTTP {$httpStatus}): {$message}",
                $body ?? ['http_status' => $httpStatus]
            );

            $this->recordFinancialDiscrepancy(
                user: $user,
                row: $row,
                type: 'disbursement_uncertain_outcome',
                virtualAccount: $destinationAccount,
                reference: $paymentReference,
                requiredAmount: $amount,
                errorMessage: "HTTP {$httpStatus}: {$message}",
                context: [
                    'http_status'       => $httpStatus,
                    'provider_response' => $body,
                ],
                serviceType: $serviceType
            );

            return [
                'success'      => false,
                'status'       => 'needs_review',
                'message'      => "Uncertain SafeHaven response (HTTP {$httpStatus}).",
                'user_message' => self::SAFE_USER_MESSAGE,
                'reference'    => $paymentReference,
            ];
        }

        if ($httpStatus >= 400 && $httpStatus < 500) {
            $providerData         = is_array($body['data'] ?? null) ? $body['data'] : [];
            $providerResponseCode = (string) ($providerData['responseCode'] ?? $responseCode);
            $effectiveCode        = $providerResponseCode !== '' ? $providerResponseCode : $responseCode;

            # Code 51 here means the PLATFORM revenue account lacks liquidity
            if ($this->isInsufficientProviderFunds($effectiveCode)) {
                $this->markFailed(
                    row: $row,
                    message: "SafeHaven revenue account insufficient funds (HTTP {$httpStatus}): {$message}",
                    failureClass: 'provider_rejected_retryable',
                    providerResponse: $body
                );

                $this->recordFinancialDiscrepancy(
                    user: $user,
                    row: $row,
                    type: 'insufficient_revenue_account_liquidity',
                    virtualAccount: $destinationAccount,
                    reference: $paymentReference,
                    requiredAmount: $amount,
                    errorMessage: "Platform revenue account insufficient funds: {$message}",
                    context: [
                        'http_status'       => $httpStatus,
                        'response_code'     => $effectiveCode,
                        'provider_response' => $body,
                    ],
                    serviceType: $serviceType
                );

                return [
                    'success'      => false,
                    'status'       => 'failed',
                    'message'      => "SafeHaven rejected disbursement (HTTP {$httpStatus}): {$message}",
                    'user_message' => self::SAFE_USER_MESSAGE,
                    'reference'    => $paymentReference,
                ];
            }

            if ($this->isDuplicateTransmission($effectiveCode)) {
                return $this->evaluateProviderPayload(
                    row: $row,
                    user: $user,
                    userAccount: $destinationAccount,
                    paymentReference: $paymentReference,
                    amount: $amount,
                    httpStatus: $httpStatus,
                    body: $body,
                    isReconciliation: false,
                    serviceType: $serviceType
                );
            }

            $this->markNeedsReview(
                $row,
                "Unverified 4xx SafeHaven response (HTTP {$httpStatus}, code '{$effectiveCode}'): {$message}",
                $body
            );

            $this->recordFinancialDiscrepancy(
                user: $user,
                row: $row,
                type: 'disbursement_uncertain_outcome',
                virtualAccount: $destinationAccount,
                reference: $paymentReference,
                requiredAmount: $amount,
                errorMessage: "Unverified HTTP {$httpStatus} response: {$message}",
                context: [
                    'http_status'       => $httpStatus,
                    'response_code'     => $effectiveCode,
                    'provider_response' => $body,
                ],
                serviceType: $serviceType
            );

            return [
                'success'      => false,
                'status'       => 'needs_review',
                'message'      => "SafeHaven returned unverified HTTP {$httpStatus}; awaiting status reconciliation.",
                'user_message' => self::SAFE_USER_MESSAGE,
                'reference'    => $paymentReference,
            ];
        }

        if ($httpStatus === 202 || $bodyStatusCode === 202 || $responseCode === '30') {
            $this->markNeedsReview(
                $row,
                'SafeHaven accepted the disbursement (202/30) and is awaiting final confirmation.',
                $body
            );

            $this->recordFinancialDiscrepancy(
                user: $user,
                row: $row,
                type: 'disbursement_uncertain_outcome',
                virtualAccount: $destinationAccount,
                reference: $paymentReference,
                requiredAmount: $amount,
                errorMessage: 'SafeHaven accepted the disbursement (202/30) and final confirmation is pending.',
                context: [
                    'http_status'       => $httpStatus,
                    'provider_response' => $body,
                ],
                serviceType: $serviceType
            );

            return [
                'success'      => false,
                'status'       => 'needs_review',
                'message'      => 'Disbursement accepted by SafeHaven and awaiting final confirmation.',
                'user_message' => self::SAFE_USER_MESSAGE,
                'reference'    => $paymentReference,
            ];
        }

        $evaluation = $this->evaluateProviderPayload(
            row: $row,
            user: $user,
            userAccount: $destinationAccount,
            paymentReference: $paymentReference,
            amount: $amount,
            httpStatus: $httpStatus,
            body: $body,
            isReconciliation: false,
            serviceType: $serviceType
        );

        # Invalidate the user's cached SafeHaven balance snapshot since their account was just credited
        if (($evaluation['status'] ?? '') === 'completed' && $providerAccountId !== '') {
            Cache::forget("safehaven:account_snapshot:{$providerAccountId}");
        }

        return $evaluation;
    }

    private function evaluateProviderPayload(
        TransactionLog $row,
        ?User $user,
        ?string $userAccount,
        string $paymentReference,
        string $amount,
        int $httpStatus,
        array $body,
        bool $isReconciliation = false,
        string $serviceType = 'payment'
    ): array {
        $bodyStatusCode       = isset($body['statusCode']) ? (int) $body['statusCode'] : 0;
        $responseCode         = trim((string) ($body['responseCode'] ?? ''));
        $message              = (string) ($body['message'] ?? 'No provider message.');
        $providerData         = is_array($body['data'] ?? null) ? $body['data'] : [];
        $providerStatus       = strtolower(trim((string) ($providerData['status'] ?? '')));
        $providerResponseCode = trim((string) ($providerData['responseCode'] ?? $responseCode));
        $isReversed           = filter_var($providerData['isReversed'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $isQueued             = filter_var($providerData['queued'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $returnedReference    = trim((string) ($providerData['paymentReference'] ?? ''));

        if ($returnedReference !== '' && $returnedReference !== $paymentReference) {
            $this->markNeedsReview(
                $row,
                "SafeHaven returned mismatched paymentReference '{$returnedReference}' (expected '{$paymentReference}').",
                $body
            );

            if ($user) {
                $this->recordFinancialDiscrepancy(
                    user: $user,
                    row: $row,
                    type: 'disbursement_uncertain_outcome',
                    virtualAccount: $userAccount,
                    reference: $paymentReference,
                    requiredAmount: $amount,
                    errorMessage: "Mismatched paymentReference returned: {$returnedReference}",
                    context: ['provider_response' => $body],
                    serviceType: $serviceType
                );
            }

            return [
                'success'      => false,
                'status'       => 'needs_review',
                'message'      => 'Provider returned a mismatched paymentReference.',
                'user_message' => self::SAFE_USER_MESSAGE,
                'reference'    => $paymentReference,
            ];
        }

        if ($isReversed || $providerStatus === 'reversed') {
            $this->markFailed(
                row: $row,
                message: 'SafeHaven reported that the disbursement was reversed.',
                failureClass: 'provider_reversed',
                providerResponse: $body
            );

            if ($user) {
                $this->recordFinancialDiscrepancy(
                    user: $user,
                    row: $row,
                    type: 'provider_disbursement_reversed',
                    virtualAccount: $userAccount,
                    reference: $paymentReference,
                    requiredAmount: $amount,
                    errorMessage: $message,
                    context: ['provider_response' => $body],
                    serviceType: $serviceType
                );
            }

            return [
                'success'      => false,
                'status'       => 'failed',
                'message'      => 'The provider reported a reversed disbursement.',
                'user_message' => self::SAFE_USER_MESSAGE,
                'reference'    => $paymentReference,
            ];
        }

        $isHttpSuccess = in_array($httpStatus, [200, 201], true);
        $isBodySuccess = in_array($bodyStatusCode, [200, 201], true);

        $confirmedCompleted = $isReconciliation
            ? (
                $isHttpSuccess &&
                $isBodySuccess &&
                $providerStatus === 'completed' &&
                $providerResponseCode === '00' &&
                !$isQueued &&
                !$isReversed
            )
            : (
                $isHttpSuccess &&
                $isBodySuccess &&
                $responseCode === '00' &&
                $providerResponseCode === '00' &&
                $providerStatus === 'completed' &&
                !$isQueued &&
                !$isReversed
            );

        if ($confirmedCompleted) {
            $row->update([
                'disbursement_status'    => 'completed',
                'disbursed_at'           => now(),
                'disbursement_reference' => $paymentReference,
                'disbursement_error'     => null,
                'disbursement_meta'      => array_merge($this->decodeMeta($row->disbursement_meta), [
                    'completed_at'               => now()->toISOString(),
                    'provider_status'            => $providerData['status'] ?? null,
                    'provider_response_code'     => $providerResponseCode,
                    'provider_transaction_id'    => $providerData['_id'] ?? null,
                    'provider_payment_reference' => $returnedReference !== '' ? $returnedReference : null,
                    'provider_response'          => $body,
                ]),
            ]);

            $this->log('info', '[SAFEHAVEN-DISBURSEMENT] User account credited successfully.', [
                'transaction_id'    => $row->id,
                'payment_reference' => $paymentReference,
                'amount'            => $amount,
                'service_type'      => $serviceType,
            ], $serviceType);

            return [
                'success'      => true,
                'status'       => 'completed',
                'message'      => "Amount of ₦{$amount} disbursed successfully to user SafeHaven account.",
                'user_message' => '',
                'reference'    => $paymentReference,
            ];
        }

        if ($providerStatus === 'failed') {
            $providerMsg        = (string) ($providerData['responseMessage'] ?? $message);
            $effectiveCode      = $providerResponseCode !== '' ? $providerResponseCode : $responseCode;
            $isConfirmedNoDebit = $this->isInsufficientProviderFunds($effectiveCode);

            $this->markFailed(
                row: $row,
                message: $providerMsg,
                failureClass: $isConfirmedNoDebit ? 'provider_rejected_retryable' : 'provider_rejected_unverified',
                providerResponse: $body
            );

            if ($user) {
                $this->recordFinancialDiscrepancy(
                    user: $user,
                    row: $row,
                    type: $isConfirmedNoDebit ? 'insufficient_revenue_account_liquidity' : 'provider_disbursement_rejected',
                    virtualAccount: $userAccount,
                    reference: $paymentReference,
                    requiredAmount: $amount,
                    errorMessage: $providerMsg,
                    context: [
                        'response_code'     => $effectiveCode,
                        'provider_response' => $body,
                    ],
                    serviceType: $serviceType
                );
            }

            return [
                'success'      => false,
                'status'       => 'failed',
                'message'      => "SafeHaven reported disbursement failed: {$providerMsg}",
                'user_message' => self::SAFE_USER_MESSAGE,
                'reference'    => $paymentReference,
            ];
        }

        $effectiveCode = $providerResponseCode !== '' ? $providerResponseCode : $responseCode;

        if ($this->isDuplicateTransmission($effectiveCode)) {
            $this->markNeedsReview(
                $row,
                "SafeHaven reported duplicate transmission (responseCode 94) for reference '{$paymentReference}'. Triggering status verification.",
                $body
            );

            if ($user) {
                $this->recordFinancialDiscrepancy(
                    user: $user,
                    row: $row,
                    type: 'disbursement_duplicate_reference',
                    virtualAccount: $userAccount,
                    reference: $paymentReference,
                    requiredAmount: $amount,
                    errorMessage: "Duplicate transmission (NIP 94) for {$paymentReference}: {$message}",
                    context: [
                        'http_status'       => $httpStatus,
                        'body_status_code'  => $bodyStatusCode,
                        'response_code'     => $effectiveCode,
                        'provider_response' => $body,
                    ],
                    serviceType: $serviceType
                );
            }

            if (!$isReconciliation) {
                return $this->reconcile((int) $row->getKey(), $serviceType);
            }

            return [
                'success'      => false,
                'status'       => 'needs_review',
                'message'      => "Duplicate paymentReference '{$paymentReference}' reported by SafeHaven (code 94).",
                'user_message' => self::SAFE_USER_MESSAGE,
                'reference'    => $paymentReference,
            ];
        }

        $this->markNeedsReview(
            $row,
            "Unconfirmed SafeHaven response. HTTP: {$httpStatus}; body status: {$bodyStatusCode}; responseCode: {$responseCode}; status: {$providerStatus}",
            $body
        );

        if ($user) {
            $this->recordFinancialDiscrepancy(
                user: $user,
                row: $row,
                type: 'disbursement_uncertain_outcome',
                virtualAccount: $userAccount,
                reference: $paymentReference,
                requiredAmount: $amount,
                errorMessage: 'SafeHaven returned an unconfirmed disbursement status.',
                context: [
                    'http_status'       => $httpStatus,
                    'provider_response' => $body,
                ],
                serviceType: $serviceType
            );
        }

        return [
            'success'      => false,
            'status'       => 'needs_review',
            'message'      => 'No definitive disbursement status returned by SafeHaven.',
            'user_message' => self::SAFE_USER_MESSAGE,
            'reference'    => $paymentReference,
        ];
    }

    /**
     * Fail-closed eligibility guard for outbound disbursements:
     * 1. Verifies TransactionLog status is eligible.
     * 2. Verifies supplied amount matches the recorded transaction amount.
     * 3. Verifies the user's local wallet was actually credited (amount_after - amount_before == amount)
     *    so the platform never sends real bank funds without a matching local credit ledger entry.
     */
    private function assertTransactionEligibleForDisbursement(
        TransactionLog $row,
        string $amount
    ): void {
        $txStatus = strtolower(trim((string) ($row->status ?? '')));

        if (!in_array($txStatus, self::ELIGIBLE_TX_STATUSES, true)) {
            throw new \RuntimeException(
                "Transaction #{$row->id} with status '" . ($row->status ?? 'null') . "' is not eligible for disbursement."
            );
        }

        $storedAmount = $this->resolveStoredDisbursementAmount($row);
        if ($storedAmount === null) {
            throw new \RuntimeException("Transaction #{$row->id} has no valid recorded disbursement amount.");
        }

        if (bccomp($amount, $storedAmount, 2) !== 0) {
            throw new \RuntimeException(
                "Supplied disbursement amount (₦{$amount}) does not match recorded amount (₦{$storedAmount}) on TX #{$row->id}."
            );
        }

        # Verify local wallet credit delta (amount_after - amount_before)
        if (
            is_numeric((string) $row->amount_before) &&
            is_numeric((string) $row->amount_after)
        ) {
            $walletCreditDelta = bcsub(
                (string) $row->amount_after,
                (string) $row->amount_before,
                2
            );

            if (bccomp($walletCreditDelta, $storedAmount, 2) !== 0) {
                throw new \RuntimeException(
                    "Expected wallet credit delta (₦{$storedAmount}) does not match actual wallet credit delta (₦{$walletCreditDelta}) on TX #{$row->id}."
                );
            }
        }
    }

    private function resolveStoredDisbursementAmount(TransactionLog $row): ?string
    {
        $rawAmount = $row->getAttribute('amount');

        if (
            (!is_string($rawAmount) && !is_int($rawAmount) && !is_float($rawAmount)) ||
            !preg_match('/^\d+(?:\.\d{1,2})?$/', trim((string) $rawAmount))
        ) {
            return null;
        }

        return bcadd(trim((string) $rawAmount), '0', 2);
    }

    private function handleUnexpectedPostClaimException(
        TransactionLog $row,
        ?User $user,
        ?string $revenueAccount,
        ?string $paymentReference,
        string $amount,
        Throwable $exception,
        string $serviceType = 'payment'
    ): array {
        try {
            $row->refresh();
            $meta = $this->decodeMeta($row->disbursement_meta);

            if (!empty($meta['transfer_started_at'])) {
                $this->markNeedsReview($row, $exception->getMessage());

                if ($user) {
                    $this->recordFinancialDiscrepancy(
                        user: $user,
                        row: $row,
                        type: 'disbursement_uncertain_outcome',
                        virtualAccount: $meta['credit_account'] ?? null,
                        reference: $paymentReference ?? $row->disbursement_reference,
                        requiredAmount: $amount,
                        errorMessage: 'Post-dispatch exception: ' . $exception->getMessage(),
                        serviceType: $serviceType
                    );
                }
            } else {
                $this->markFailed(
                    row: $row,
                    message: $exception->getMessage(),
                    failureClass: 'pre_dispatch_failure'
                );
            }

            $row->refresh();

            return [
                'success'      => false,
                'status'       => (string) $row->disbursement_status,
                'message'      => $exception->getMessage(),
                'user_message' => self::SAFE_USER_MESSAGE,
                'reference'    => $row->disbursement_reference ?: null,
            ];
        } catch (Throwable $updateException) {
            $this->log('error', '[SAFEHAVEN-DISBURSEMENT] Failed to update disbursement state.', [
                'transaction_id' => $row->id,
                'error'          => $updateException->getMessage(),
                'service_type'   => $serviceType,
            ], $serviceType);

            return [
                'success'      => false,
                'status'       => 'needs_review',
                'message'      => $exception->getMessage(),
                'user_message' => self::SAFE_USER_MESSAGE,
                'reference'    => $paymentReference,
            ];
        }
    }

    private function recordFinancialDiscrepancy(
        User $user,
        TransactionLog $row,
        string $type,
        ?string $virtualAccount,
        ?string $reference,
        string $requiredAmount,
        string $errorMessage,
        array $context = [],
        string $serviceType = 'payment'
    ): void {
        try {
            $rawLocalBalance = $user->wallet?->fresh()?->amount ?? '0.00';
            $localBalance    = is_numeric((string) $rawLocalBalance)
                ? bcadd((string) $rawLocalBalance, '0', 2)
                : '0.00';

            $normalizedRef = ($reference !== null && trim($reference) !== '')
                ? trim($reference)
                : 'NO_DISBURSE_REF';

            $enrichedContext = array_merge($context, [
                'direction'        => 'platform_to_user',
                'tx_amount_before' => $row->amount_before ?? null,
                'tx_amount_after'  => $row->amount_after ?? null,
                'service_type'     => $serviceType,
            ]);

            try {
                FinancialDiscrepancy::firstOrCreate(
                    [
                        'transaction_log_id' => $row->getKey(),
                        'discrepancy_type'   => $type,
                        'sweep_reference'    => $normalizedRef,
                    ],
                    [
                        'user_id'                => $user->id,
                        'provider'               => 'safehaven',
                        'virtual_account_number' => $virtualAccount,
                        'local_wallet_balance'   => $localBalance,
                        'required_amount'        => $requiredAmount,
                        'status'                 => 'open',
                        'provider_error_message' => $errorMessage,
                        'context'                => $enrichedContext,
                    ]
                );
            } catch (QueryException $qe) {
                if ((int) ($qe->errorInfo[1] ?? null) !== 1062) {
                    throw $qe;
                }
            }

            $this->log('critical', "[FINANCIAL-DISCREPANCY] {$type} for User #{$user->id} (TX #{$row->getKey()})", [
                'user_id'              => $user->id,
                'transaction_log_id'   => $row->getKey(),
                'reference'            => $normalizedRef,
                'virtual_account'      => $virtualAccount,
                'local_wallet_balance' => $localBalance,
                'required_amount'      => $requiredAmount,
                'provider_error'       => $errorMessage,
                'service_type'         => $serviceType,
            ], $serviceType);
        } catch (Throwable $logEx) {
            $this->log('error', '[FINANCIAL-DISCREPANCY-LOG-FAILED] ' . $logEx->getMessage(), [
                'service_type' => $serviceType,
            ], $serviceType);
        }
    }

    private function markFailed(
        TransactionLog $row,
        string $message,
        string $failureClass,
        ?array $providerResponse = null
    ): void {
        $row->update([
            'disbursement_status' => 'failed',
            'disbursement_error'  => $message,
            'disbursement_meta'   => array_merge($this->decodeMeta($row->disbursement_meta), [
                'failed_at'              => now()->toISOString(),
                'failure_classification' => $failureClass,
                'provider_response'      => $providerResponse,
            ]),
        ]);
    }

    private function markNeedsReview(TransactionLog $row, string $message, ?array $providerResponse = null): void
    {
        $row->update([
            'disbursement_status' => 'needs_review',
            'disbursement_error'  => $message,
            'disbursement_meta'   => array_merge($this->decodeMeta($row->disbursement_meta), [
                'needs_review_at'   => now()->toISOString(),
                'provider_response' => $providerResponse,
            ]),
        ]);
    }

    private function decodeMeta(mixed $meta): array
    {
        if (is_array($meta)) {
            return $meta;
        }
        if (is_string($meta) && $meta !== '') {
            $decoded = json_decode($meta, true);
            return is_array($decoded) ? $decoded : [];
        }
        return [];
    }

    private function normalizeAmount(mixed $value): string
    {
        if (!is_string($value) && !is_int($value)) {
            throw new \InvalidArgumentException('Disbursement amount must be supplied as a decimal string or integer.');
        }

        $value = trim((string) $value);

        if (!preg_match('/^\d+(?:\.\d{1,2})?$/', $value)) {
            throw new \InvalidArgumentException('Invalid disbursement amount.');
        }

        return bcadd($value, '0', 2);
    }

    private function extractProviderAccountId(object $virtualAccount): string
    {
        $rawResponse = $virtualAccount->raw_response ?? null;

        if (is_string($rawResponse) && $rawResponse !== '') {
            $decoded = json_decode($rawResponse, true);
            if (is_string($decoded) && $decoded !== '') {
                $decoded = json_decode($decoded, true);
            }
            $rawResponse = $decoded;
        }

        $rawResponse = is_array($rawResponse) ? $rawResponse : [];

        return trim((string) ($rawResponse['_id'] ?? ''));
    }

    private function log(string $level, string $message, array $context = [], ?string $serviceType = null): void
    {
        $resolvedType = strtolower(trim((string) (
            $serviceType
            ?? $context['service_type']
            ?? $context['source']
            ?? ''
        )));

        $loggerClass = match (true) {
            str_contains($resolvedType, 'flight') => FlightLogger::class,
            str_contains($resolvedType, 'bill') => BillLogger::class,
            str_contains($resolvedType, 'virtual_card') => VirtualLogger::class,
            str_contains($resolvedType, 'payment') => PaymentLogger::class,
            default => PaymentLogger::class,
        };

        $normalizedLevel = strtolower(trim($level));

        if (in_array($normalizedLevel, ['warning', 'error', 'critical'], true) && method_exists($loggerClass, $normalizedLevel)) {
            $loggerClass::{$normalizedLevel}($message, $context);
            return;
        }

        $loggerClass::log($message, $context);
    }

    private function resolvePaymentReferencePrefix(string $serviceType): string
    {
        return match (strtoupper(trim($serviceType))) {
            'REFUND', 'VTREVERSE' => 'SHDISB-REF-',
            'PAYOUT', 'P2P'       => 'SHDISB-PAY-',
            'CASHBACK', 'BONUS'   => 'SHDISB-BNS-',
            'SETTLEMENT'          => 'SHDISB-STL-',
            default               => 'SHDISB-',
        };
    }

    private function isInsufficientProviderFunds(string $responseCode = ''): bool
    {
        return trim($responseCode) === '51';
    }

    private function isDuplicateTransmission(string $responseCode = ''): bool
    {
        return trim($responseCode) === '94';
    }
}
