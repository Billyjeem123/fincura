<?php
declare(strict_types=1);

namespace App\Services;

use App\Helpers\BillLogger;
use App\Helpers\FlightLogger;
use App\Helpers\PaymentLogger;
use App\Helpers\ReconcileLogger;
use App\Helpers\VirtualLogger;
use App\Models\FinancialDiscrepancy;
use App\Models\Settings;
use App\Models\TransactionLog;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

class SafeHavenSettlementService
{
    protected SafeHavenApiService $service;

    protected string $bankCode = '090286';

    private const SAFE_USER_MESSAGE =
        'Service is temporarily unavailable. Please try again in a few minutes.';

    /**
     * TransactionLog statuses eligible for vending funds settlement (fail-closed).
     */
    private const ELIGIBLE_TX_STATUSES = ['success', 'successful', 'completed', 'delivered'];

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
     * Sweep the full debited vending total (`amountNGN + charges`) from the user's
     * SafeHaven virtual account into the platform's SafeHaven revenue account.
     *
     * @param  array  $data         Original transaction context containing `transaction_id` and `service_type`.
     * @param  string $sweepAmount Exact total debited amount as a decimal string.
     * @return array{success: bool, status: string, message: string, user_message: string, reference?: ?string}
     */
    public function settle(array $data, string $sweepAmount): array
    {
        $row = null;
        $user = null;
        $sourceAccount = null;
        $paymentReference = null;
        $amount = '0.00';
        $serviceType = $data['service_type'] ?? 'bill';

        $this->log('info', '[SAFEHAVEN-SETTLEMENT-FLOW] Step 1: Entering settlement method.', [
            'transaction_id' => $data['transaction_id'] ?? null,
            'sweep_amount'   => $sweepAmount,
            'service_type'   => $serviceType,
        ], $serviceType);

        try {
            # 1. Respect global auto-sweep configuration.
            if (filter_var(Settings::get('should_sweep', false), FILTER_VALIDATE_BOOLEAN)) {
                $this->log('info', '[SAFEHAVEN-SETTLEMENT-FLOW] Step 2: Auto-sweep is enabled. Manual sweep skipped.', [
                    'status'       => 'skipped_auto_sweep',
                    'service_type' => $serviceType,
                ], $serviceType);

                return [
                    'success'      => true,
                    'status'       => 'skipped_auto_sweep',
                    'message'      => 'Handled by global auto-sweep configuration.',
                    'user_message' => '',
                ];
            }

            # 2. Strict positive integer validation for transaction ID + strict NGN amount check.
            $transactionId = filter_var($data['transaction_id'] ?? null, FILTER_VALIDATE_INT);
            if ($transactionId === false || $transactionId <= 0) {
                $this->log('error', '[SAFEHAVEN-SETTLEMENT-FLOW] Step 3: Invalid transaction ID provided.', [
                    'raw_transaction_id' => $data['transaction_id'] ?? null,
                ], $serviceType);
                throw new \InvalidArgumentException('A valid positive integer transaction ID is required.');
            }

            $amount = $this->normalizeAmount($sweepAmount);
            if (bccomp($amount, '0.00', 2) <= 0) {
                $this->log('info', '[SAFEHAVEN-SETTLEMENT-FLOW] Step 4: Skipped zero or negative sweep amount.', [
                    'transaction_id' => $transactionId,
                    'normalized_amount' => $amount,
                ], $serviceType);

                return [
                    'success'      => true,
                    'status'       => 'skipped_zero_amount',
                    'message'      => 'Skipped: no positive vending amount to sweep.',
                    'user_message' => '',
                ];
            }

            $this->log('info', '[SAFEHAVEN-SETTLEMENT-FLOW] Step 5: Acquiring database lock and inspecting transaction.', [
                'transaction_id' => $transactionId,
                'normalized_amount' => $amount,
            ], $serviceType);

            # 3. Atomically inspect & claim the transaction with row-level locking.
            $claim = DB::transaction(function () use ($transactionId, $amount, $serviceType) {
                $transaction = TransactionLog::whereKey($transactionId)
                    ->lockForUpdate()
                    ->first();

                if (!$transaction) {
                    throw new \RuntimeException("Transaction log #{$transactionId} was not found.");
                }

                $status = $transaction->fee_sweep_status;
                $meta   = $this->decodeMeta($transaction->fee_sweep_meta);


                // =========================================================================
                // SELF-HEALING RECOVERY FOR STUCK CRASH LIMBO (Pre-dispatch failures)
                // =========================================================================
                if ($status === 'processing' && empty($transaction->fee_sweep_reference)) {
                    $transaction->update([
                        'fee_sweep_status' => 'failed',
                        'fee_sweep_error'  => 'Reset from local processing limbo: pre-dispatch failure without provider reference.',
                        'fee_sweep_meta'   => array_merge($meta, [
                            'failure_classification' => 'pre_dispatch_failure',
                        ]),
                    ]);

                    // Re-read status as failed so it can proceed cleanly
                    $status = 'failed';
                }

                if ($status === 'completed') {
                    return ['claimed' => false, 'reason' => 'already_completed', 'transaction' => $transaction];
                }

                if (in_array($status, ['processing', 'needs_review'], true)) {
                    return ['claimed' => false, 'reason' => $status, 'transaction' => $transaction];
                }

                # Never auto-resubmit if a previous dispatch marker exists.
                if (!empty($meta['transfer_started_at'])) {
                    $transaction->update([
                        'fee_sweep_status' => 'needs_review',
                        'fee_sweep_error'  => 'Previous transfer attempt requires provider reconciliation.',
                    ]);

                    return [
                        'claimed'     => false,
                        'reason'      => 'previous_transfer_requires_reconciliation',
                        'transaction' => $transaction,
                    ];
                }

                # Fail-closed validation: rejects missing/invalid or mismatched recorded debit amounts.
                $this->assertTransactionEligibleForSweep($transaction, $amount);

                $nextAttempt = ((int) ($transaction->fee_sweep_attempts ?? 0)) + 1;

                $transaction->update([
                    'fee_sweep_status'   => 'processing',
                    'fee_sweep_error'    => null,
                    'fee_sweep_attempts' => $nextAttempt,
                ]);

                return [
                    'claimed'     => true,
                    'transaction' => $transaction,
                    'attempt'     => $nextAttempt,
                ];
            });

            if (!$claim['claimed']) {
                $isCompleted = $claim['reason'] === 'already_completed';

                $this->log('info', '[SAFEHAVEN-SETTLEMENT-FLOW] Step 6: Transaction claim skipped.', [
                    'transaction_id' => $transactionId,
                    'reason'         => $claim['reason'],
                ], $serviceType);

                return [
                    'success'      => $isCompleted,
                    'status'       => $claim['reason'],
                    'message'      => 'Sweep not submitted: ' . $claim['reason'],
                    'user_message' => $isCompleted ? '' : self::SAFE_USER_MESSAGE,
                ];
            }

            /** @var TransactionLog $row */
            $row     = $claim['transaction'];
            $attempt = (int) $claim['attempt'];
            $user    = $row->user;

            $this->log('info', '[SAFEHAVEN-SETTLEMENT-FLOW] Step 7: Transaction successfully claimed. Dispatching sweep.', [
                'transaction_id' => $row->id,
                'attempt'        => $attempt,
                'amount'         => $amount,
            ], $serviceType);

            return $this->dispatchClaimedSweep($row, $attempt, $amount, $serviceType);

        } catch (Throwable $exception) {
            $resolvedTxId = $row?->id ?? ($transactionId ?? ($data['transaction_id'] ?? null));
            $this->log('error', '[SAFEHAVEN-SETTLEMENT-ERROR] Vending funds sweep failed during execution.', [
                'transaction_id' => $resolvedTxId,
                'error'          => $exception->getMessage(),
                'service_type'   => $serviceType,
            ], $serviceType);

            if ($row) {
                return $this->handleUnexpectedPostClaimException(
                    row: $row,
                    user: $user,
                    sourceAccount: $sourceAccount,
                    paymentReference: $paymentReference,
                    amount: $amount,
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
     * Controlled, audited retry entry point.
     * Transitions atomically from 'failed' -> 'processing' inside the lock (eliminating any
     * crash-induced 'pending' limbo), increments fee_sweep_attempts, and dispatches directly.
     */
    public function retryFailedSweep(int $transactionId, string $sweepAmount, string $serviceType = 'bill'): array
    {
       ReconcileLogger::log("[SAFEHAVEN-RETRY-START] Initiating retry sweep for transaction.", [
            'transaction_id' => $transactionId,
            'sweep_amount'   => $sweepAmount,
            'service_type'   => $serviceType,
        ]);

        if (filter_var(Settings::get('should_sweep', false), FILTER_VALIDATE_BOOLEAN)) {
           ReconcileLogger::log("[SAFEHAVEN-RETRY-SKIPPED] Retry skipped because global auto-sweep is enabled.", [
                'transaction_id' => $transactionId,
                'service_type'   => $serviceType,
            ]);

            return [
                'success'      => false,
                'status'       => 'skipped_auto_sweep',
                'message'      => 'Retry skipped because global auto-sweep is enabled.',
                'user_message' => '',
            ];
        }

        $retryAmount = $this->normalizeAmount($sweepAmount);
        if (bccomp($retryAmount, '0.00', 2) <= 0) {
            ReconcileLogger::error("[SAFEHAVEN-RETRY-ERROR] Invalid retry amount provided.", [
                'transaction_id' => $transactionId,
                'sweep_amount'   => $sweepAmount,
            ]);
            throw new \InvalidArgumentException('Retry sweep amount must be greater than zero.');
        }

        $claim = DB::transaction(function () use ($transactionId, $retryAmount) {
            $tx = TransactionLog::whereKey($transactionId)->lockForUpdate()->first();
            if (!$tx) {
                ReconcileLogger::error("[SAFEHAVEN-RETRY-ERROR] Transaction log not found inside lock.", [
                    'transaction_id' => $transactionId,
                ]);
                throw new \RuntimeException("TransactionLog #{$transactionId} not found.");
            }

            $status = (string) $tx->fee_sweep_status;
            $meta   = $this->decodeMeta($tx->fee_sweep_meta);

           ReconcileLogger::log("[SAFEHAVEN-RETRY-INSPECT] Inspected transaction state.", [
                'transaction_id'   => $tx->id,
                'fee_sweep_status' => $status,
                'has_reference'    => !empty($tx->fee_sweep_reference),
            ]);

            # =========================================================================
            # SELF-HEALING RECOVERY FOR STUCK PROCESSING LIMBO (Pre-dispatch failures)
            # =========================================================================
            if ($status === 'processing' && empty($tx->fee_sweep_reference)) {
               ReconcileLogger::log("[SAFEHAVEN-RETRY-HEAL] Self-healing triggered: resetting stuck processing row to failed.", [
                    'transaction_id' => $tx->id,
                ]);

                $tx->update([
                    'fee_sweep_status' => 'failed',
                    'fee_sweep_error'  => 'Reset from local processing limbo: pre-dispatch failure without provider reference.',
                    'fee_sweep_meta'   => array_merge($meta, [
                        'failure_classification' => 'pre_dispatch_failure',
                    ]),
                ]);

                // Refresh local variables so the rest of the flow processes it as failed
                $status = 'failed';
                $meta   = $this->decodeMeta($tx->fee_sweep_meta);
            }
            # =========================================================================

            if (!in_array($status, SweepConstants::RETRYABLE_FAILED_SWEEP_STATUSES, true)) {
                ReconcileLogger::log("[SAFEHAVEN-RETRY-BLOCKED] Retry rejected: status is not retryable failed.", [
                    'transaction_id'   => $tx->id,
                    'fee_sweep_status' => $status,
                ]);

                return [
                    'allowed' => false,
                    'status'  => $status,
                    'message' => "Only definitively failed sweeps can be retried; current status is '{$status}'.",
                ];
            }

            // Safety guard: if a failed/failed_ngn_sweep row already has a provider reference or
            // transfer_started_at without a proven no-debit failure class, route to needs_review
            // so SafeHaven status is verified before any retry.
            $failureClass = (string) ($meta['failure_classification'] ?? 'unclassified');
            $hasProviderDispatch = !empty($tx->fee_sweep_reference) || !empty($meta['transfer_started_at']);
            $isProvenNoDebit = in_array($failureClass, [
                'pre_dispatch_failure',
                'provider_rejected_retryable',
            ], true);

            if ($hasProviderDispatch && !$isProvenNoDebit) {
                $tx->update([
                    'fee_sweep_status' => 'needs_review',
                    'fee_sweep_error'  => 'Retry blocked: prior provider transfer reference exists without confirmed no-debit classification; verify SafeHaven status first.',
                ]);

                ReconcileLogger::error("[SAFEHAVEN-RETRY-BLOCKED] Ambiguous failed sweep routed to needs_review.", [
                    'transaction_id'         => $tx->id,
                    'fee_sweep_status'       => $status,
                    'fee_sweep_reference'    => $tx->fee_sweep_reference,
                    'failure_classification' => $failureClass,
                ]);

                return [
                    'allowed' => false,
                    'status'  => 'needs_review',
                    'message' => 'Previous transfer attempt requires SafeHaven status verification before retry.',
                ];
            }

            ReconcileLogger::log("[SAFEHAVEN-RETRY-CLASSIFICATION] Evaluating failure classification.", [
                'transaction_id'         => $tx->id,
                'failure_classification' => $failureClass,
            ]);

            if (!in_array($failureClass, self::RETRYABLE_FAILURE_CLASSES, true)) {
                ReconcileLogger::error("[SAFEHAVEN-RETRY-BLOCKED] Failure classification not eligible for automated retry.", [
                    'transaction_id'       => $tx->id,
                    'failure_classification' => $failureClass,
                ]);

                return [
                    'allowed' => false,
                    'status'  => 'failed',
                    'message' => "Failure classification '{$failureClass}' is not eligible for automated retry.",
                ];
            }

            # Validate transaction status and exact recorded debit amount BEFORE mutating state.
           ReconcileLogger::log("[SAFEHAVEN-RETRY-VALIDATE] Running pre-dispatch eligibility assertions.", [
                'transaction_id' => $tx->id,
                'retry_amount'   => $retryAmount,
            ]);

            $this->assertTransactionEligibleForSweep($tx, $retryAmount);

            $history   = $meta['attempt_history'] ?? [];
            $history[] = [
                'attempt'                => $tx->fee_sweep_attempts,
                'payment_reference'      => $tx->fee_sweep_reference,
                'name_enquiry_reference' => $meta['name_enquiry_reference'] ?? null,
                'transfer_started_at'    => $meta['transfer_started_at'] ?? null,
                'failed_at'              => $meta['failed_at'] ?? null,
                'failure_classification' => $failureClass,
                'error'                  => $tx->fee_sweep_error,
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

            $nextAttempt = ((int) ($tx->fee_sweep_attempts ?? 0)) + 1;

           ReconcileLogger::log("[SAFEHAVEN-RETRY-TRANSITION] Claim successful. Transitioning to processing state.", [
                'transaction_id' => $tx->id,
                'next_attempt'   => $nextAttempt,
            ]);

            # Transition directly to 'processing' so no crash window leaves the row stuck in 'pending'.
            $tx->update([
                'fee_sweep_status'    => 'processing',
                'fee_sweep_error'     => null,
                'fee_sweep_reference' => null,
                'fee_sweep_attempts'  => $nextAttempt,
                'fee_sweep_meta'      => $meta,
            ]);

            return [
                'allowed'     => true,
                'transaction' => $tx,
                'attempt'     => $nextAttempt,
            ];
        });

        if (!$claim['allowed']) {
           ReconcileLogger::log("[SAFEHAVEN-RETRY-FAILED] Claim was denied.", [
                'transaction_id' => $transactionId,
                'reason'         => $claim['message'],
            ]);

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
           ReconcileLogger::log("[SAFEHAVEN-RETRY-DISPATCH] Dispatching claimed sweep to SafeHaven.", [
                'transaction_id' => $row->id,
                'attempt'        => $attempt,
                'service_type'   => $serviceType,
            ]);

            $dispatchResult = $this->dispatchClaimedSweep($row, $attempt, $retryAmount, $serviceType);

           ReconcileLogger::log("[SAFEHAVEN-RETRY-SUCCESS] Retry dispatch completed successfully.", [
                'transaction_id' => $row->id,
                'result'         => $dispatchResult,
            ]);

            return $dispatchResult;

        } catch (Throwable $exception) {
            ReconcileLogger::error("[SAFEHAVEN-RETRY-EXCEPTION] Retry dispatch threw an exception.", [
                'transaction_id' => $row->id,
                'attempt'        => $attempt,
                'error'          => $exception->getMessage(),
                'service_type'   => $serviceType,
            ]);

            $this->log('error', '[SAFEHAVEN-RETRY-ERROR] Retry dispatch failed.', [
                'transaction_id' => $row->id,
                'attempt'        => $attempt,
                'error'          => $exception->getMessage(),
                'service_type'   => $serviceType,
            ], $serviceType);

            return $this->handleUnexpectedPostClaimException(
                row: $row,
                user: $row->user,
                sourceAccount: null,
                paymentReference: $row->fee_sweep_reference,
                amount: $retryAmount,
                exception: $exception,
                serviceType: $serviceType
            );
        }
    }
    public function reconcile(int $transactionId, string $serviceType = 'bill'): array
    {
        ReconcileLogger::log('[SAFEHAVEN-RECONCILE-STEP] Starting reconciliation process.', [
            'transaction_id' => $transactionId,
            'service_type'   => $serviceType,
        ]);

        $row = DB::transaction(function () use ($transactionId, $serviceType) {
            $tx = TransactionLog::whereKey($transactionId)->lockForUpdate()->first();
            if (!$tx) {
                ReconcileLogger::log( '[SAFEHAVEN-RECONCILE-STEP] Transaction not found inside lock.', [
                    'transaction_id' => $transactionId,
                ], $serviceType);
                throw new \RuntimeException("TransactionLog #{$transactionId} not found.");
            }
            return $tx;
        });

        if ($row->fee_sweep_status === 'completed') {
            ReconcileLogger::log('[SAFEHAVEN-RECONCILE-STEP] Skipped: Transaction already marked completed.', [
                'transaction_id' => $row->id,
            ], $serviceType);
            return ['success' => true, 'status' => 'completed', 'message' => 'Already completed.'];
        }

        if (!in_array($row->fee_sweep_status, ['needs_review', 'processing'], true)) {
            ReconcileLogger::log( '[SAFEHAVEN-RECONCILE-STEP] Skipped: Invalid status for reconciliation.', [
                'transaction_id'   => $row->id,
                'fee_sweep_status' => $row->fee_sweep_status,
            ], $serviceType);
            return [
                'success' => false,
                'status'  => (string) $row->fee_sweep_status,
                'message' => "Transaction is in '{$row->fee_sweep_status}' state and not awaiting status reconciliation.",
            ];
        }

        $meta             = $this->decodeMeta($row->fee_sweep_meta);
        $paymentReference = trim((string) ($row->fee_sweep_reference ?: ($meta['payment_reference'] ?? '')));

        if ($paymentReference === '') {
            ReconcileLogger::log('[SAFEHAVEN-RECONCILE-STEP] Failed: Missing payment reference.', [
                'transaction_id' => $row->id,
            ], $serviceType);
            return [
                'success' => false,
                'status'  => 'needs_review',
                'message' => 'Missing paymentReference; manual investigation required.',
            ];
        }

        $user          = $row->user;
        $sourceAccount = $meta['debit_account'] ?? null;
        $rawAmount     = $meta['amount'] ?? $this->resolveStoredSweepAmount($row);

        if ($rawAmount === null || trim((string) $rawAmount) === '') {
            ReconcileLogger::log('[SAFEHAVEN-RECONCILE-STEP] Failed: Missing sweep amount in metadata.', [
                'transaction_id'    => $row->id,
                'payment_reference' => $paymentReference,
            ], $serviceType);

            return [
                'success'   => false,
                'status'    => 'needs_review',
                'message'   => 'Missing sweep amount; manual investigation required.',
                'reference' => $paymentReference,
            ];
        }

        $amount = $this->normalizeAmount((string) $rawAmount);
        if (bccomp($amount, '0.00', 2) <= 0) {
            ReconcileLogger::log('[SAFEHAVEN-RECONCILE-STEP] Failed: Non-positive sweep amount.', [
                'transaction_id'    => $row->id,
                'amount'            => $amount,
                'payment_reference' => $paymentReference,
            ], $serviceType);

            return [
                'success'   => false,
                'status'    => 'needs_review',
                'message'   => 'Non-positive sweep amount recorded; manual investigation required.',
                'reference' => $paymentReference,
            ];
        }

        ReconcileLogger::log('[SAFEHAVEN-RECONCILE-STEP] Pinging SafeHaven transfer status endpoint.', [
            'transaction_id'    => $row->id,
            'payment_reference' => $paymentReference,
        ]);

        $statusResult = $this->service->checkTransferStatus($paymentReference);

        $transportError = (bool) ($statusResult['transport_error'] ?? true);
        $httpStatus     = $statusResult['http_status'] ?? null;
        $body           = is_array($statusResult['body'] ?? null) ? $statusResult['body'] : null;
        $bodyStatusCode = isset($body['statusCode']) ? (int) $body['statusCode'] : 0;

        $isHttpSuccess = in_array($httpStatus, [200, 201], true);
        $isBodySuccess = in_array($bodyStatusCode, [200, 201], true);

        if (
            $transportError ||
            !$isHttpSuccess ||
            $body === null ||
            !$isBodySuccess
        ) {
            ReconcileLogger::log('[SAFEHAVEN-RECONCILE-STEP] SafeHaven check failed or returned error transport/status codes.', [
                'transaction_id'    => $row->id,
                'payment_reference' => $paymentReference,
                'transport_error'   => $transportError,
                'http_status'       => $httpStatus,
                'body_status_code'  => $bodyStatusCode,
                'transfer_status'   => $statusResult,
            ]);

            return [
                'success'   => false,
                'status'    => 'needs_review',
                'message'   => 'SafeHaven did not return a confirmed transfer-status record.',
                'reference' => $paymentReference,
            ];
        }

        $providerData   = is_array($body['data'] ?? null) ? $body['data'] : [];
        $providerStatus = strtolower(trim((string) ($providerData['status'] ?? '')));

        ReconcileLogger::log('[SAFEHAVEN-RECONCILE-STEP] SafeHaven status response received successfully.', [
            'transaction_id'    => $row->id,
            'payment_reference' => $paymentReference,
            'provider_status'   => $providerStatus,
        ], $serviceType);

        if (in_array($providerStatus, ['created', 'processing', 'pending'], true)) {
            $row->update([
                'fee_sweep_meta' => array_merge($meta, [
                    'last_reconciled_at'      => now()->toISOString(),
                    'last_reconcile_response' => $body,
                ]),
            ]);
            ReconcileLogger::log('[SAFEHAVEN-RECONCILE-STEP] Transfer is still in-flight at SafeHaven.', [
                'transaction_id'    => $row->id,
                'provider_status'   => $providerStatus,
            ], $serviceType);

            return [
                'success'   => false,
                'status'    => 'needs_review',
                'message'   => "Transfer is still '{$providerStatus}' at SafeHaven.",
                'reference' => $paymentReference,
            ];
        }

        ReconcileLogger::log('[SAFEHAVEN-RECONCILE-STEP] Evaluating provider payload for final ledger application.', [
            'transaction_id'    => $row->id,
            'payment_reference' => $paymentReference,
        ], $serviceType);

        $eval = $this->evaluateProviderPayload(
            row: $row,
            user: $user,
            sourceAccount: $sourceAccount,
            paymentReference: $paymentReference,
            amount: $amount,
            httpStatus: $httpStatus,
            body: $body,
            isReconciliation: true,
            serviceType: $serviceType
        );

        if ($eval['success'] === true) {
            ReconcileLogger::log('[SAFEHAVEN-RECONCILE-STEP] Evaluation successful. Resolving open discrepancies.', [
                'transaction_id'    => $row->id,
                'payment_reference' => $paymentReference,
            ], $serviceType);

            FinancialDiscrepancy::where('transaction_log_id', $row->getKey())
                ->where('sweep_reference', $paymentReference)
                ->whereIn('discrepancy_type', ['sweep_uncertain_outcome', 'sweep_duplicate_reference'])
                ->where('status', 'open')
                ->update([
                    'status'           => 'resolved',
                    'resolved_at'      => now(),
                    'resolution_notes' => 'Auto-resolved: SafeHaven status endpoint confirmed transfer completed.',
                ]);
        } else {
            ReconcileLogger::log( '[SAFEHAVEN-RECONCILE-STEP] Evaluation returned non-success result.', [
                'transaction_id' => $row->id,
                'eval_result'    => $eval,
            ], $serviceType);
        }

        return $eval;
    }
    /**
     * Executes name enquiry, persists the pre-dispatch marker, and sends POST /transfers
     * for an already-claimed TransactionLog row.
     */
    private function dispatchClaimedSweep(TransactionLog $row, int $attempt, string $amount, string $serviceType = 'bill'): array
    {
        $user = $row->user;
        if (!$user) {
            throw new \RuntimeException("Unable to resolve the owner of transaction #{$row->id}.");
        }

        $revenueAccount = trim((string) Settings::get('safehaven_revenue_account', ''));
        if (!preg_match('/^\d{10}$/', $revenueAccount)) {
            throw new \RuntimeException('SafeHaven revenue account is missing or invalid.');
        }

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
                sweepReference: null,
                requiredAmount: $amount,
                errorMessage: "User #{$user->id} debited locally for vending but has no linked SafeHaven virtual account.",
                serviceType: $serviceType
            );

            throw new \RuntimeException("User #{$user->id} has no linked SafeHaven virtual account.");
        }

        $sourceAccount = trim((string) $virtualAccount->account_number);
        if (!preg_match('/^\d{10}$/', $sourceAccount)) {
            throw new \RuntimeException('The linked SafeHaven virtual account number is invalid.');
        }

        if ($sourceAccount === $revenueAccount) {
            throw new \RuntimeException('Source and revenue accounts cannot be the same.');
        }

        $providerAccountId = method_exists($this, 'extractProviderAccountId')
            ? $this->extractProviderAccountId($virtualAccount)
            : '';

        $prefix = $this->resolvePaymentReferencePrefix($serviceType);

        $paymentReference = "{$prefix}{$row->getKey()}-{$attempt}";

        $this->log('info', '[SAFEHAVEN-REVENUE-SWEEP] Preparing revenue funds sweep.', [
            'transaction_id'            => $row->id,
            'user_id'                   => $user->id,
            'attempt'                   => $attempt,
            'amount'                    => $amount,
            'payment_reference'         => $paymentReference,
            'source_account_last_four'  => substr($sourceAccount, -4),
            'revenue_account_last_four' => substr($revenueAccount, -4),
            'service_type'              => $serviceType,
        ], $serviceType);

        // Name enquiry for the revenue account (pre-dispatch; safe to retry if this fails).
        $enquiry   = $this->service->nameEnquiry($revenueAccount, $this->bankCode);
        $sessionId = $enquiry['data']['sessionId'] ?? null;

        if (!is_string($sessionId) || trim($sessionId) === '') {
            $this->markFailed(
                row: $row,
                message: 'SafeHaven revenue account name enquiry failed.',
                failureClass: 'pre_dispatch_failure',
                providerResponse: is_array($enquiry) ? $enquiry : null
            );

            return [
                'success'      => false,
                'status'       => 'failed',
                'message'      => 'Unable to verify the revenue account.',
                'user_message' => self::SAFE_USER_MESSAGE,
            ];
        }

        // Persist paymentReference + dispatch marker BEFORE external call.
        $row->update([
            'fee_sweep_reference' => $paymentReference,
            'fee_sweep_meta'      => array_merge($this->decodeMeta($row->fee_sweep_meta), [
                'payment_reference'      => $paymentReference,
                'attempt'                => $attempt,
                'name_enquiry_reference' => $sessionId,
                'transfer_started_at'    => now()->toISOString(),
                'debit_account'          => $sourceAccount,
                'credit_account'         => $revenueAccount,
                'amount'                 => $amount,
                'source'                 => $serviceType,
                'service_type'           => $serviceType,
                'provider_account_id'    => $providerAccountId !== '' ? $providerAccountId : null,
            ]),
        ]);

        $transferParams = [
            'session_id'           => $sessionId,
            'debit_account_number' => $sourceAccount,
            'account_number'       => $revenueAccount,
            'bank_code'            => $this->bankCode,
            'amount'               => $amount,
            'narration'            => ucfirst($serviceType) . ' Revenue Sweep - TX #' . $row->getKey(),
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
                type: 'sweep_uncertain_outcome',
                virtualAccount: $sourceAccount,
                sweepReference: $paymentReference,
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

        // Transport failure / null HTTP response -> Uncertain outcome
        if ($transportError || $httpStatus === null) {
            $this->markNeedsReview(
                $row,
                'Transport error / no HTTP response received from SafeHaven after dispatch.',
                $result
            );

            $this->recordFinancialDiscrepancy(
                user: $user,
                row: $row,
                type: 'sweep_uncertain_outcome',
                virtualAccount: $sourceAccount,
                sweepReference: $paymentReference,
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

        // Ambiguous HTTP statuses: 408 (Timeout), 425 (Too Early), 429 (Rate Limit), 5xx, or null JSON
        if (in_array($httpStatus, [408, 425, 429], true) || $httpStatus >= 500 || $body === null) {
            $this->markNeedsReview(
                $row,
                "Uncertain SafeHaven response (HTTP {$httpStatus}): {$message}",
                $body ?? ['http_status' => $httpStatus]
            );

            $this->recordFinancialDiscrepancy(
                user: $user,
                row: $row,
                type: 'sweep_uncertain_outcome',
                virtualAccount: $sourceAccount,
                sweepReference: $paymentReference,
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

        // 4xx response (excluding 408/425/429): only confirmed code 51 is retryable; other 4xx hold in needs_review
        if ($httpStatus >= 400 && $httpStatus < 500) {
            $providerData         = is_array($body['data'] ?? null) ? $body['data'] : [];
            $providerResponseCode = (string) ($providerData['responseCode'] ?? $responseCode);
            $effectiveCode        = $providerResponseCode !== '' ? $providerResponseCode : $responseCode;
            $isConfirmedNoDebit   = $this->isInsufficientProviderFunds($effectiveCode);

            if ($isConfirmedNoDebit) {
                $this->markFailed(
                    row: $row,
                    message: "SafeHaven rejected transfer (HTTP {$httpStatus}): {$message}",
                    failureClass: 'provider_rejected_retryable',
                    providerResponse: $body
                );

                $this->recordFinancialDiscrepancy(
                    user: $user,
                    row: $row,
                    type: 'insufficient_provider_liquidity',
                    virtualAccount: $sourceAccount,
                    sweepReference: $paymentReference,
                    requiredAmount: $amount,
                    errorMessage: $message,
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
                    'message'      => "SafeHaven rejected transfer (HTTP {$httpStatus}): {$message}",
                    'user_message' => self::SAFE_USER_MESSAGE,
                    'reference'    => $paymentReference,
                ];
            }

            #Duplicate refernece
            if ($this->isDuplicateTransmission($effectiveCode)) {
                return $this->evaluateProviderPayload(
                    row: $row,
                    user: $user,
                    sourceAccount: $sourceAccount,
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
                type: 'sweep_uncertain_outcome',
                virtualAccount: $sourceAccount,
                sweepReference: $paymentReference,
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

        // HTTP 202 or body statusCode 202 / responseCode 30 -> Accepted & Processing
        if ($httpStatus === 202 || $bodyStatusCode === 202 || $responseCode === '30') {
            $this->markNeedsReview(
                $row,
                'SafeHaven accepted the transfer (202/30) and is awaiting final confirmation.',
                $body
            );

            $this->recordFinancialDiscrepancy(
                user: $user,
                row: $row,
                type: 'sweep_uncertain_outcome',
                virtualAccount: $sourceAccount,
                sweepReference: $paymentReference,
                requiredAmount: $amount,
                errorMessage: 'SafeHaven accepted the transfer (202/30) and final confirmation is pending.',
                context: [
                    'http_status'       => $httpStatus,
                    'provider_response' => $body,
                ],
                serviceType: $serviceType
            );

            return [
                'success'      => false,
                'status'       => 'needs_review',
                'message'      => 'Transfer accepted by SafeHaven and awaiting final confirmation.',
                'user_message' => self::SAFE_USER_MESSAGE,
                'reference'    => $paymentReference,
            ];
        }

        $evaluation = $this->evaluateProviderPayload(
            row: $row,
            user: $user,
            sourceAccount: $sourceAccount,
            paymentReference: $paymentReference,
            amount: $amount,
            httpStatus: $httpStatus,
            body: $body,
            isReconciliation: false,
            serviceType: $serviceType
        );

        if (($evaluation['status'] ?? '') === 'completed' && $providerAccountId !== '') {
            Cache::forget("safehaven:account_snapshot:{$providerAccountId}");
        }

        return $evaluation;
    }

    /**
     * Evaluates a synchronous POST /transfers (HTTP 200/201) or reconciled POST /transfers/status payload.
     */
    private function evaluateProviderPayload(
        TransactionLog $row,
        ?User $user,
        ?string $sourceAccount,
        string $paymentReference,
        string $amount,
        int $httpStatus,
        array $body,
        bool $isReconciliation = false,
        string $serviceType = 'bill'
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
                    type: 'sweep_uncertain_outcome',
                    virtualAccount: $sourceAccount,
                    sweepReference: $paymentReference,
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
                message: 'SafeHaven reported that the transfer was reversed.',
                failureClass: 'provider_reversed',
                providerResponse: $body
            );

            if ($user) {
                $this->recordFinancialDiscrepancy(
                    user: $user,
                    row: $row,
                    type: 'provider_transfer_reversed',
                    virtualAccount: $sourceAccount,
                    sweepReference: $paymentReference,
                    requiredAmount: $amount,
                    errorMessage: $message,
                    context: ['provider_response' => $body],
                    serviceType: $serviceType
                );
            }

            return [
                'success'      => false,
                'status'       => 'failed',
                'message'      => 'The provider reported a reversed transfer.',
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
                'fee_sweep_status'    => 'completed',
                'fee_swept_at'        => now(),
                'fee_sweep_reference' => $paymentReference,
                'fee_sweep_error'     => null,
                'fee_sweep_meta'      => array_merge($this->decodeMeta($row->fee_sweep_meta), [
                    'completed_at'               => now()->toISOString(),
                    'provider_status'            => $providerData['status'] ?? null,
                    'provider_response_code'     => $providerResponseCode,
                    'provider_transaction_id'    => $providerData['_id'] ?? null,
                    'provider_payment_reference' => $returnedReference !== '' ? $returnedReference : null,
                    'provider_response'          => $body,
                ]),
            ]);

            $this->log('info', '[SAFEHAVEN-SETTLEMENT] Funds sweep completed.', [
                'transaction_id'    => $row->id,
                'payment_reference' => $paymentReference,
                'amount'            => $amount,
                'service_type'      => $serviceType,
            ], $serviceType);

            return [
                'success'      => true,
                'status'       => 'completed',
                'message'      => "Amount of ₦{$amount} swept successfully.",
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
                    type: $isConfirmedNoDebit ? 'insufficient_provider_liquidity' : 'provider_transfer_rejected',
                    virtualAccount: $sourceAccount,
                    sweepReference: $paymentReference,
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
                'message'      => "SafeHaven reported transfer failed: {$providerMsg}",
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
                    type: 'sweep_duplicate_reference',
                    virtualAccount: $sourceAccount,
                    sweepReference: $paymentReference,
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

            // Immediately verify whether the original transfer with this paymentReference succeeded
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
                type: 'sweep_uncertain_outcome',
                virtualAccount: $sourceAccount,
                sweepReference: $paymentReference,
                requiredAmount: $amount,
                errorMessage: 'SafeHaven returned an unconfirmed transfer status.',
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
            'message'      => 'No definitive transfer status returned by SafeHaven.',
            'user_message' => self::SAFE_USER_MESSAGE,
            'reference'    => $paymentReference,
        ];
    }



    /**
     * Validates the transaction status, sweep amount and exact recorded debit.
     */
    private function assertTransactionEligibleForSweep(
        TransactionLog $row,
        string $amount
    ): void {
        $txStatus = strtolower(trim((string) ($row->status ?? '')));

        if (!in_array($txStatus, self::ELIGIBLE_TX_STATUSES, true)) {
            throw new \RuntimeException(
                "Transaction #{$row->id} with status '" .
                ($row->status ?? 'null') .
                "' is not eligible for revenue sweep."
            );
        }

        $storedSweepAmount = $this->resolveStoredSweepAmount($row);

        if ($storedSweepAmount === null) {
            throw new \RuntimeException(
                "Transaction #{$row->id} has no valid recorded sweep amount."
            );
        }

        if (bccomp($amount, $storedSweepAmount, 2) !== 0) {
            throw new \RuntimeException(
                "Supplied sweep amount (₦{$amount}) does not match recorded sweep amount (₦{$storedSweepAmount}) on TX #{$row->id}."
            );
        }

        if (
            is_numeric((string) $row->amount_before) &&
            is_numeric((string) $row->amount_after)
        ) {
            $walletDelta = bcsub(
                (string) $row->amount_before,
                (string) $row->amount_after,
                2
            );

            $category = strtolower(trim(
                (string) $row->getAttribute('category')
            ));

            $chargeOnlyCategories = SweepConstants::chargeOnlyCategories;

            if (in_array($category, $chargeOnlyCategories, true)) {
                $expectedWalletDelta = bcadd(
                    (string) $row->getAttribute('amount'),
                    (string) $row->getAttribute('charges'),
                    2
                );
            } else {
                $expectedWalletDelta = $storedSweepAmount;
            }

            if (bccomp($walletDelta, $expectedWalletDelta, 2) !== 0) {
                throw new \RuntimeException(
                    "Expected wallet debit delta (₦{$expectedWalletDelta}) does not match actual wallet debit delta (₦{$walletDelta}) on TX #{$row->id}."
                );
            }
        }
    }

    /**
     * Resolves the amount that should actually be swept.
     */
    private function resolveStoredSweepAmount(TransactionLog $row): ?string
    {
        $rawAmount = $row->getAttribute('amount');
        $rawCharges = $row->getAttribute('charges');

        if (
            (!is_string($rawCharges) && !is_int($rawCharges) && !is_float($rawCharges)) ||
            !preg_match('/^\d+(?:\.\d{1,2})?$/', trim((string) $rawCharges))
        ) {
            return null;
        }

        $normalizedCharges = bcadd(
            trim((string) $rawCharges),
            '0',
            2
        );

        $category = strtolower(trim(
            (string) $row->getAttribute('category')
        ));

        $chargeOnlyCategories = SweepConstants::chargeOnlyCategories;

        if (in_array($category, $chargeOnlyCategories, true)) {
            return $normalizedCharges;
        }

        if (
            (!is_string($rawAmount) && !is_int($rawAmount) && !is_float($rawAmount)) ||
            !preg_match('/^\d+(?:\.\d{1,2})?$/', trim((string) $rawAmount))
        ) {
            return null;
        }

        return bcadd(
            trim((string) $rawAmount),
            $normalizedCharges,
            2
        );
    }


    private function handleUnexpectedPostClaimException(
        TransactionLog $row,
        ?User $user,
        ?string $sourceAccount,
        ?string $paymentReference,
        string $amount,
        Throwable $exception,
        string $serviceType = 'bill'
    ): array {
        try {
            $row->refresh();
            $meta = $this->decodeMeta($row->fee_sweep_meta);

            if (!empty($meta['transfer_started_at'])) {
                $this->markNeedsReview($row, $exception->getMessage());

                if ($user) {
                    $this->recordFinancialDiscrepancy(
                        user: $user,
                        row: $row,
                        type: 'sweep_uncertain_outcome',
                        virtualAccount: $sourceAccount ?? ($meta['debit_account'] ?? null),
                        sweepReference: $paymentReference ?? $row->fee_sweep_reference,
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
                'status'       => (string) $row->fee_sweep_status,
                'message'      => $exception->getMessage(),
                'user_message' => self::SAFE_USER_MESSAGE,
                'reference'    => $row->fee_sweep_reference ?: null,
            ];
        } catch (Throwable $updateException) {
            $this->log('error', '[SAFEHAVEN-SETTLEMENT] Failed to update sweep state.', [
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
        ?string $sweepReference,
        string $requiredAmount,
        string $errorMessage,
        array $context = [],
        string $serviceType = 'bill'
    ): void {
        try {
            $rawLocalBalance = $user->wallet?->fresh()?->amount ?? '0.00';
            $localBalance    = is_numeric((string) $rawLocalBalance)
                ? bcadd((string) $rawLocalBalance, '0', 2)
                : '0.00';

            $normalizedSweepRef = ($sweepReference !== null && trim($sweepReference) !== '')
                ? trim($sweepReference)
                : 'NO_SWEEP_REF';

            $enrichedContext = array_merge($context, [
                'tx_amount_before' => $row->amount_before ?? null,
                'tx_amount_after'  => $row->amount_after ?? null,
                'service_type'     => $serviceType,
            ]);

            try {
                FinancialDiscrepancy::firstOrCreate(
                    [
                        'transaction_log_id' => $row->getKey(),
                        'discrepancy_type'   => $type,
                        'sweep_reference'    => $normalizedSweepRef,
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
                $mysqlErrorCode = $qe->errorInfo[1] ?? null;
                if ((int) $mysqlErrorCode !== 1062) {
                    throw $qe;
                }
            }

            $this->log('critical', "[FINANCIAL-DISCREPANCY] {$type} for User #{$user->id} (TX #{$row->getKey()})", [
                'user_id'              => $user->id,
                'transaction_log_id'   => $row->getKey(),
                'sweep_reference'      => $normalizedSweepRef,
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

    private function isInsufficientProviderFunds(string $responseCode = ''): bool
    {
        return trim($responseCode) === '51';
    }

    private function markFailed(
        TransactionLog $row,
        string $message,
        string $failureClass,
        ?array $providerResponse = null
    ): void {
        $row->update([
            'fee_sweep_status' => 'failed',
            'fee_sweep_error'  => $message,
            'fee_sweep_meta'   => array_merge($this->decodeMeta($row->fee_sweep_meta), [
                'failed_at'              => now()->toISOString(),
                'failure_classification' => $failureClass,
                'provider_response'      => $providerResponse,
            ]),
        ]);
    }

    private function markNeedsReview(TransactionLog $row, string $message, ?array $providerResponse = null): void
    {
        $row->update([
            'fee_sweep_status' => 'needs_review',
            'fee_sweep_error'  => $message,
            'fee_sweep_meta'   => array_merge($this->decodeMeta($row->fee_sweep_meta), [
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
            throw new \InvalidArgumentException('Sweep amount must be supplied as a decimal string or integer.');
        }

        $value = trim((string) $value);

        if (!preg_match('/^\d+(?:\.\d{1,2})?$/', $value)) {
            throw new \InvalidArgumentException('Invalid sweep amount.');
        }

        return bcadd($value, '0', 2);
    }


    public function getPendingUnsweptTotal(int $userId): string
    {
        $chargeOnlyList = SweepConstants::chargeOnlyCategories ?? ['external_bank_transfer'];
        $chargeOnlySql  = "'" . implode("', '", $chargeOnlyList) . "'";

        $amountExpression = "CASE WHEN category IN ({$chargeOnlySql}) "
            . "THEN COALESCE(charges, 0) "
            . "ELSE COALESCE(amount, 0) + COALESCE(charges, 0) END";

        $sum = TransactionLog::query()
            ->where('user_id', $userId)
            ->where('type', 'debit')
            ->whereIn('status', self::ELIGIBLE_TX_STATUSES)
            ->whereIn('category', SweepConstants::SERVICES)
            ->where(function ($q) {
                $q->whereNull('provider')
                    ->orWhereNotIn('provider', ['paystack', 'nomba', '9psb']);
            })
            ->where(function ($q) {
                $q->whereNull('currency')->orWhere('currency', 'NGN');
            })
            ->where(function ($q) {
                $q->whereIn('fee_sweep_status', SweepConstants::OUTSTANDING_SWEEP_STATUSES)
                    ->orWhere(function ($nullQ) {
                        $nullQ->whereNull('fee_sweep_status')
                            ->where('created_at', '>=', now()->subDays(14));
                    });
            })
            ->sum(DB::raw($amountExpression));

        return number_format(round((float) $sum, 2), 2, '.', '');
    }

    /**
     * Sum of unresolved debit obligations (pending / processing / needs_reconciliation)
     * whose customer wallet funds are already committed, but which are NOT eligible for
     * automated revenue sweep until the underlying provider payment is confirmed.
     */
    public function getUnresolvedCommittedDebitTotal(int $userId): string
    {
        $chargeOnlyList = SweepConstants::chargeOnlyCategories ?? ['external_bank_transfer'];
        $chargeOnlySql  = "'" . implode("', '", $chargeOnlyList) . "'";

        $amountExpression = "CASE WHEN category IN ({$chargeOnlySql}) "
            . "THEN COALESCE(charges, 0) "
            . "ELSE COALESCE(amount, 0) + COALESCE(charges, 0) END";

        $sum = TransactionLog::query()
            ->where('user_id', $userId)
            ->where('type', 'debit')
            ->whereIn('status', SweepConstants::UNRESOLVED_DEBIT_TX_STATUSES)
            ->whereIn('category', SweepConstants::SERVICES)
            ->where(function ($q) {
                $q->whereNull('provider')
                    ->orWhereNotIn('provider', ['paystack', 'nomba', '9psb']);
            })
            ->where(function ($q) {
                $q->whereNull('currency')->orWhere('currency', 'NGN');
            })
            ->where(function ($q) {
                $q->whereNull('fee_sweep_status')
                    ->orWhereNotIn('fee_sweep_status', SweepConstants::TERMINAL_SWEEP_STATUSES);
            })
            ->sum(DB::raw($amountExpression));

        return number_format(round((float) $sum, 2), 2, '.', '');
    }

    public function getPendingSubsidyTotal(int $userId): string
    {
        $sum = TransactionLog::query()
            ->where('user_id', $userId)
            ->whereIn('subsidy_status', ['processing', 'failed', 'needs_review'])
            ->where('subsidy_amount', '>', 0)
            ->sum('subsidy_amount');

        return number_format(round((float) $sum, 2), 2, '.', '');
    }


    public function verifyVirtualAccountLiquidity(
        object $virtualAccount,
        string $requiredAmount,
        string $serviceType = 'bill',
        ?User $user = null
    ): array {
        $required = $this->normalizeAmount($requiredAmount);

        // Guard: if a BillVault user's Nomba -> SafeHaven balance migration is still pending,
        // return a clear user-facing message instead of a confusing bank-level insufficient funds error.
        $guardUser = $user ?? (isset($virtualAccount->user_id) ? User::find($virtualAccount->user_id) : null);
        if (
            config('app.name') === 'BillVault'
            && $guardUser
            && !$guardUser->has_received_migration_transfer
            && \App\Models\MigrationRefunds::where('user_id', $guardUser->id)->where('status', 'pending')->exists()
        ) {
            $this->log('warning', '[SAFEHAVEN-LIQUIDITY-CHECK] Blocked: user balance migration is still pending.', [
                'user_id'      => $guardUser->id,
                'service_type' => $serviceType,
            ], $serviceType);

            return [
                'sufficient'   => false,
                'reason'       => 'migration_pending',
                'user_message' => 'Your wallet balance migration is currently in progress. Please try again shortly.',
            ];
        }

        try {
            $accountId = $this->extractProviderAccountId($virtualAccount);

            if ($accountId === '' || preg_match('/^\d{10}$/', $accountId)) {
                $this->log('error', '[SAFEHAVEN-LIQUIDITY-CHECK] Missing SafeHaven account _id on virtual account record.', [
                    'virtual_account_id' => $virtualAccount->id ?? null,
                    'account_number'     => $virtualAccount->account_number ?? null,
                    'service_type'       => $serviceType,
                ], $serviceType);

                return [
                    'sufficient'   => false,
                    'reason'       => 'missing_provider_account_id',
                    'user_message' => self::SAFE_USER_MESSAGE,
                ];
            }

            $cacheKey = "safehaven:account_snapshot:{$accountId}";

            // Resolve user & pending ledger totals once so both cached & live checks use identical math
            $resolvedUser = $user
                ?? ($virtualAccount->user ?? null)
                ?? (isset($virtualAccount->user_id) ? User::with('wallet')->find($virtualAccount->user_id) : null);

            $localBalance     = '0.00';
            $rawLocal         = '0';
            $pendingSweeps    = '0.00';
            $unresolvedDebits = '0.00';
            $pendingSubsidies = '0.00';

            if ($resolvedUser) {
                $rawLocal         = $resolvedUser->wallet?->fresh()?->amount ?? '0.00';
                $localBalance     = number_format(round((float) $rawLocal, 2), 2, '.', '');
                $pendingSweeps    = $this->getPendingUnsweptTotal((int) $resolvedUser->id);
                $unresolvedDebits = $this->getUnresolvedCommittedDebitTotal((int) $resolvedUser->id);
                $pendingSubsidies = $this->getPendingSubsidyTotal((int) $resolvedUser->id);
            }

            $totalReserved   = bcadd($pendingSweeps, $unresolvedDebits, 2);
            $expectedBalance = bcsub(bcadd($localBalance, $totalReserved, 2), $pendingSubsidies, 2);
            $rawLocal4       = number_format((float) $rawLocal, 4, '.', '');
            $rawExpected4    = bcsub(bcadd($rawLocal4, $totalReserved, 4), $pendingSubsidies, 4);

            $rawTolerance = Settings::get('reconcile_tolerance_amount', '0.99');
            $tolerance    = (is_numeric((string) $rawTolerance) && bccomp((string) $rawTolerance, '0.00', 2) >= 0)
                ? number_format(round((float) $rawTolerance, 2), 2, '.', '')
                : '0.99';

            // 3-minute per-account snapshot cache to protect against SafeHaven's strict GET /accounts rate limits.
            // Fast-path only when cached balance is active, aligned (no shortfall), and covers $required;
            // if cached data looks insufficient or misaligned, fall through to a live check so users are never falsely blocked.
            $cached = Cache::get($cacheKey);
            if (is_array($cached) && isset($cached['balance']) && is_numeric((string) $cached['balance'])) {
                $cachedRawBalance = (string) $cached['balance'];
                $cachedProvider   = number_format(round((float) $cachedRawBalance, 2), 2, '.', '');
                $cachedSpendable  = bcsub($cachedProvider, $totalReserved, 2);
                $cachedDelta      = bcsub($cachedProvider, $expectedBalance, 2);
                $cachedRawDelta   = bcsub(number_format((float) $cachedRawBalance, 4, '.', ''), $rawExpected4, 4);
                $cachedAbsDelta   = ltrim($cachedRawDelta, '-');
                $cachedWithinTol  = bccomp($tolerance, '0.99', 2) === 0
                    ? bccomp($cachedAbsDelta, '1.0000', 4) < 0
                    : bccomp($cachedAbsDelta, $tolerance, 4) <= 0;

                $cachedShortfall = $resolvedUser && !$cachedWithinTol && bccomp($cachedRawDelta, '0.0000', 4) < 0;

                if (!$cachedShortfall && bccomp($cachedSpendable, $required, 2) >= 0) {
                    $cachedAlignment = ($resolvedUser && !$cachedWithinTol && bccomp($cachedRawDelta, '0.0000', 4) > 0)
                        ? 'surplus'
                        : 'aligned';

                    return [
                        'provider_balance'  => $cachedProvider,
                        'local_balance'     => $localBalance,
                        'pending_sweeps'    => $pendingSweeps,
                        'unresolved_debits' => $unresolvedDebits,
                        'pending_subsidies' => $pendingSubsidies,
                        'expected_balance'  => $expectedBalance,
                        'spendable_balance' => $cachedSpendable,
                        'delta'             => $cachedDelta,
                        'raw_delta'         => $cachedRawDelta,
                        'tolerance'         => $tolerance,
                        'from_cache'        => true,
                        'sufficient'        => true,
                        'alignment_status'  => $cachedAlignment,
                        'reason'            => 'ok_cached',
                        'user_message'      => '',
                    ];
                }
            }

            // Live SafeHaven balance fetch (cache miss, invalidated, or cached balance looked insufficient/misaligned)
            $response = $this->service->getAccountDetails($accountId);

            if (!($response['success'] ?? false) && (int) ($response['status'] ?? 0) === 429) {
                $this->log('warning', '[SAFEHAVEN-LIQUIDITY-CHECK] SafeHaven rate-limited getAccountDetails (429).', [
                    'account_id'   => $accountId,
                    'service_type' => $serviceType,
                ], $serviceType);

                return [
                    'sufficient'   => false,
                    'reason'       => 'provider_rate_limited',
                    'user_message' => 'System is busy processing requests. Please wait a few seconds and try again.',
                ];
            }

            if (!($response['success'] ?? false)) {
                $this->log('info', '[SAFEHAVEN-LIQUIDITY-CHECK] SafeHaven getAccountDetails failed.', [
                    'account_id'   => $accountId,
                    'status'       => $response['status'] ?? null,
                    'error'        => $response['error'] ?? null,
                    'service_type' => $serviceType,
                ], $serviceType);

                return [
                    'sufficient'   => false,
                    'reason'       => 'provider_balance_unverified',
                    'user_message' => self::SAFE_USER_MESSAGE,
                ];
            }

            $payload        = is_array($response['data'] ?? null) ? $response['data'] : [];
            $bodyStatusCode = isset($payload['statusCode']) ? (int) $payload['statusCode'] : 0;
            $accountData    = is_array($payload['data'] ?? null) ? $payload['data'] : [];

            if ($bodyStatusCode !== 200 || empty($accountData)) {
                return [
                    'sufficient'   => false,
                    'reason'       => 'provider_balance_unverified',
                    'user_message' => self::SAFE_USER_MESSAGE,
                ];
            }

            $accountStatus = strtolower(trim((string) ($accountData['status'] ?? '')));
            $canDebit      = filter_var($accountData['canDebit'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $isDeleted     = filter_var($accountData['isDeleted'] ?? false, FILTER_VALIDATE_BOOLEAN);

            if ($accountStatus !== 'active' || !$canDebit || $isDeleted) {
                $this->log('info', '[SAFEHAVEN-LIQUIDITY-CHECK] SafeHaven virtual account cannot be debited.', [
                    'account_id'   => $accountId,
                    'status'       => $accountData['status'] ?? null,
                    'canDebit'     => $canDebit,
                    'isDeleted'    => $isDeleted,
                    'service_type' => $serviceType,
                ], $serviceType);

                return [
                    'sufficient'   => false,
                    'reason'       => 'provider_account_restricted',
                    'user_message' => 'Your funding account is currently restricted. Please contact support.',
                ];
            }

            $returnedNumber = trim((string) ($accountData['accountNumber'] ?? ''));
            $expectedNumber = trim((string) ($virtualAccount->account_number ?? ''));
            if ($returnedNumber !== '' && $expectedNumber !== '' && $returnedNumber !== $expectedNumber) {
                $this->log('critical', '[SAFEHAVEN-LIQUIDITY-CHECK] SafeHaven accountNumber mismatch.', [
                    'account_id'      => $accountId,
                    'expected_number' => $expectedNumber,
                    'returned_number' => $returnedNumber,
                    'service_type'    => $serviceType,
                ], $serviceType);

                return [
                    'sufficient'   => false,
                    'reason'       => 'provider_account_mismatch',
                    'user_message' => self::SAFE_USER_MESSAGE,
                ];
            }

            $rawBalance = $accountData['accountBalance'] ?? null;
            if (!is_numeric((string) $rawBalance)) {
                return [
                    'sufficient'   => false,
                    'reason'       => 'provider_balance_unverified',
                    'user_message' => self::SAFE_USER_MESSAGE,
                ];
            }

            // Cache verified active balance snapshot for 3 minutes (invalidated on sweeps, deposits, subsidies, disbursements)
            Cache::put($cacheKey, [
                'balance' => (string) $rawBalance,
            ], now()->addMinutes(3));

            // Round float safely (prevents 12175562.829999998 -> 12175562.82 truncation)
            $providerBalance = number_format(round((float) $rawBalance, 2), 2, '.', '');

            // Expected SafeHaven = Local Wallet + Unswept Outflows + Unresolved Committed Debits - Pending/Failed Subsidies
            $spendableBalance = bcsub($providerBalance, $totalReserved, 2);
            $delta            = bcsub($providerBalance, $expectedBalance, 2);

            // Compute unrounded 4-decimal delta & shared tolerance so sub-₦1.00 decimal gaps never block
            $rawProvider4 = number_format((float) $rawBalance, 4, '.', '');
            $rawDelta     = bcsub($rawProvider4, $rawExpected4, 4);

            $absRawDelta   = ltrim($rawDelta, '-');
            $withinDecimal = bccomp($tolerance, '0.99', 2) === 0
                ? bccomp($absRawDelta, '1.0000', 4) < 0
                : bccomp($absRawDelta, $tolerance, 4) <= 0;

            $diagnostics = [
                'provider_balance'  => $providerBalance,
                'local_balance'     => $localBalance,
                'pending_sweeps'    => $pendingSweeps,
                'unresolved_debits' => $unresolvedDebits,
                'pending_subsidies' => $pendingSubsidies,
                'expected_balance'  => $expectedBalance,
                'spendable_balance' => $spendableBalance,
                'delta'             => $delta,
                'raw_delta'         => $rawDelta,
                'tolerance'         => $tolerance,
            ];

            // CASE 1: SafeHaven has LESS money than expected (shortfall beyond decimal tolerance)
            if ($resolvedUser && !$withinDecimal && bccomp($rawDelta, '0.0000', 4) < 0) {
                $this->log('warning', '[SAFEHAVEN-LIQUIDITY-CHECK] Balance shortfall detected before debit.', array_merge($diagnostics, [
                    'user_id'         => $resolvedUser->id,
                    'required_amount' => $required,
                    'service_type'    => $serviceType,
                ]), $serviceType);

                // Phase 3 auto-reconciler hook (safe no-op until the job exists)
                if (class_exists(\App\Jobs\ReconcileUserSafeHavenWalletJob::class)) {
                    \App\Jobs\ReconcileUserSafeHavenWalletJob::dispatch((int) $resolvedUser->id);
                }

                return array_merge($diagnostics, [
                    'sufficient'       => false,
                    'alignment_status' => 'shortfall',
                    'reason'           => 'balance_misalignment_shortfall',
                    'user_message'     => 'We are syncing your account balance. Please try again in a few seconds.',
                ]);
            }

            // CASE 2: SafeHaven has MORE money than expected beyond decimal tolerance (likely a missed deposit webhook)
            // Allow transaction to proceed if spendable funds cover it, and trigger background heal.
            $alignmentStatus = 'aligned';
            if ($resolvedUser && !$withinDecimal && bccomp($rawDelta, '0.0000', 4) > 0) {
                $alignmentStatus = 'surplus';

                $this->log('info', '[SAFEHAVEN-LIQUIDITY-CHECK] SafeHaven surplus detected; scheduling background reconciliation.', array_merge($diagnostics, [
                    'user_id'      => $resolvedUser->id,
                    'service_type' => $serviceType,
                ]), $serviceType);

                if (class_exists(\App\Jobs\ReconcileUserSafeHavenWalletJob::class)) {
                    \App\Jobs\ReconcileUserSafeHavenWalletJob::dispatch((int) $resolvedUser->id);
                }
            }

            // CASE 3: Check whether real spendable funds (after reserving unswept outflows) cover this purchase
            if (bccomp($spendableBalance, $required, 2) < 0) {
                return array_merge($diagnostics, [
                    'sufficient'       => false,
                    'alignment_status' => $alignmentStatus,
                    'reason'           => 'insufficient_provider_balance',
                    'user_message'     => 'Insufficient balance in your funding account.',
                ]);
            }

            return array_merge($diagnostics, [
                'sufficient'       => true,
                'alignment_status' => $alignmentStatus,
                'reason'           => 'ok',
                'user_message'     => '',
            ]);
        } catch (Throwable $e) {
            $this->log('error', '[SAFEHAVEN-LIQUIDITY-CHECK-ERROR] ' . $e->getMessage(), [
                'service_type' => $serviceType,
            ], $serviceType);

            return [
                'sufficient'   => false,
                'reason'       => 'provider_balance_exception',
                'user_message' => self::SAFE_USER_MESSAGE,
            ];
        }
    }

    public function recordPreVendingDiscrepancy(
        User $user,
        string $virtualAccountNumber,
        string $requiredAmount,
        string $providerBalance,
        string $serviceType = 'bill'
    ): void {
        try {
            $rawLocalBalance = $user->wallet?->fresh()?->amount ?? '0.00';
            $localBalance    = is_numeric((string) $rawLocalBalance)
                ? bcadd((string) $rawLocalBalance, '0', 2)
                : '0.00';

            FinancialDiscrepancy::create([
                'user_id'                   => $user->id,
                'transaction_log_id'        => null,
                'provider'                  => 'safehaven',
                'discrepancy_type'          => 'insufficient_provider_liquidity',
                'virtual_account_number'    => $virtualAccountNumber,
                'sweep_reference'           => 'PRE_VENDING_CHECK',
                'local_wallet_balance'      => $localBalance,
                'required_amount'           => $requiredAmount,
                'provider_reported_balance' => $providerBalance,
                'status'                    => 'open',
                'provider_error_message'    => "Blocked vending: SafeHaven balance (₦{$providerBalance}) is less than required (₦{$requiredAmount}) while local balance is ₦{$localBalance}.",
                'context'                   => [
                    'stage'        => 'pre_vending_liquidity_check',
                    'service_type' => $serviceType,
                ],
            ]);
        } catch (Throwable $e) {
            $this->log('error', '[FINANCIAL-DISCREPANCY-LOG-FAILED] ' . $e->getMessage(), [
                'service_type' => $serviceType,
            ], $serviceType);
        }
    }

    /**
     * Clear the 3-minute SafeHaven balance snapshot cache for a given VirtualAccount model
     * (extracting SafeHaven's `_id` from `raw_response`, since there is no `provider_account_id` column).
     */
    public static function invalidateAccountSnapshotFromVirtualAccount(?object $virtualAccount): void
    {
        if (!$virtualAccount) {
            return;
        }

        $rawResponse = $virtualAccount->raw_response ?? null;
        if (is_string($rawResponse) && $rawResponse !== '') {
            $decoded = json_decode($rawResponse, true);
            if (is_string($decoded) && $decoded !== '') {
                $decoded = json_decode($decoded, true);
            }
            $rawResponse = $decoded;
        }

        $accountId = is_array($rawResponse) ? trim((string) ($rawResponse['_id'] ?? '')) : '';
        if ($accountId !== '') {
            Cache::forget("safehaven:account_snapshot:{$accountId}");
        }
    }

    /**
     * Clear the 3-minute SafeHaven balance snapshot cache for a user's SafeHaven virtual account.
     */
    public static function invalidateAccountSnapshotForUser(?User $user): void
    {
        if (!$user) {
            return;
        }

        $va = $user->provider_virtual_accounts()
            ->where('provider', 'safehaven')
            ->first();

        self::invalidateAccountSnapshotFromVirtualAccount($va);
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

        return trim((string) (
            $rawResponse['_id']
            ?? ''
        ));
    }

    /**
     * Dynamically routes settlement logs to the vertical's dedicated logger
     * (`FlightLogger`, `VirtualLogger`, `PaymentLogger`, or `BillLogger`).
     */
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
            default => BillLogger::class,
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
            'FLIGHT', 'FLIGHTS', 'FLIGHT_PAYMENT' => 'FLSWEEP',
            'BILL', 'BILLS', 'AIRTIME', 'DATA', 'ELECTRICITY', 'CABLE', 'TV' => 'VTSWEEP',
            'VIRTUAL_CARD', 'VIRTUAL_CARD_FUNDING', 'VIRTUAL_CARD_WITHDRAWAL' => 'REV-',
            'VTREVERSE' => 'VTREVERSE-',
            'ABS' => 'ABS-',
            'SUB' => 'SUB-',
            'EXCHANGE', 'CONVERSION' => 'FXSWEEP',
            'SMH' => 'SMH-',
            'BETTING', 'BETTING_FUND' => 'BET_REV_',
            default => 'REV-',
        };
    }

    private function isDuplicateTransmission(string $responseCode = ''): bool
    {
        return trim($responseCode) === '94';
    }
}
