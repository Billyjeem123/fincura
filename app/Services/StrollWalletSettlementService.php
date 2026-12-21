<?php

declare(strict_types=1);

namespace App\Services;

use App\Helpers\VirtualLogger;
use App\Models\Settings;
use App\Models\TransactionLog;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

class StrollWalletSettlementService
{
    public const ST_PROCESSING = 'processing';
    public const ST_FAILED = 'failed';
    public const ST_COMPLETED_NGN = 'completed';
    public const ST_COMPLETED_USDT = 'completed_payout';
    public const ST_AUTO = 'handled_by_auto_sweep';
    public const ST_NO_FEE = 'skipped_no_fee';
    public const ST_EXCHANGED = 'swept_exchanged';
    public const ST_NEEDS_REVIEW = 'needs_review';
    public const ST_UNSUPPORTED = 'skipped_unsupported_provider';

    private const MAX_ATTEMPTS = 5;
    private const STALE_LOCK_MINUTES = 2;
    private const DEFAULT_BANK_CODE = '090286';

    private const TERMINAL_STATUSES = [
        self::ST_COMPLETED_NGN,
        self::ST_COMPLETED_USDT,
        self::ST_AUTO,
        self::ST_NO_FEE,
        self::ST_UNSUPPORTED,
        self::ST_NEEDS_REVIEW,
    ];

    private const SAFE_TO_RETRY_FRAGMENTS = [
        'Unable to verify Master account details',
    ];

    public function __construct(
        protected SafeHavenRevenueSweepService $safeHavenSweep
    ) {
    }

    /*
    |--------------------------------------------------------------------------
    | NGN revenue sweep
    |--------------------------------------------------------------------------
    */



    public function dispatchNgnSweep(
        $amount,
        User $user,
        TransactionLog $transaction,
        $logger = null
    ): array {
        $transactionId = $transaction->getKey();

        $this->log('[DISPATCH-NGN-SWEEP-START] Initiating NGN revenue sweep dispatch check', [
            'transaction_id' => $transactionId,
            'user_id'        => $user->getKey(),
            'raw_amount'     => $amount,
        ]);

        try {
            $fee = $this->normalizeAmount($amount, 2);

            $this->log('[DISPATCH-NGN-SWEEP-CHECK-1] Normalized fee amount', [
                'transaction_id' => $transactionId,
                'normalized_fee' => $fee,
            ]);

            if (bccomp($fee, '0', 2) <= 0) {
                $this->log('[DISPATCH-NGN-SWEEP-SKIP] Fee amount is zero or negative', [
                    'transaction_id' => $transactionId,
                    'fee'            => $fee,
                ]);

                return $this->finish(
                    $transaction,
                    self::ST_NO_FEE,
                    'Skipped: no fee'
                );
            }

            $shouldSweepSetting = (bool) Settings::get('should_sweep');

            $this->log('[DISPATCH-NGN-SWEEP-CHECK-2] Evaluating global auto-sweep setting', [
                'transaction_id' => $transactionId,
                'should_sweep'   => $shouldSweepSetting,
            ]);

            if ($shouldSweepSetting) {
                $this->log('[DISPATCH-NGN-SWEEP-SKIP] Handled by global auto-sweep setting', [
                    'transaction_id' => $transactionId,
                ]);

                return $this->finish(
                    $transaction,
                    self::ST_AUTO,
                    'Skipped: handled by auto-sweep'
                );
            }

            $preferredProvider = Settings::get('preferred_provider');

            $this->log('[DISPATCH-NGN-SWEEP-CHECK-3] Verifying preferred provider setting', [
                'transaction_id'     => $transactionId,
                'preferred_provider' => $preferredProvider,
                'expected_provider'  => 'safehaven',
            ]);

            if ($preferredProvider !== 'safehaven') {
                $this->log('[DISPATCH-NGN-SWEEP-SKIP] Provider mismatch or unsupported', [
                    'transaction_id'     => $transactionId,
                    'preferred_provider' => $preferredProvider,
                ]);

                return $this->finish(
                    $transaction,
                    self::ST_UNSUPPORTED,
                    'Skipped: unsupported or mismatched provider'
                );
            }

            // Do NOT call claimSweep() here — SafeHavenRevenueSweepService::executeTransfer()
            // owns the atomic lockForUpdate() and fee_sweep_status = 'processing' transition.
            return $this->runNgnSweep($transaction, $user, $fee);

        } catch (Throwable $e) {
            $this->logError('[DISPATCH-NGN-SWEEP-UNEXPECTED] Caught exception during dispatch check', [
                'transaction_id' => $transactionId,
                'error'          => $e->getMessage(),
                'file'           => $e->getFile(),
                'line'           => $e->getLine(),
            ]);

            return $this->recordUnexpected($transaction, $e);
        }
    }


    private function runNgnSweep(
        TransactionLog $row,
        User $user,
        string $fee
    ): array {
        $transactionId = $row->getKey();

        $this->log('[RUN-NGN-SWEEP-START] Initiating NGN sweep execution', [
            'transaction_id' => $transactionId,
            'user_id' => $user->getKey(),
            'fee' => $fee,
        ]);

        try {
            $payload = [
                'service_type' => 'virtual_card',
                'source' => 'virtual_card',
                'reference_prefix' => 'SWP',
                'narration' => "Stroll Wallet Revenue Sweep - TX #{$transactionId}",
            ];

            $this->safeHavenSweep->executeTransfer(
                $fee,
                $payload,
                $user,
                $row
            );

            $row->refresh();

            $status = $row->fee_sweep_status;

            $this->log('[RUN-NGN-SWEEP-RESULT] Central settlement engine returned', [
                'transaction_id' => $transactionId,
                'status' => $status,
                'reference' => $row->fee_sweep_reference,
            ]);

            return match ($status) {
                'completed' => [
                    'success' => true,
                    'message' => 'Revenue swept successfully',
                ],

                'needs_review', 'processing' => [
                    'success' => false,
                    'status' => $status,
                    'message' => 'Sweep is awaiting settlement reconciliation',
                ],

                'skipped_auto_sweep', 'skipped_no_fee', 'skipped_zero_amount' => [
                    'success' => true,
                    'status' => $status,
                    'message' => 'Sweep was skipped according to settlement settings',
                ],

                default => [
                    'success' => false,
                    'status' => $status ?? 'unknown',
                    'message' => $row->fee_sweep_error
                        ?? 'Revenue sweep was not completed',
                ],
            };

        } catch (Throwable $e) {
            $this->log('[RUN-NGN-SWEEP-ERROR] Central settlement delegation failed', [
                'transaction_id' => $transactionId,
                'error' => $e->getMessage(),
                'exception_type' => get_class($e),
            ]);

            $row->refresh();

            // Do not overwrite a status already classified by the central engine.
            if (in_array($row->fee_sweep_status, [
                'needs_review',
                'processing',
                'completed',
            ], true)) {
                return [
                    'success' => $row->fee_sweep_status === 'completed',
                    'status' => $row->fee_sweep_status,
                    'message' => $row->fee_sweep_error
                        ?? 'Sweep outcome is being handled by the settlement engine',
                ];
            }

            return $this->recordUnexpected($row, $e);
        }
    }


    /*
    |--------------------------------------------------------------------------
    | USD/USDT revenue sweep
    |--------------------------------------------------------------------------
    */

    public function dispatchUsdtToNgnSweep(
        $feeUsd,
        User $user,
        TransactionLog $transaction
    ): array {
        try {
            $txStatus = strtolower(trim((string) ($transaction->status ?? '')));
            if (!in_array($txStatus, ['success', 'successful', 'completed'], true)) {
                return [
                    'success' => false,
                    'status'  => 'ineligible_tx_status',
                    'message' => "Transaction #{$transaction->getKey()} is in '{$txStatus}' state and cannot be swept yet.",
                ];
            }

            $fee = $this->normalizeAmount($feeUsd, 8);

            if (bccomp($fee, '0', 8) <= 0) {
                return $this->finish(
                    $transaction,
                    self::ST_NO_FEE,
                    'Skipped: no fee'
                );
            }

            if (filter_var(Settings::get('should_sweep', false), FILTER_VALIDATE_BOOLEAN)) {
                return $this->finish(
                    $transaction,
                    self::ST_AUTO,
                    'Skipped: handled by auto-sweep'
                );
            }

            $row = $this->claimSweep($transaction);

            if (!$row) {
                $transaction->refresh();
                $currentStatus = (string) ($transaction->fee_sweep_status ?? 'unknown');
                $alreadyDone   = in_array($currentStatus, [
                    self::ST_COMPLETED_NGN,
                    self::ST_COMPLETED_USDT,
                    self::ST_AUTO,
                    self::ST_NO_FEE,
                ], true);

                return [
                    'success' => $alreadyDone,
                    'status'  => $currentStatus,
                    'message' => $alreadyDone
                        ? "Already settled ({$currentStatus})."
                        : ($transaction->fee_sweep_error ?: "Sweep was not executed (current status: {$currentStatus})."),
                ];
            }

            return $this->runUsdtSweep($row, $fee);
        } catch (SweepException $e) {
            return $this->recordSweepFailure($transaction, $e);
        } catch (Throwable $e) {
            return $this->recordUnexpected($transaction, $e);
        }
    }

    private function runUsdtSweep(
        TransactionLog $row,
        string $feeUsd
    ): array {
        $transactionId = $row->getKey();

        $this->log('[RUN-USDT-SWEEP-START] Initiating USDT fee sweep flow', [
            'transaction_id' => $transactionId,
            'fee_usd'        => $feeUsd,
        ]);

        $strowallet = app(InitializeStrollwallet::class);
        $publicKey = config('services.strollwallet.public_key');

        if (empty($publicKey)) {
            $this->log('[RUN-USDT-SWEEP-ERROR] Strowallet public key missing from configuration', [
                'transaction_id' => $transactionId,
            ]);

            throw new SweepException(
                self::ST_FAILED,
                'Strowallet public key is not configured'
            );
        }

        /*
         * STEP 1: Exchange USD to NGN.
         */
        $meta = $this->getMeta($row);

        $this->log('[RUN-USDT-SWEEP-STEP-1-CHECK] Evaluating USD to NGN exchange checkpoint state', [
            'transaction_id'      => $transactionId,
            'exchange_done'       => !empty($meta['exchange_done']),
            'exchange_started_at' => $meta['exchange_started_at'] ?? null,
        ]);

        if (empty($meta['exchange_done'])) {
            if (!empty($meta['exchange_started_at'])) {
                $this->log('[RUN-USDT-SWEEP-STEP-1-STUCK] Detected unconfirmed in-flight exchange attempt', [
                    'transaction_id'      => $transactionId,
                    'exchange_started_at' => $meta['exchange_started_at'],
                ]);

                throw new SweepException(
                    self::ST_NEEDS_REVIEW,
                    'Previous exchange request has an uncertain outcome. Verify with Strowallet.'
                );
            }

            $exchangeRef = 'EXCH-' . $transactionId;

            $this->log('[RUN-USDT-SWEEP-STEP-1-START] Dispatching FX conversion call to Strowallet', [
                'transaction_id' => $transactionId,
                'exchange_ref'   => $exchangeRef,
                'from_currency'  => 'USD',
                'to_currency'    => 'NGN',
                'amount'         => $feeUsd,
            ]);

            $this->mergeMeta($row, [
                'exchange_started_at' => now()->toDateTimeString(),
                'exchange_ref'        => $exchangeRef,
            ]);

            $exchange = $strowallet->callProvider(
                '/exchangecurrency/',
                [
                    'public_key'    => $publicKey,
                    'from_currency' => 'USD',
                    'to_currency'   => 'NGN',
                    'amount'        => $feeUsd,
                    'reference'     => $exchangeRef,
                ],
                'POST'
            );

            $this->log('[RUN-USDT-SWEEP-STEP-1-RESPONSE] Strowallet exchange API response received', [
                'transaction_id' => $transactionId,
                'exchange_ref'   => $exchangeRef,
                'response'       => $exchange,
            ]);

            if (empty($exchange['success'])) {
                $this->log('[RUN-USDT-SWEEP-STEP-1-FAIL] Exchange API reported non-success', [
                    'transaction_id'  => $transactionId,
                    'exchange_ref'    => $exchangeRef,
                    'outcome_unknown' => !empty($exchange['outcome_unknown']),
                    'message'         => $exchange['message'] ?? null,
                ]);

                if (!empty($exchange['outcome_unknown'])) {
                    throw new SweepException(
                        self::ST_NEEDS_REVIEW,
                        'Exchange outcome unknown: ' . ($exchange['message'] ?? 'Provider response unavailable')
                    );
                }

                $this->mergeMeta($row, [
                    'exchange_started_at' => null,
                ]);

                throw new SweepException(
                    self::ST_FAILED,
                    'Exchange rejected: ' . ($exchange['message'] ?? 'Unknown provider error')
                );
            }

            if ($this->providerExplicitlyRejected($exchange)) {
                $this->log('[RUN-USDT-SWEEP-STEP-1-REJECTED] Provider explicitly rejected the exchange request', [
                    'transaction_id' => $transactionId,
                    'exchange_ref'   => $exchangeRef,
                    'error_message'  => $this->providerMessage($exchange),
                ]);

                $this->mergeMeta($row, [
                    'exchange_started_at' => null,
                ]);

                throw new SweepException(
                    self::ST_FAILED,
                    'Strowallet rejected the exchange: ' . $this->providerMessage($exchange)
                );
            }

            $credited = $this->extractAmountCredited($exchange);

            $this->log('[RUN-USDT-SWEEP-STEP-1-PARSE] Validating extracted NGN amount credited', [
                'transaction_id' => $transactionId,
                'raw_credited'   => $credited,
            ]);

            if (
                $credited === null ||
                !is_numeric($credited) ||
                bccomp($this->normalizeAmount($credited, 2), '0', 2) <= 0
            ) {
                $this->log('[RUN-USDT-SWEEP-STEP-1-INVALID-AMOUNT] NGN credited amount validation failed', [
                    'transaction_id' => $transactionId,
                    'raw_credited'   => $credited,
                ]);

                throw new SweepException(
                    self::ST_NEEDS_REVIEW,
                    'Exchange response received but NGN amount credited is missing or invalid'
                );
            }

            $ngnAmount = $this->normalizeAmount($credited, 2);

            $meta = $this->mergeMeta($row, [
                'exchange_done'         => true,
                'exchange_started_at'   => null,
                'exchange_ref'          => $exchangeRef,
                'ngn_amount'            => $ngnAmount,
                'exchange_completed_at' => now()->toDateTimeString(),
            ]);

            $row->update([
                'fee_sweep_status' => self::ST_EXCHANGED,
                'fee_sweep_error'  => null,
            ]);

            $this->log('[RUN-USDT-SWEEP-STEP-1-SUCCESS] Exchange confirmed and checkpoint persisted', [
                'transaction_id' => $transactionId,
                'exchange_ref'   => $exchangeRef,
                'ngn_amount'     => $ngnAmount,
            ]);
        } else {
            $ngnAmount = $this->normalizeAmount(
                $meta['ngn_amount'] ?? 0,
                2
            );

            $this->log('[RUN-USDT-SWEEP-STEP-1-SKIP] Resuming flow using previously completed exchange checkpoint', [
                'transaction_id' => $transactionId,
                'exchange_ref'   => $meta['exchange_ref'] ?? null,
                'ngn_amount'     => $ngnAmount,
            ]);

            if (bccomp($ngnAmount, '0', 2) <= 0) {
                $this->log('[RUN-USDT-SWEEP-STEP-1-ERROR] Missing NGN amount on resumed exchange state', [
                    'transaction_id' => $transactionId,
                    'raw_ngn_meta'   => $meta['ngn_amount'] ?? null,
                ]);

                throw new SweepException(
                    self::ST_NEEDS_REVIEW,
                    'Exchange was marked complete but its NGN amount is missing'
                );
            }
        }

        /*
         * STEP 2: SafeHaven revenue account name enquiry.
         */
        $revenueAccount = Settings::get('safehaven_revenue_account');
        $bankCode = self::DEFAULT_BANK_CODE;

        $this->log('[RUN-USDT-SWEEP-STEP-2-START] Performing name enquiry check for target revenue account', [
            'transaction_id'  => $transactionId,
            'revenue_account' => $revenueAccount ? '***' . substr($revenueAccount, -4) : null,
            'bank_code'       => $bankCode,
        ]);

        if (empty($revenueAccount)) {
            $this->log('[RUN-USDT-SWEEP-STEP-2-ERROR] Revenue account setting missing', [
                'transaction_id' => $transactionId,
            ]);

            throw new SweepException(
                self::ST_FAILED,
                'safehaven_revenue_account setting is empty'
            );
        }

        $enquiry = $strowallet->callProvider(
            '/banks/get-customer-name/',
            [
                'public_key'     => $publicKey,
                'bank_code'      => $bankCode,
                'account_number' => $revenueAccount,
            ],
            'GET'
        );

        $this->log('[RUN-USDT-SWEEP-STEP-2-RESPONSE] Name enquiry response received', [
            'transaction_id' => $transactionId,
            'response'       => $enquiry,
        ]);

        if (empty($enquiry['success']) || $this->providerExplicitlyRejected($enquiry)) {
            $this->log('[RUN-USDT-SWEEP-STEP-2-FAIL] Name enquiry rejected by provider', [
                'transaction_id' => $transactionId,
                'error_message'  => $this->providerMessage($enquiry),
            ]);

            throw new SweepException(
                self::ST_FAILED,
                'Name enquiry failed: ' . $this->providerMessage($enquiry)
            );
        }

        $sessionId = $this->extractNameEnquiryReference($enquiry);

        $this->log('[RUN-USDT-SWEEP-STEP-2-SUCCESS] Name enquiry resolved session ID', [
            'transaction_id' => $transactionId,
            'session_id'     => $sessionId,
        ]);

        if (empty($sessionId)) {
            $this->log('[RUN-USDT-SWEEP-STEP-2-MISSING-SESSION] Name enquiry missing sessionId', [
                'transaction_id' => $transactionId,
            ]);

            throw new SweepException(
                self::ST_FAILED,
                'Name enquiry succeeded but no sessionId was returned'
            );
        }

        /*
         * STEP 3: Bank transfer.
         */
        $transferRef = 'SWP-' . $transactionId;
        $meta = $this->getMeta($row);

        $this->log('[RUN-USDT-SWEEP-STEP-3-CHECK] Checking for prior bank transfer execution markers', [
            'transaction_id'      => $transactionId,
            'transfer_ref'        => $transferRef,
            'transfer_started_at' => $meta['transfer_started_at'] ?? null,
        ]);

        if (!empty($meta['transfer_started_at'])) {
            $this->log('[RUN-USDT-SWEEP-STEP-3-STUCK] In-flight transfer detected without definitive outcome', [
                'transaction_id'      => $transactionId,
                'transfer_started_at' => $meta['transfer_started_at'],
            ]);

            throw new SweepException(
                self::ST_NEEDS_REVIEW,
                'A previous bank transfer has an uncertain outcome. Verify with Strowallet.'
            );
        }

        $this->log('[RUN-USDT-SWEEP-STEP-3-START] Dispatching bank payout request to provider', [
            'transaction_id'         => $transactionId,
            'transfer_ref'           => $transferRef,
            'amount_ngn'             => $ngnAmount,
            'bank_code'              => $bankCode,
            'name_enquiry_reference' => $sessionId,
        ]);

        $this->mergeMeta($row, [
            'transfer_started_at'    => now()->toDateTimeString(),
            'transfer_ref'          => $transferRef,
            'name_enquiry_reference' => $sessionId,
        ]);

        $transfer = $strowallet->callProvider(
            '/banks/request/',
            [
                'public_key'             => $publicKey,
                'amount'                 => $ngnAmount,
                'bank_code'              => $bankCode,
                'account_number'         => $revenueAccount,
                'narration'              => 'Platform USDT Swap Fee Deduction - Txn #' . $transferRef,
                'name_enquiry_reference' => $sessionId,
                'mode'                   => config('services.strollwallet.mode', 'live'),
                'reference'              => $transferRef,
            ],
            'POST'
        );

        $this->log('[RUN-USDT-SWEEP-STEP-3-RESPONSE] Bank transfer API response received', [
            'transaction_id' => $transactionId,
            'transfer_ref'   => $transferRef,
            'response'       => $transfer,
        ]);

        if (empty($transfer['success'])) {
            $statusCode = $transfer['status_code'] ?? null;

            $this->log('[RUN-USDT-SWEEP-STEP-3-FAIL] Bank transfer request non-success', [
                'transaction_id'  => $transactionId,
                'transfer_ref'    => $transferRef,
                'status_code'     => $statusCode,
                'outcome_unknown' => !empty($transfer['outcome_unknown']),
                'message'         => $transfer['message'] ?? null,
            ]);

            if (!empty($transfer['outcome_unknown'])) {
                throw new SweepException(
                    self::ST_NEEDS_REVIEW,
                    'Transfer outcome unknown: ' . ($transfer['message'] ?? 'Provider response unavailable')
                );
            }

            if (
                $statusCode !== null &&
                $statusCode >= 400 &&
                $statusCode < 500
            ) {
                $this->mergeMeta($row, [
                    'transfer_started_at' => null,
                ]);

                throw new SweepException(
                    self::ST_FAILED,
                    'Transfer rejected by provider: ' . $this->providerMessage($transfer)
                );
            }

            throw new SweepException(
                self::ST_NEEDS_REVIEW,
                'Transfer outcome is uncertain: ' . $this->providerMessage($transfer)
            );
        }

        if ($this->providerExplicitlyRejected($transfer)) {
            $this->log('[RUN-USDT-SWEEP-STEP-3-REJECTED] Bank transfer explicitly rejected by provider logic', [
                'transaction_id' => $transactionId,
                'transfer_ref'   => $transferRef,
                'error_message'  => $this->providerMessage($transfer),
            ]);

            $this->mergeMeta($row, [
                'transfer_started_at' => null,
            ]);

            throw new SweepException(
                self::ST_FAILED,
                'Provider rejected transfer: ' . $this->providerMessage($transfer)
            );
        }

        /*
         * Final completion step.
         */
        $this->log('[RUN-USDT-SWEEP-STEP-3-SUCCESS] Clearing locks and marking sweep completed', [
            'transaction_id' => $transactionId,
            'transfer_ref'   => $transferRef,
            'ngn_amount'     => $ngnAmount,
        ]);

        $this->mergeMeta($row, [
            'transfer_started_at'   => null,
            'transfer_completed_at' => now()->toDateTimeString(),
        ]);

        $row->update([
            'fee_sweep_status'    => self::ST_COMPLETED_USDT,
            'fee_sweep_error'     => null,
            'fee_swept_at'        => now(),
            'fee_sweep_reference' => $transferRef,
        ]);

        $this->log('[RUN-USDT-SWEEP-COMPLETE] USDT revenue sweep finished successfully', [
            'transaction_id' => $transactionId,
            'transfer_ref'   => $transferRef,
            'ngn_amount'     => $ngnAmount,
        ]);

        return [
            'success' => true,
            'message' => 'USDT fee converted and swept successfully',
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Recovery / retry entry point
    |--------------------------------------------------------------------------
    */



    /**
     * Recovers eligible failed and interrupted USD/USDT Strowallet revenue sweeps ONLY.
     * NGN SafeHaven sweeps are owned exclusively by SafeHavenSettlementService & sweeps:reconcile-revenue.
     */
    public function retryFailedSweeps(int $limit = 50): int
    {
        if (filter_var(Settings::get('should_sweep', false), FILTER_VALIDATE_BOOLEAN)) {
            $this->log('[RETRY-USD-SWEEPS] Auto-sweep is enabled. Skipping USD sweep recovery.');
            return 0;
        }

        $limit = max(1, min(200, $limit));

        $rows = TransactionLog::query()
            ->where('type', 'debit')
            ->whereIn('currency', ['USD', 'USDT'])
            ->whereIn('service_type', ['virtual_card', 'conversion'])
            ->whereIn('status', ['success', 'successful', 'completed'])
            ->where(function ($query) {
                $query->whereIn('fee_sweep_status', [
                    self::ST_FAILED,
                    'failed_usd_sweep',
                    self::ST_EXCHANGED,
                    'pending',
                ])->orWhere(function ($staleQuery) {
                    $staleQuery->where(
                        'fee_sweep_status',
                        self::ST_PROCESSING
                    )->where(
                        'updated_at',
                        '<',
                        now()->subMinutes(self::STALE_LOCK_MINUTES)
                    );
                });
            })
            ->where('fee_sweep_attempts', '<', self::MAX_ATTEMPTS)
            ->orderBy('created_at')
            ->limit($limit)
            ->get();

        $processed = 0;

        foreach ($rows as $row) {
            try {
                $user = User::find($row->user_id);

                if (!$user) {
                    $this->logError('Recovery skipped: user not found', [
                        'transaction_id' => $row->getKey(),
                        'user_id'        => $row->user_id,
                    ]);

                    continue;
                }

                // USD/USDT sweeps convert and transfer ONLY the platform fee (`charges`), never card principal.
                $fee = (string) ($row->charges ?? '0');
                if (bccomp($this->normalizeAmount($fee, 8), '0', 8) <= 0) {
                    $this->finish($row, self::ST_NO_FEE, 'Skipped: no USD fee to sweep');
                    continue;
                }

                // Do NOT blindly reset stale 'processing' rows to 'failed'; claimSweep() inspects
                // exchange_started_at / transfer_started_at and safely escalates uncertain outcomes to needs_review.
                $result = $this->dispatchUsdtToNgnSweep($fee, $user, $row);
                if (!empty($result['success'])) {
                    $processed++;
                }
            } catch (Throwable $e) {
                $this->recordUnexpected($row, $e);
            }
        }

        return $processed;
    }
    /*
    |--------------------------------------------------------------------------
    | Atomic claim
    |--------------------------------------------------------------------------
    */


    private function claimSweep(TransactionLog $transaction): ?TransactionLog
    {
        $transactionId = $transaction->getKey();

        $this->log('[CLAIM-SWEEP-START] Initiating atomic sweep claim check', [
            'transaction_id' => $transactionId,
            'current_status' => $transaction->fee_sweep_status,
            'attempts'       => $transaction->fee_sweep_attempts,
        ]);

        return DB::transaction(function () use ($transaction, $transactionId) {
            $row = TransactionLog::query()
                ->whereKey($transactionId)
                ->lockForUpdate()
                ->first();

            if (!$row) {
                $this->log('[CLAIM-SWEEP-SKIP] Transaction log row not found under lock', [
                    'transaction_id' => $transactionId,
                ]);

                return null;
            }

            $status = $row->fee_sweep_status;

            $this->log('[CLAIM-SWEEP-LOCKED] Row locked for update', [
                'transaction_id' => $transactionId,
                'db_status'      => $status,
                'attempts'       => $row->fee_sweep_attempts,
                'updated_at'     => $row->updated_at?->toDateTimeString(),
            ]);

            if (in_array($status, self::TERMINAL_STATUSES, true)) {
                $this->log('[CLAIM-SWEEP-SKIP] Transaction reached terminal state, skipping claim', [
                    'transaction_id'  => $transactionId,
                    'terminal_status' => $status,
                ]);

                return null;
            }

            $meta = $this->getMeta($row);

            /*
             * A previous transfer request may already have moved money.
             * Never automatically submit it again.
             */
            if (!empty($meta['transfer_started_at'])) {
                $startedAt = Carbon::parse($meta['transfer_started_at']);
                $isStale = $startedAt->lte(now()->subMinutes(self::STALE_LOCK_MINUTES));

                $this->log('[CLAIM-SWEEP-CHECK] In-flight transfer marker detected', [
                    'transaction_id'      => $transactionId,
                    'transfer_started_at' => $meta['transfer_started_at'],
                    'is_stale'            => $isStale,
                    'stale_threshold_min' => self::STALE_LOCK_MINUTES,
                ]);

                if ($isStale) {
                    $this->log('[CLAIM-SWEEP-ESCALATE] Stale transfer lock detected, escalating to needs_review', [
                        'transaction_id' => $transactionId,
                    ]);

                    $row->update([
                        'fee_sweep_status' => self::ST_NEEDS_REVIEW,
                        'fee_sweep_error'  => 'Previous transfer request was submitted but its outcome was not recorded. Verify with provider.',
                    ]);
                }

                return null;
            }

            /*
             * Same rule for an exchange whose response was never saved.
             * The stable reference alone is not proof that Strowallet
             * supports idempotency.
             */
            if (
                !empty($meta['exchange_started_at']) &&
                empty($meta['exchange_done'])
            ) {
                $startedAt = Carbon::parse($meta['exchange_started_at']);
                $isStale = $startedAt->lte(now()->subMinutes(self::STALE_LOCK_MINUTES));

                $this->log('[CLAIM-SWEEP-CHECK] Unconfirmed in-flight exchange marker detected', [
                    'transaction_id'      => $transactionId,
                    'exchange_started_at' => $meta['exchange_started_at'],
                    'is_stale'            => $isStale,
                    'stale_threshold_min' => self::STALE_LOCK_MINUTES,
                ]);

                if ($isStale) {
                    $this->log('[CLAIM-SWEEP-ESCALATE] Stale exchange lock detected, escalating to needs_review', [
                        'transaction_id' => $transactionId,
                    ]);

                    $row->update([
                        'fee_sweep_status' => self::ST_NEEDS_REVIEW,
                        'fee_sweep_error'  => 'Previous exchange request was submitted but its outcome was not recorded. Verify with provider.',
                    ]);
                }

                return null;
            }

            if (
                $status === self::ST_PROCESSING &&
                $row->updated_at &&
                $row->updated_at->gt(now()->subMinutes(self::STALE_LOCK_MINUTES))
            ) {
                $this->log('[CLAIM-SWEEP-SKIP] Active processing lock present, skipping claim', [
                    'transaction_id' => $transactionId,
                    'updated_at'     => $row->updated_at->toDateTimeString(),
                ]);

                return null;
            }

            if ((int) $row->fee_sweep_attempts >= self::MAX_ATTEMPTS) {
                $this->log('[CLAIM-SWEEP-MAX-ATTEMPTS] Max sweep attempts reached, escalating to needs_review', [
                    'transaction_id' => $transactionId,
                    'attempts'       => $row->fee_sweep_attempts,
                    'max_allowed'    => self::MAX_ATTEMPTS,
                ]);

                $row->update([
                    'fee_sweep_status' => self::ST_NEEDS_REVIEW,
                    'fee_sweep_error'  => 'Maximum automatic sweep attempts reached',
                ]);

                return null;
            }

            $newAttemptCount = (int) $row->fee_sweep_attempts + 1;

            $row->update([
                'fee_sweep_status'   => self::ST_PROCESSING,
                'fee_sweep_attempts' => $newAttemptCount,
                'fee_sweep_error'    => null,
            ]);

            $this->log('[CLAIM-SWEEP-SUCCESS] Row successfully claimed for processing', [
                'transaction_id' => $transactionId,
                'new_status'     => self::ST_PROCESSING,
                'attempt_number' => $newAttemptCount,
            ]);

            return $row->fresh();
        });
    }
    /*
    |--------------------------------------------------------------------------
    | Status and provider response helpers
    |--------------------------------------------------------------------------
    */

    private function providerExplicitlyRejected(array $response): bool
    {
        $body = $response['data'] ?? [];

        if (!is_array($body)) {
            $this->log('[PROVIDER-CHECK-SKIP] Response body is not an array', [
                'raw_type' => gettype($body),
            ]);

            return false;
        }

        // Check explicit boolean/false flags across provider payload paths
        foreach ([
                     'success',
                     'data.success',
                     'data.data.success',
                 ] as $path) {
            $value = data_get($body, $path);

            if ($value === false || $value === 0 || $value === 'false') {
                $this->log('[PROVIDER-CHECK-REJECTED] Explicit false flag detected', [
                    'matched_path'  => $path,
                    'matched_value' => $value,
                    'body'          => $body,
                ]);

                return true;
            }
        }

        // Check status string keywords across provider payload paths
        foreach ([
                     'status',
                     'data.status',
                     'data.data.status',
                 ] as $path) {
            $rawStatus = data_get($body, $path);
            $status    = strtolower((string) ($rawStatus ?? ''));

            if (in_array($status, ['failed', 'failure', 'rejected', 'error'], true)) {
                $this->log('[PROVIDER-CHECK-REJECTED] Explicit rejection status keyword detected', [
                    'matched_path'   => $path,
                    'raw_status'     => $rawStatus,
                    'parsed_status'  => $status,
                    'body'           => $body,
                ]);

                return true;
            }
        }

        $this->log('[PROVIDER-CHECK-PASSED] Provider response passed explicit rejection check', [
            'body' => $body,
        ]);

        return false;
    }

    private function providerMessage(array $response): string
    {
        return (string) (
            $response['message']
            ?? data_get($response, 'data.message')
            ?? data_get($response, 'data.data.message')
            ?? 'Unknown provider response'
        );
    }

    private function extractAmountCredited(array $response): mixed
    {
        $body = $response['data'] ?? [];

        return data_get($body, 'data.data.amount_credited')
            ?? data_get($body, 'data.amount_credited')
            ?? data_get($body, 'amount_credited');
    }

    private function extractNameEnquiryReference(array $response): ?string
    {
        $body = $response['data'] ?? [];

        $reference = data_get($body, 'data.data.sessionId')
            ?? data_get($body, 'data.sessionId')
            ?? data_get($body, 'data.data.name_enquiry_reference')
            ?? data_get($body, 'data.name_enquiry_reference')
            ?? data_get($body, 'sessionId');

        return is_scalar($reference) && trim((string) $reference) !== ''
            ? (string) $reference
            : null;
    }

    /*
|--------------------------------------------------------------------------
| Persistence helpers
|--------------------------------------------------------------------------
*/

    private function finish(
        TransactionLog $transaction,
        string $status,
        string $message
    ): array {
        $transactionId = $transaction->getKey();

        $this->log('[FINISH-SWEEP-START] Updating transaction to final state', [
            'transaction_id' => $transactionId,
            'target_status'  => $status,
            'message'        => $message,
        ]);

        $transaction->update([
            'fee_sweep_status' => $status,
            'fee_sweep_error'  => null,
        ]);

        $this->log('[FINISH-SWEEP-SUCCESS] Transaction sweep finalized', [
            'transaction_id' => $transactionId,
            'status'         => $status,
            'message'        => $message,
        ]);

        return [
            'success' => true,
            'message' => $message,
        ];
    }

    private function recordSweepFailure(
        TransactionLog $row,
        SweepException $e
    ): array {
        $transactionId = $row->getKey();

        $this->logError('[SWEEP-FAILURE-RECORD] Domain sweep exception caught', [
            'transaction_id' => $transactionId,
            'target_status'  => $e->status,
            'error_message'  => $e->getMessage(),
        ]);

        try {
            $row->update([
                'fee_sweep_status' => $e->status,
                'fee_sweep_error'  => $e->getMessage(),
            ]);

            $this->log('[SWEEP-FAILURE-PERSISTED] Failure state recorded in database', [
                'transaction_id' => $transactionId,
                'status'         => $e->status,
            ]);
        } catch (Throwable $persistError) {
            $this->logError('[SWEEP-FAILURE-PERSIST-ERROR] Failed to save sweep exception state to database', [
                'transaction_id' => $transactionId,
                'error'          => $persistError->getMessage(),
                'target_status'  => $e->status,
            ]);
        }

        return [
            'success' => false,
            'message' => $e->getMessage(),
            'status'  => $e->status,
        ];
    }

    private function recordUnexpected(
        TransactionLog $transaction,
        Throwable $e
    ): array {
        $transactionId = $transaction->getKey();

        $this->logError('[UNEXPECTED-ERROR-START] Unexpected system exception caught during sweep flow', [
            'transaction_id' => $transactionId,
            'error'          => $e->getMessage(),
            'file'           => $e->getFile(),
            'line'           => $e->getLine(),
            'exception_class'=> get_class($e),
        ]);

        try {
            DB::transaction(function () use ($transaction, $transactionId, $e) {
                $row = TransactionLog::query()
                    ->whereKey($transactionId)
                    ->lockForUpdate()
                    ->first();

                if (!$row) {
                    $this->logError('[UNEXPECTED-ERROR-SKIP] Row missing under lock during fallback update', [
                        'transaction_id' => $transactionId,
                    ]);

                    return;
                }

                if (in_array($row->fee_sweep_status, self::TERMINAL_STATUSES, true)) {
                    $this->log('[UNEXPECTED-ERROR-SKIP] Row already in terminal state, skipping fallback state update', [
                        'transaction_id'  => $transactionId,
                        'terminal_status' => $row->fee_sweep_status,
                    ]);

                    return;
                }

                $meta = $this->getMeta($row);

                $uncertain = !empty($meta['transfer_started_at'])
                    || !empty($meta['exchange_started_at']);

                $targetStatus = $uncertain
                    ? self::ST_NEEDS_REVIEW
                    : self::ST_FAILED;

                $this->log('[UNEXPECTED-ERROR-PERSISTING] Writing safety status fallback to database', [
                    'transaction_id'      => $transactionId,
                    'target_status'       => $targetStatus,
                    'is_uncertain'        => $uncertain,
                    'transfer_started_at' => $meta['transfer_started_at'] ?? null,
                    'exchange_started_at' => $meta['exchange_started_at'] ?? null,
                ]);

                $row->update([
                    'fee_sweep_status' => $targetStatus,
                    'fee_sweep_error'  => $e->getMessage(),
                ]);

                $this->log('[UNEXPECTED-ERROR-PERSISTED] Unexpected failure state recorded', [
                    'transaction_id' => $transactionId,
                    'status'         => $targetStatus,
                ]);
            });
        } catch (Throwable $persistError) {
            $this->logError('[UNEXPECTED-ERROR-PERSIST-ERROR] Failed to persist unexpected error to DB', [
                'transaction_id' => $transactionId,
                'original_error' => $e->getMessage(),
                'persist_error'  => $persistError->getMessage(),
            ]);
        }

        return [
            'success' => false,
            'message' => 'Revenue sweep failed. Check the sweep status and logs.',
        ];
    }

    private function getMeta(TransactionLog $row): array
    {
        $meta = $row->fee_sweep_meta;

        if (is_string($meta)) {
            $meta = json_decode($meta, true);
        }

        return is_array($meta) ? $meta : [];
    }

    private function mergeMeta(
        TransactionLog $row,
        array $values
    ): array {
        $merged = DB::transaction(function () use ($row, $values) {
            $locked = TransactionLog::query()
                ->whereKey($row->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $current = $this->getMeta($locked);
            $updated = array_merge($current, $values);

            $locked->update([
                'fee_sweep_meta' => $updated,
            ]);

            return $updated;
        });

        $row->refresh();

        return $merged;
    }

    /*
    |--------------------------------------------------------------------------
    | Utility
    |--------------------------------------------------------------------------
    */

    private function isSafeToRetry(Throwable $e): bool
    {
        foreach (self::SAFE_TO_RETRY_FRAGMENTS as $fragment) {
            if (stripos($e->getMessage(), $fragment) !== false) {
                return true;
            }
        }

        return false;
    }

    private function normalizeAmount($value, int $scale): string
    {
        if (is_float($value)) {
            $value = sprintf('%.' . $scale . 'F', $value);
        }

        $value = trim((string) $value);

        if (!is_numeric($value) || stripos($value, 'e') !== false) {
            return bcadd('0', '0', $scale);
        }

        return bcadd($value, '0', $scale);
    }

    private function log(
        string $message,
        array $context = []
    ): void {
        VirtualLogger::log('[REVENUE-SWEEP] ' . $message, $context);
    }

    private function logError(
        string $message,
        array $context = []
    ): void {
        VirtualLogger::error('[REVENUE-SWEEP] ' . $message, $context);
    }
}

class SweepException extends \RuntimeException
{
    public function __construct(
        public string $status,
        string $message
    ) {
        parent::__construct($message);
    }
}
