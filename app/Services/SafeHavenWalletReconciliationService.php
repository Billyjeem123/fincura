<?php

declare(strict_types=1);

namespace App\Services;

use App\Helpers\ReconcileLogger;
use App\Http\Controllers\v1\Webhook\SafeHavenWebhookController;
use App\Models\FinancialDiscrepancy;
use App\Models\SafeHavenTransaction;
use App\Models\Settings;
use App\Models\TransactionLog;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

class SafeHavenWalletReconciliationService
{
    private const ELIGIBLE_TX_STATUSES = ['success', 'successful', 'completed', 'delivered'];

    /**
     * Ignore sub-₦1.00 decimal/kobo differences (strictly < ₦1.00 by default) so fractional
     * rounding gaps never block transactions or trigger discrepancy errors.
     * Can be overridden via Settings::get('reconcile_tolerance_amount').
     */
    private const DEFAULT_TOLERANCE = '0.99';

    /**
     * Maximum unexplained shortfall (in Naira) that can be auto-settled without admin sign-off.
     * Can be overridden via Settings::get('reconcile_auto_settle_cap').
     */
    private const DEFAULT_AUTO_SETTLE_CAP = '500.00';

    private const SYSTEM_REFERENCE_PREFIXES = [
        'REV-', 'VTSWEEP', 'FLSWEEP', 'VTREVERSE-', 'ABS-', 'SUB-', 'EXCH-', 'SMH-',
        'BET_REV_', 'FLIGHT_REV_', 'SHDISB-', 'FXSWEEP', 'PAYOUT-', 'SWP',
    ];

    private const MAX_SINGLE_BANK_FEE = '500.00';

    private const BANK_FEE_KEYWORDS = [
        'stamp duty',
        'emtl',
        'electronic money transfer levy',
        'vat',
        'value added tax',
        'sms charge',
        'sms alert',
        'account maintenance',
        'maintenance fee',
    ];

    public function __construct(
        private readonly SafeHavenApiService                   $api,
        private readonly SafeHavenSettlementService            $settlement,
        private readonly SafeHavenOutboundSubsidizationService $subsidyService,
        private readonly SafeHavenWebhookController            $webhookController
    )
    {
    }

    /**
     * Reconcile a single user's isolated SafeHaven virtual account against their local wallet.
     * Automatically heals verified drift, auto-settles bounded shortfalls, ignores kobo dust
     * up to ±₦0.60, and records a full audit trail in `financial_discrepancies` for admin review.
     */
    public function reconcileUser(int $userId, int $lookbackDays = 7): array
    {
        if (filter_var(Settings::get('should_sweep', false), FILTER_VALIDATE_BOOLEAN)) {
            return ['status' => 'skipped_auto_sweep', 'message' => 'Global auto-sweep is enabled.'];
        }

        $lock = Cache::lock("safehaven:reconcile_user:{$userId}", 90);
        if (!$lock->get()) {
            return ['status' => 'skipped_locked', 'message' => 'Reconciliation already running for this user.'];
        }

        try {
            $user = User::with('wallet')->find($userId);
            if (!$user || !$user->wallet) {
                return ['status' => 'user_or_wallet_missing'];
            }

            $virtualAccount = $this->resolveSafeHavenVirtualAccount($user);
            if (!$virtualAccount) {
                return ['status' => 'no_virtual_account'];
            }

            $providerAccountId = $this->extractProviderAccountId($virtualAccount);
            if ($providerAccountId === '' || preg_match('/^\d{10}$/', $providerAccountId)) {
                return ['status' => 'missing_provider_account_id'];
            }

            $tolerance = $this->alignmentTolerance();

            ReconcileLogger::log('[WALLET-RECONCILE] Starting user wallet reconciliation.', [
                'user_id' => $user->id,
                'virtual_account' => $virtualAccount->account_number,
                'provider_account_id' => $providerAccountId,
                'lookback_days' => $lookbackDays,
                'tolerance' => $tolerance,
            ]);

            // STEP 0: Capture BEFORE snapshot so admin always sees exact pre-reconciliation state
            $initialSnapshot = $this->fetchAlignmentSnapshot($user, $providerAccountId);
            if (!$initialSnapshot['success']) {
                return ['status' => 'provider_unreachable', 'message' => $initialSnapshot['message']];
            }

            // STEP 1: Clear in-flight sweeps and failed subsidies first
            $drained = [
                'sweeps_reconciled' => $this->drainPendingSweeps($user->id),
                'subsidies_retried' => $this->drainFailedSubsidies($user->id),
            ];

            $didDrainWork = ($drained['sweeps_reconciled'] > 0 || $drained['subsidies_retried'] > 0);

            // STEP 2: Re-check alignment after draining (reuse initial snapshot if nothing was drained)
            $postDrainSnapshot = $didDrainWork
                ? $this->fetchAlignmentSnapshot($user, $providerAccountId)
                : $initialSnapshot;

            if (!$postDrainSnapshot['success']) {
                return ['status' => 'provider_unreachable', 'message' => $postDrainSnapshot['message']];
            }

            if ($this->isAligned($postDrainSnapshot['delta'], $postDrainSnapshot['raw_delta'] ?? null)) {
                $dustNote = $this->koboToleranceNote($postDrainSnapshot['delta'], $tolerance);

                if ($didDrainWork) {
                    $summary = sprintf(
                        'Auto-aligned after draining %d sweep(s) and %d subsidy(ies). Delta: ₦%s -> ₦%s%s.',
                        $drained['sweeps_reconciled'],
                        $drained['subsidies_retried'],
                        $initialSnapshot['delta'],
                        $postDrainSnapshot['delta'],
                        $dustNote
                    );

                    $this->resolveOpenDiscrepancies($user->id, $summary);
                    $this->logAutoResolvedDiscrepancy(
                        user: $user,
                        virtualAccountNumber: (string)$virtualAccount->account_number,
                        discrepancyType: 'auto_healed_pending_settlement',
                        initialSnapshot: $initialSnapshot,
                        finalSnapshot: $postDrainSnapshot,
                        resolutionSummary: $summary,
                        extraContext: ['drained' => $drained]
                    );
                } else {
                    $this->resolveOpenDiscrepancies(
                        $user->id,
                        sprintf('Auto-resolved: balances aligned within ±₦%s tolerance (delta: ₦%s).', $tolerance, $postDrainSnapshot['delta'])
                    );
                }

                return array_merge($postDrainSnapshot, [
                    'status' => $didDrainWork ? 'healed' : 'aligned',
                    'drained' => $drained,
                ]);
            }

            // STEP 3: Replay missed deposits & record unlogged bank charges (initial lookback window)
            $fromDate = now()->subDays($lookbackDays)->format('Y-m-d');
            $toDate = now()->format('Y-m-d');

            $healedDeposits = $this->replayMissedDeposits(
                user: $user,
                providerAccountId: $providerAccountId,
                virtualAccountNumber: (string)$virtualAccount->account_number,
                fromDate: $fromDate,
                toDate: $toDate
            );

            $healedFees = $this->recordUnloggedBankCharges(
                user: $user,
                providerAccountId: $providerAccountId,
                fromDate: $fromDate,
                toDate: $toDate
            );

            $finalSnapshot = $this->fetchAlignmentSnapshot($user, $providerAccountId);
            if (!$finalSnapshot['success']) {
                return ['status' => 'provider_unreachable_post_heal', 'message' => $finalSnapshot['message']];
            }

            // STEP 3B: Expanded 90-day fallback if still outside tolerance
            $expandedLookbackRan = false;
            if (!$this->isAligned($finalSnapshot['delta'], $finalSnapshot['raw_delta'] ?? null) && $lookbackDays < 90) {
                $expandedFrom = now()->subDays(90)->format('Y-m-d');
                $effectiveDelta = $finalSnapshot['raw_delta'] ?? $finalSnapshot['delta'];

                if (bccomp($effectiveDelta, '0.0000', 4) > 0) {
                    $healedDeposits += $this->replayMissedDeposits(
                        user: $user,
                        providerAccountId: $providerAccountId,
                        virtualAccountNumber: (string)$virtualAccount->account_number,
                        fromDate: $expandedFrom,
                        toDate: $toDate
                    );
                    $expandedLookbackRan = true;
                } elseif (bccomp($effectiveDelta, '0.0000', 4) < 0) {
                    $healedFees += $this->recordUnloggedBankCharges(
                        user: $user,
                        providerAccountId: $providerAccountId,
                        fromDate: $expandedFrom,
                        toDate: $toDate
                    );
                    $expandedLookbackRan = true;
                }

                if ($expandedLookbackRan) {
                    $finalSnapshot = $this->fetchAlignmentSnapshot($user, $providerAccountId);
                    if (!$finalSnapshot['success']) {
                        return ['status' => 'provider_unreachable_post_heal', 'message' => $finalSnapshot['message']];
                    }
                }
            }

            // STEP 4: Aligned via verified provider history -> log resolved audit record for admin
            if ($this->isAligned($finalSnapshot['delta'], $finalSnapshot['raw_delta'] ?? null)) {
                $dustNote = $this->koboToleranceNote($finalSnapshot['delta'], $tolerance);
                $summary = sprintf(
                    'Auto-healed via SafeHaven history (sweeps: %d, subsidies: %d, deposits: %d, bank fees: %d). Delta: ₦%s -> ₦%s%s.',
                    $drained['sweeps_reconciled'],
                    $drained['subsidies_retried'],
                    $healedDeposits,
                    $healedFees,
                    $initialSnapshot['delta'],
                    $finalSnapshot['delta'],
                    $dustNote
                );

                $this->resolveOpenDiscrepancies($user->id, $summary);
                $this->logAutoResolvedDiscrepancy(
                    user: $user,
                    virtualAccountNumber: (string)$virtualAccount->account_number,
                    discrepancyType: 'auto_healed_statement_sync',
                    initialSnapshot: $initialSnapshot,
                    finalSnapshot: $finalSnapshot,
                    resolutionSummary: $summary,
                    extraContext: [
                        'drained' => $drained,
                        'healed_deposits' => $healedDeposits,
                        'healed_fees' => $healedFees,
                        'expanded_90d_lookback' => $expandedLookbackRan,
                    ]
                );

                ReconcileLogger::log('[WALLET-RECONCILE] User wallet healed and aligned.', [
                    'user_id' => $user->id,
                    'healed_deposits' => $healedDeposits,
                    'healed_fees' => $healedFees,
                    'snapshot' => $finalSnapshot,
                ]);

                return array_merge($finalSnapshot, [
                    'status' => 'healed',
                    'drained' => $drained,
                    'healed_deposits' => $healedDeposits,
                    'healed_fees' => $healedFees,
                ]);
            }

            // STEP 5: Bounded auto-settlement for small unexplained shortfalls (up to cap)
            $autoAdjustment = $this->attemptBoundedShortfallSettlement($user, $finalSnapshot, $tolerance);

            if ($autoAdjustment['settled']) {
                $verifiedSnapshot = $this->fetchAlignmentSnapshot($user, $providerAccountId);

                if ($verifiedSnapshot['success'] && $this->isAligned($verifiedSnapshot['delta'], $verifiedSnapshot['raw_delta'] ?? null)) {
                    $dustNote = $this->koboToleranceNote($verifiedSnapshot['delta'], $tolerance);
                    $summary = sprintf(
                        'Auto-settled shortfall of ₦%s via audited wallet debit (#TX-%d). App: ₦%s -> ₦%s | SafeHaven: ₦%s (Delta: ₦%s%s).',
                        $autoAdjustment['amount'],
                        $autoAdjustment['transaction_log_id'],
                        $finalSnapshot['local_balance'],
                        $verifiedSnapshot['local_balance'],
                        $verifiedSnapshot['provider_balance'],
                        $verifiedSnapshot['delta'],
                        $dustNote
                    );

                    $this->resolveOpenDiscrepancies($user->id, $summary);
                    $this->logAutoResolvedDiscrepancy(
                        user: $user,
                        virtualAccountNumber: (string)$virtualAccount->account_number,
                        discrepancyType: 'auto_settled_balance_shortfall',
                        initialSnapshot: $initialSnapshot,
                        finalSnapshot: $verifiedSnapshot,
                        resolutionSummary: $summary,
                        transactionLogId: $autoAdjustment['transaction_log_id'],
                        extraContext: [
                            'drained' => $drained,
                            'healed_deposits' => $healedDeposits,
                            'healed_fees' => $healedFees,
                            'expanded_90d_lookback' => $expandedLookbackRan,
                            'auto_adjustment' => $autoAdjustment,
                        ]
                    );

                    return array_merge($verifiedSnapshot, [
                        'status' => 'auto_settled',
                        'drained' => $drained,
                        'healed_deposits' => $healedDeposits,
                        'healed_fees' => $healedFees,
                        'auto_adjustment' => $autoAdjustment,
                    ]);
                }

                if ($verifiedSnapshot['success']) {
                    $finalSnapshot = $verifiedSnapshot;
                }
            }

            // STEP 6: Outside safe auto-settlement bounds -> escalate as OPEN for Admin review in Tab 2
            $isShortfall = bccomp($finalSnapshot['delta'], '0.00', 2) < 0;
            $type = $isShortfall ? 'unexplained_balance_shortfall' : 'unexplained_balance_surplus';
            $absDelta = ltrim($finalSnapshot['delta'], '-');

            FinancialDiscrepancy::updateOrCreate(
                [
                    'user_id' => $user->id,
                    'discrepancy_type' => $type,
                    'status' => 'open',
                ],
                [
                    'transaction_log_id' => $autoAdjustment['transaction_log_id'] ?? null,
                    'provider' => 'safehaven',
                    'virtual_account_number' => (string)$virtualAccount->account_number,
                    'sweep_reference' => 'WALLET_RECON_' . now()->format('Ymd'),
                    'local_wallet_balance' => $finalSnapshot['local_balance'],
                    'required_amount' => $absDelta,
                    'provider_reported_balance' => $finalSnapshot['provider_balance'],
                    'provider_error_message' => sprintf(
                        'Escalated %s of ₦%s (%s). App: ₦%s | Pending Sweeps: ₦%s | Pending Subsidies: ₦%s | Expected SafeHaven: ₦%s | Live SafeHaven: ₦%s.',
                        $isShortfall ? 'shortfall' : 'surplus',
                        $absDelta,
                        $autoAdjustment['reason'] ?? 'manual review required',
                        $finalSnapshot['local_balance'],
                        $finalSnapshot['pending_sweeps'],
                        $finalSnapshot['pending_subsidies'],
                        $finalSnapshot['expected_balance'],
                        $finalSnapshot['provider_balance']
                    ),
                    'context' => [
                        'stage' => 'wallet_reconciliation',
                        'auto_handled' => false,
                        'tolerance' => $tolerance,
                        'initial_snapshot' => $initialSnapshot,
                        'final_snapshot' => $finalSnapshot,
                        'drained' => $drained,
                        'healed_deposits' => $healedDeposits,
                        'healed_fees' => $healedFees,
                        'expanded_90d_lookback' => $expandedLookbackRan,
                        'auto_adjustment' => $autoAdjustment,
                    ],
                ]
            );

            ReconcileLogger::error('[WALLET-RECONCILE] Escalated unexplained balance variance.', [
                'user_id' => $user->id,
                'type' => $type,
                'healed_deposits' => $healedDeposits,
                'healed_fees' => $healedFees,
                'auto_adjustment' => $autoAdjustment,
                'snapshot' => $finalSnapshot,
            ]);

            return array_merge($finalSnapshot, [
                'status' => 'escalated',
                'discrepancy' => $type,
                'drained' => $drained,
                'healed_deposits' => $healedDeposits,
                'healed_fees' => $healedFees,
                'auto_adjustment' => $autoAdjustment,
            ]);
        } catch (Throwable $e) {
            ReconcileLogger::error('[WALLET-RECONCILE] Unexpected exception during reconciliation.', [
                'user_id' => $userId,
                'error' => $e->getMessage(),
            ]);

            return ['status' => 'error', 'message' => $e->getMessage()];
        } finally {
            $lock->release();
        }
    }

    /**
     * Computes live SafeHaven balance vs expected SafeHaven balance for a user.
     */
    public function fetchAlignmentSnapshot(User $user, string $providerAccountId): array
    {
        $details = $this->api->getAccountDetails($providerAccountId);
        if (!($details['success'] ?? false)) {
            return ['success' => false, 'message' => $details['error'] ?? 'Failed to fetch SafeHaven account details.'];
        }

        $rawBalance = $details['data']['data']['accountBalance'] ?? null;
        if (!is_numeric((string)$rawBalance)) {
            return ['success' => false, 'message' => 'SafeHaven returned non-numeric accountBalance.'];
        }

        $rawLocal = $user->wallet?->fresh()?->amount ?? 0;
        $providerBalance = $this->normalizeAmount($rawBalance);
        $localBalance = $this->normalizeAmount($rawLocal);
        $pendingSweeps = $this->sumPendingSweeps($user->id);
        $unresolvedDebits = $this->settlement->getUnresolvedCommittedDebitTotal($user->id);
        $pendingSubsidies = $this->sumPendingSubsidies($user->id);

        // Expected SafeHaven = Local Wallet + Pending Sweeps + Unresolved Committed Debits - Pending Subsidies
        $totalReserved = bcadd($pendingSweeps, $unresolvedDebits, 2);
        $expectedBalance = bcsub(bcadd($localBalance, $totalReserved, 2), $pendingSubsidies, 2);
        $delta = bcsub($providerBalance, $expectedBalance, 2);

        // Unrounded 4-decimal delta prevents fractional gaps like 12900.999 vs 12900.001
        // from rounding up into a false ₦1.00 discrepancy.
        $rawProvider4 = $this->normalizePreciseAmount($rawBalance, 4);
        $rawLocal4 = $this->normalizePreciseAmount($rawLocal, 4);
        $rawExpected4 = bcsub(bcadd($rawLocal4, $totalReserved, 4), $pendingSubsidies, 4);
        $rawDelta = bcsub($rawProvider4, $rawExpected4, 4);

        $tolerance = $this->alignmentTolerance();
        $aligned = $this->isAligned($delta, $rawDelta);

        return [
            'success' => true,
            'local_balance' => $localBalance,
            'pending_sweeps' => $pendingSweeps,
            'unresolved_debits' => $unresolvedDebits,
            'pending_subsidies' => $pendingSubsidies,
            'expected_balance' => $expectedBalance,
            'provider_balance' => $providerBalance,
            'delta' => $delta,
            'raw_delta' => $rawDelta,
            'tolerance' => $tolerance,
            'within_kobo_tolerance' => $aligned && bccomp($rawDelta, '0.0000', 4) !== 0,
        ];
    }

    /**
     * Automatically debits small unexplained shortfalls (above the ₦0.60 kobo tolerance,
     * up to the configured Naira cap) when no transactions are currently in-flight.
     * Creates a visible TransactionLog debit so the user has full receipt details.
     */
    private function attemptBoundedShortfallSettlement(User $user, array $snapshot, string $tolerance): array
    {
        $delta = $snapshot['delta'];
        $rawDelta = $snapshot['raw_delta'] ?? $delta;

        // Only applies to shortfalls exceeding tolerance. Never auto-credit unexplained surpluses.
        if ($this->isAligned($delta, $rawDelta) || bccomp($rawDelta, '0.0000', 4) >= 0) {
            return ['settled' => false, 'reason' => 'surplus_requires_admin_review'];
        }

        $enabled = filter_var(Settings::get('reconcile_auto_settle_shortfall', true), FILTER_VALIDATE_BOOLEAN);
        if (!$enabled) {
            return ['settled' => false, 'reason' => 'auto_settle_disabled'];
        }

        $shortfall = ltrim($delta, '-');
        $cap = $this->normalizeAmount(Settings::get('reconcile_auto_settle_cap', self::DEFAULT_AUTO_SETTLE_CAP));

        if (bccomp($shortfall, $cap, 2) > 0) {
            return [
                'settled' => false,
                'reason' => "shortfall_exceeds_auto_cap_₦{$cap}",
            ];
        }

        // Guard: never adjust while a user has an in-flight transaction that could still settle
        $hasInFlightTx = TransactionLog::where('user_id', $user->id)
            ->whereIn('status', ['pending', 'processing'])
            ->where('created_at', '>=', now()->subMinutes(15))
            ->exists();

        if ($hasInFlightTx) {
            return ['settled' => false, 'reason' => 'user_has_inflight_transaction'];
        }

        return DB::transaction(function () use ($user, $shortfall, $snapshot): array {
            $wallet = $user->wallet()->lockForUpdate()->first();
            if (!$wallet) {
                return ['settled' => false, 'reason' => 'wallet_missing'];
            }

            $before = $this->normalizeAmount($wallet->amount);
            if (bccomp($before, $shortfall, 2) < 0) {
                return ['settled' => false, 'reason' => 'local_balance_below_shortfall'];
            }

            $after = bcsub($before, $shortfall, 2);

            $affected = DB::table('wallets')
                ->where('id', $wallet->id)
                ->where('amount', '>=', $shortfall)
                ->update([
                    'amount' => $after,
                    'updated_at' => now(),
                ]);

            if ($affected === 0) {
                return ['settled' => false, 'reason' => 'atomic_wallet_update_failed'];
            }

            $ref = 'RECON-ADJ-' . $user->id . '-' . now()->format('YmdHis');

            $log = TransactionLog::create([
                'user_id' => $user->id,
                'wallet_id' => $wallet->id,
                'type' => 'debit',
                'amount' => $shortfall,
                'charges' => '0.00',
                'image' => SafeHavenOutboundSubsidizationService::getIconForServiceType('charges'),
                'category' => 'reconciliation_adjustment',
                'transaction_reference' => $ref,
                'service_type' => 'reconciliation_adjustment',
                'amount_before' => $before,
                'amount_after' => $after,
                'status' => 'successful',
                'provider' => 'safehaven',
                'channel' => 'safehaven',
                'fee_sweep_status' => 'skipped_no_fee',
                'currency' => 'NGN',
                'description' => 'Account Balance Reconciliation Adjustment',
                'payload' => [
                    'source' => 'auto_reconciliation_shortfall_settlement',
                    'shortfall_amount' => $shortfall,
                    'snapshot_before' => $snapshot,
                    'settled_at' => now()->toISOString(),
                ],
            ]);

            ReconcileLogger::log('[WALLET-RECONCILE] Auto-settled bounded shortfall.', [
                'user_id' => $user->id,
                'transaction_log_id' => $log->id,
                'reference' => $ref,
                'shortfall' => $shortfall,
                'before' => $before,
                'after' => $after,
            ]);

            return [
                'settled' => true,
                'amount' => $shortfall,
                'reference' => $ref,
                'transaction_log_id' => $log->id,
                'before' => $before,
                'after' => $after,
            ];
        });
    }

    /**
     * Writes an immutable `resolved` audit row into `financial_discrepancies` so admins can
     * inspect every automatically healed/settled event in Tab 2 ("Resolved" filter).
     */
    private function logAutoResolvedDiscrepancy(
        User   $user,
        string $virtualAccountNumber,
        string $discrepancyType,
        array  $initialSnapshot,
        array  $finalSnapshot,
        string $resolutionSummary,
        ?int   $transactionLogId = null,
        array  $extraContext = []
    ): void
    {
        FinancialDiscrepancy::create([
            'user_id' => $user->id,
            'transaction_log_id' => $transactionLogId,
            'provider' => 'safehaven',
            'discrepancy_type' => $discrepancyType,
            'virtual_account_number' => $virtualAccountNumber,
            'sweep_reference' => 'AUTO_RECON_' . now()->format('YmdHis'),
            'local_wallet_balance' => $initialSnapshot['local_balance'],
            'required_amount' => ltrim($initialSnapshot['delta'], '-'),
            'provider_reported_balance' => $initialSnapshot['provider_balance'],
            'status' => 'resolved',
            'provider_error_message' => sprintf(
                'Detected delta of ₦%s (App: ₦%s | Pending Sweeps: ₦%s | Pending Subsidies: ₦%s | Expected SafeHaven: ₦%s | Live SafeHaven: ₦%s).',
                $initialSnapshot['delta'],
                $initialSnapshot['local_balance'],
                $initialSnapshot['pending_sweeps'],
                $initialSnapshot['pending_subsidies'],
                $initialSnapshot['expected_balance'],
                $initialSnapshot['provider_balance']
            ),
            'context' => array_merge([
                'auto_handled' => true,
                'tolerance' => $this->alignmentTolerance(),
                'initial_snapshot' => $initialSnapshot,
                'final_snapshot' => $finalSnapshot,
            ], $extraContext),
            'resolved_at' => now(),
            'resolved_by' => null, // System auto-resolution
            'resolution_notes' => $resolutionSummary,
        ]);
    }

    private function drainPendingSweeps(int $userId): int
    {
        $completed = 0;

        // 1. Check SafeHaven status on needs_review / stuck processing rows
        $inFlight = TransactionLog::query()
            ->where('user_id', $userId)
            ->where('type', 'debit')
            ->whereIn('status', self::ELIGIBLE_TX_STATUSES)
            ->whereIn('category', SweepConstants::SERVICES)
            ->where(fn($q) => $q->whereNull('currency')->orWhere('currency', 'NGN'))
            ->whereIn('fee_sweep_status', ['needs_review', 'processing'])
            ->whereNotNull('fee_sweep_reference')
            ->where('updated_at', '<=', now()->subMinutes(2))
            ->get(['id', 'category']);

        foreach ($inFlight as $tx) {
            $serviceType = !empty($tx->category) ? (string)$tx->category : 'bill';
            $res = $this->settlement->reconcile((int)$tx->id, $serviceType);
            if (($res['success'] ?? false) || ($res['status'] ?? '') === 'completed') {
                $completed++;
            }
        }

        // 2. Durable outbox recovery: eligible debits stuck in 'pending' without a sweep reference
        //    (e.g. process crashed after DB::commit() before queue dispatch).
        $unlaunched = TransactionLog::query()
            ->where('user_id', $userId)
            ->where('type', 'debit')
            ->whereIn('status', self::ELIGIBLE_TX_STATUSES)
            ->whereIn('category', SweepConstants::SERVICES)
            ->where(fn($q) => $q->whereNull('currency')->orWhere('currency', 'NGN'))
            ->where('fee_sweep_status', 'pending')
            ->whereNull('fee_sweep_reference')
            ->where('updated_at', '<=', now()->subMinutes(2))
            ->get(['id', 'category', 'amount', 'charges']);

        foreach ($unlaunched as $tx) {
            $category = strtolower(trim((string)$tx->category));
            $serviceType = !empty($tx->category) ? (string)$tx->category : 'bill';
            $amount = $this->normalizeAmount($tx->amount ?? 0);
            $charges = $this->normalizeAmount($tx->charges ?? 0);
            $sweepTotal = in_array($category, SweepConstants::chargeOnlyCategories, true)
                ? $charges
                : bcadd($amount, $charges, 2);

            if (bccomp($sweepTotal, '0.00', 2) <= 0) {
                continue;
            }

            $res = $this->settlement->settle([
                'transaction_id' => (int)$tx->id,
                'service_type' => $serviceType,
                'source' => 'wallet_reconcile_outbox_recovery',
            ], $sweepTotal);

            if (($res['success'] ?? false) || ($res['status'] ?? '') === 'completed') {
                $completed++;
            }
        }

        // 3. Handle failed and historical failed_ngn_sweep rows safely:
        //    - If a provider reference/transfer marker exists, reconcile() first to verify SafeHaven outcome.
        //    - Otherwise retry via retryFailedSweep() which enforces RETRYABLE_FAILURE_CLASSES.
        $failed = TransactionLog::query()
            ->where('user_id', $userId)
            ->where('type', 'debit')
            ->whereIn('status', self::ELIGIBLE_TX_STATUSES)
            ->whereIn('category', SweepConstants::SERVICES)
            ->where(fn($q) => $q->whereNull('currency')->orWhere('currency', 'NGN'))
            ->whereIn('fee_sweep_status', SweepConstants::RETRYABLE_FAILED_SWEEP_STATUSES)
            ->get(['id', 'category', 'amount', 'charges', 'fee_sweep_reference', 'fee_sweep_meta']);

        foreach ($failed as $tx) {
            $category = strtolower(trim((string)$tx->category));
            $serviceType = !empty($tx->category) ? (string)$tx->category : 'bill';
            $meta = is_array($tx->fee_sweep_meta)
                ? $tx->fee_sweep_meta
                : (json_decode((string)$tx->fee_sweep_meta, true) ?? []);

            if (!empty($tx->fee_sweep_reference) || !empty($meta['transfer_started_at'])) {
                $res = $this->settlement->reconcile((int)$tx->id, $serviceType);
                if (($res['success'] ?? false) || ($res['status'] ?? '') === 'completed') {
                    $completed++;
                }
                continue;
            }

            $amount = $this->normalizeAmount($tx->amount ?? 0);
            $charges = $this->normalizeAmount($tx->charges ?? 0);
            $sweepTotal = in_array($category, SweepConstants::chargeOnlyCategories, true)
                ? $charges
                : bcadd($amount, $charges, 2);

            if (bccomp($sweepTotal, '0.00', 2) <= 0) {
                continue;
            }

            $res = $this->settlement->retryFailedSweep((int)$tx->id, $sweepTotal, $serviceType);
            if (($res['success'] ?? false) || ($res['status'] ?? '') === 'completed') {
                $completed++;
            }
        }

        return $completed;
    }

    private function drainFailedSubsidies(int $userId): int
    {
        $completed = 0;

        $pending = TransactionLog::query()
            ->where('user_id', $userId)
            ->whereIn('subsidy_status', ['failed', 'needs_review'])
            ->where('subsidy_amount', '>', 0)
            ->get();

        foreach ($pending as $tx) {
            $res = $this->subsidyService->retryFailedSubsidy($tx);
            if ($res['success'] ?? false) {
                $completed++;
            }
        }

        return $completed;
    }

    private function replayMissedDeposits(
        User   $user,
        string $providerAccountId,
        string $virtualAccountNumber,
        string $fromDate,
        string $toDate
    ): int
    {
        $healed = 0;
        $systemAccounts = $this->systemAccounts();
        $page = 0;

        do {
            $res = $this->api->getAccountTransfers($providerAccountId, $fromDate, $toDate, $page, 100);
            if (!($res['success'] ?? false)) {
                break;
            }

            $records = $res['data']['data'] ?? [];
            if (!is_array($records) || empty($records)) {
                break;
            }

            foreach ($records as $tx) {
                if (!is_array($tx)) {
                    continue;
                }

                $shId = (string)($tx['_id'] ?? '');
                $type = (string)($tx['type'] ?? '');
                $status = (string)($tx['status'] ?? '');
                $isReversed = filter_var($tx['isReversed'] ?? false, FILTER_VALIDATE_BOOLEAN);
                $creditAccount = (string)($tx['creditAccountNumber'] ?? '');
                $debitAccount = (string)($tx['debitAccountNumber'] ?? '');
                $ref = (string)(($tx['paymentReference'] ?? null) ?: ($tx['sessionId'] ?? null) ?: $shId);

                if (
                    $shId === '' ||
                    $type !== 'Inwards' ||
                    $status !== 'Completed' ||
                    $isReversed ||
                    $creditAccount !== $virtualAccountNumber
                ) {
                    continue;
                }

                // Skip internal platform credits (SUB-, SHDISB-, etc.) and already-settled internal P2P transfers
                if (
                    ($debitAccount !== '' && in_array($debitAccount, $systemAccounts, true)) ||
                    $this->hasSystemPrefix($ref)
                ) {
                    continue;
                }

                if (
                    str_starts_with($ref, 'P2P-') &&
                    TransactionLog::where('transaction_reference', $ref)
                        ->where('category', 'wallet_transfer_out')
                        ->whereIn('status', ['successful', 'success'])
                        ->exists()
                ) {
                    continue;
                }

                if (SafeHavenTransaction::where('safe_haven_transaction_id', $shId)->exists()) {
                    continue;
                }

                // Feed directly into SafeHavenWebhookController's durable inbox
                $outcome = $this->webhookController->ingestAndProcessReconciledEvent([
                    'type' => 'transfer',
                    'data' => $tx,
                ]);

                if (($outcome['status'] ?? '') === 'processed') {
                    $healed++;
                }
            }

            $pagination = $res['data']['pagination'] ?? [];
            $totalPages = (int)($pagination['pages'] ?? 1);
            $page++;
        } while ($page < $totalPages && $page < 5);

        if ($healed > 0 && $providerAccountId !== '') {
            Cache::forget("safehaven:account_snapshot:{$providerAccountId}");
        }

        return $healed;
    }

    private function recordUnloggedBankCharges(
        User   $user,
        string $providerAccountId,
        string $fromDate,
        string $toDate
    ): int
    {
        $logged = 0;
        $page = 0;

        do {
            $res = $this->api->getAccountStatement($providerAccountId, $fromDate, $toDate, $page, 100, 'Debit');
            if (!($res['success'] ?? false)) {
                break;
            }

            $entries = $res['data']['data'] ?? [];
            if (!is_array($entries) || empty($entries)) {
                break;
            }

            foreach ($entries as $entry) {
                if (!is_array($entry)) {
                    continue;
                }

                $entryId = trim((string)($entry['_id'] ?? ''));
                $rawRef = trim((string)($entry['paymentReference'] ?? $entry['sessionId'] ?? $entryId));
                $narration = trim((string)($entry['narration'] ?? $entry['description'] ?? ''));
                $creditAccount = trim((string)($entry['creditAccountNumber'] ?? ''));
                $amount = $this->normalizeAmount(abs((float)($entry['amount'] ?? 0)));

                if ($rawRef === '' || bccomp($amount, '0.00', 2) <= 0) {
                    continue;
                }

                // Never treat internal platform sweeps, fee absorptions, or system-account transfers as bank fees
                if (
                    $this->hasSystemPrefix($rawRef) ||
                    ($creditAccount !== '' && in_array($creditAccount, $this->systemAccounts(), true)) ||
                    $this->isInternalTransferNarration($narration)
                ) {
                    continue;
                }

                // Hard safety cap: legitimate bank fees (EMTL/stamp duty/VAT/SMS) never exceed MAX_SINGLE_BANK_FEE
                if (bccomp($amount, self::MAX_SINGLE_BANK_FEE, 2) > 0) {
                    continue;
                }

                if (!$this->isBankFeeNarration($narration)) {
                    continue;
                }

                $chargeRef = 'SH-FEE-' . ($entryId !== '' ? $entryId : $rawRef);
                $candidateRefs = [$chargeRef, $rawRef, $rawRef . '-STAMP_DUTY', $rawRef . '-VAT'];

                // SafeHaven statement narrations for NIP VAT / Stamp Duty embed our merchant reference
                // after '||' (e.g. "NIP VAT||BillVault-BKTRF-9470N2RU-SAHDAALIU"). Extract it so we
                // never double-debit a VAT or Stamp Duty row already logged by SafeHavenOutboundSubsidizationService.
                if (str_contains($narration, '||')) {
                    $parts = explode('||', $narration);
                    $embeddedRef = trim((string) end($parts));
                    if ($embeddedRef !== '') {
                        $candidateRefs[] = $embeddedRef;
                        $candidateRefs[] = $embeddedRef . '-VAT';
                        $candidateRefs[] = $embeddedRef . '-STAMP_DUTY';
                    }
                }

                $alreadyExists = TransactionLog::where('user_id', $user->id)
                    ->whereIn('transaction_reference', array_values(array_unique($candidateRefs)))
                    ->exists();

                if ($alreadyExists) {
                    continue;
                }

                if ($this->deductBankFeeIdempotently($user, $chargeRef, $amount, $narration, $entry)) {
                    $logged++;
                }
            }

            $pagination = $res['data']['pagination'] ?? [];
            $totalPages = (int)($pagination['pages'] ?? 1);
            $page++;
        } while ($page < $totalPages && $page < 5);

        return $logged;
    }

    private function deductBankFeeIdempotently(
        User   $user,
        string $chargeRef,
        string $amount,
        string $narration,
        array  $entry
    ): bool
    {
        return DB::transaction(function () use ($user, $chargeRef, $amount, $narration, $entry): bool {
            $wallet = $user->wallet()->lockForUpdate()->first();
            if (!$wallet) {
                return false;
            }

            if (TransactionLog::where('transaction_reference', $chargeRef)->exists()) {
                return false;
            }

            $before = $this->normalizeAmount($wallet->amount);
            if (bccomp($before, '0.00', 2) <= 0) {
                return false;
            }

            $deduction = bccomp($before, $amount, 2) < 0 ? $before : $amount;
            $after = bcsub($before, $deduction, 2);

            $updated = DB::table('wallets')
                ->where('id', $wallet->id)
                ->where('amount', '>=', $deduction)
                ->update([
                    'amount' => $after,
                    'updated_at' => now(),
                ]);

            if ($updated === 0) {
                return false;
            }

            $serviceType = str_contains(strtolower($narration), 'vat') ? 'vat' : 'stamp_duty';
            $entryDateRaw = $entry['createdAt'] ?? ($entry['approvedAt'] ?? null);
            $txTimestamp = $entryDateRaw ? \Carbon\Carbon::parse($entryDateRaw) : now();

            $createdLog = TransactionLog::create([
                'user_id' => $user->id,
                'wallet_id' => $wallet->id,
                'type' => 'debit',
                'amount' => $deduction,
                'charges' => '0.00',
                'image' => SafeHavenOutboundSubsidizationService::getIconForServiceType($serviceType),
                'category' => 'charges',
                'transaction_reference' => $chargeRef,
                'service_type' => $serviceType,
                'amount_before' => $before,
                'amount_after' => $after,
                'status' => 'successful',
                'provider' => 'safehaven',
                'channel' => 'safehaven',
                'fee_sweep_status' => 'skipped_no_fee',
                'currency' => 'NGN',
                'description' => $narration !== '' ? $narration : 'SafeHaven Bank Charge',
                'payload' => [
                    'source' => 'safehaven_statement_reconciler',
                    'original_fee' => $amount,
                    'shortfall' => bcsub($amount, $deduction, 2),
                    'statement_entry' => $entry,
                ],
            ]);

            if ($entryDateRaw) {
                DB::table('transaction_logs')->where('id', $createdLog->id)->update(['created_at' => $txTimestamp]);
            }

            return true;
        });
    }

    private function sumPendingSweeps(int $userId): string
    {
        $chargeOnlyList = SweepConstants::chargeOnlyCategories ?? ['external_bank_transfer'];
        $chargeOnlySql = "'" . implode("', '", $chargeOnlyList) . "'";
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
            ->where(fn($q) => $q->whereNull('currency')->orWhere('currency', 'NGN'))
            ->where(function ($q) {
                $q->whereIn('fee_sweep_status', SweepConstants::OUTSTANDING_SWEEP_STATUSES)
                    ->orWhere(function ($nullQ) {
                        $nullQ->whereNull('fee_sweep_status')
                            ->where('created_at', '>=', now()->subDays(14));
                    });
            })
            ->sum(DB::raw($amountExpression));

        return $this->normalizeAmount($sum);
    }

    private function sumPendingSubsidies(int $userId): string
    {
        $sum = TransactionLog::query()
            ->where('user_id', $userId)
            ->whereIn('subsidy_status', ['processing', 'failed', 'needs_review'])
            ->where('subsidy_amount', '>', 0)
            ->sum('subsidy_amount');

        return $this->normalizeAmount($sum);
    }

    private function resolveOpenDiscrepancies(int $userId, string $note): void
    {
        FinancialDiscrepancy::where('user_id', $userId)
            ->whereIn('discrepancy_type', [
                'insufficient_provider_liquidity',
                'unexplained_balance_shortfall',
                'unexplained_balance_surplus',
            ])
            ->where('status', 'open')
            ->update([
                'status' => 'resolved',
                'resolved_at' => now(),
                'resolution_notes' => $note,
            ]);
    }

    private function alignmentTolerance(): string
    {
        $raw = Settings::get('reconcile_tolerance_amount', self::DEFAULT_TOLERANCE);
        $normalized = $this->normalizeAmount($raw);

        return bccomp($normalized, '0.00', 2) < 0 ? self::DEFAULT_TOLERANCE : $normalized;
    }

    private function isAligned(string $delta, ?string $rawDelta = null): bool
    {
        $tolerance = $this->alignmentTolerance();
        $absValue = ltrim($rawDelta ?? $delta, '-');

        // Default tolerance (0.99) ignores any purely decimal gap strictly under ₦1.00
        if (bccomp($tolerance, self::DEFAULT_TOLERANCE, 2) === 0) {
            return bccomp($absValue, '1.0000', 4) < 0;
        }

        return bccomp($absValue, $tolerance, 4) <= 0;
    }

    private function normalizePreciseAmount(mixed $value, int $scale = 4): string
    {
        if ($value === null || $value === '' || !is_numeric((string)$value)) {
            return bcadd('0', '0', $scale);
        }

        return number_format((float)$value, $scale, '.', '');
    }

    private function koboToleranceNote(string $delta, string $tolerance): string
    {
        if (bccomp($delta, '0.00', 2) === 0) {
            return '';
        }

        return " (within ±₦{$tolerance} kobo tolerance)";
    }

    private function normalizeAmount(mixed $value): string
    {
        if ($value === null || $value === '' || !is_numeric((string)$value)) {
            return '0.00';
        }

        $trimmed = trim((string)$value);
        if (preg_match('/^-?\d+(?:\.\d{1,2})?$/', $trimmed)) {
            return bcadd($trimmed, '0', 2);
        }

        return number_format(round((float)$trimmed, 2), 2, '.', '');
    }

    public function isBankFeeNarration(string $narration): bool
    {
        if ($this->isInternalTransferNarration($narration)) {
            return false;
        }

        $lower = strtolower($narration);
        foreach (self::BANK_FEE_KEYWORDS as $keyword) {
            // Strict word-boundary match so 'vat' NEVER matches 'INNOVATIONS', 'PRIVATE', etc.
            $pattern = '/\b' . preg_quote($keyword, '/') . '\b/i';
            if (preg_match($pattern, $lower) === 1) {
                return true;
            }
        }
        return false;
    }

    private function isInternalTransferNarration(string $narration): bool
    {
        $lower = strtolower($narration);
        if (str_contains($lower, 'internal fund transfer') || str_contains($lower, 'revenue sweep') || str_contains($lower, 'deposit fee reversal')) {
            return true;
        }

        foreach (self::SYSTEM_REFERENCE_PREFIXES as $prefix) {
            if (str_contains($narration, $prefix)) {
                return true;
            }
        }

        return false;
    }

    private function hasSystemPrefix(string $reference): bool
    {
        foreach (self::SYSTEM_REFERENCE_PREFIXES as $prefix) {
            if (str_starts_with($reference, $prefix)) {
                return true;
            }
        }
        return false;
    }

    private function systemAccounts(): array
    {
        return array_values(array_filter(array_map('strval', [
            Settings::get('safehaven_revenue_account'),
            Settings::get('safehaven_sweep_account'),
            Settings::get('safehaven_fee_absorption_account'),
            config('services.safehaven_api.default_account'),
        ])));
    }

    private function resolveSafeHavenVirtualAccount(User $user): ?object
    {
        $relation = method_exists($user, 'provider_virtual_accounts')
            ? $user->provider_virtual_accounts()
            : $user->virtual_accounts();

        return $relation
            ->where('provider', 'safehaven')
            ->whereNotNull('account_number')
            ->first();
    }

    private function extractProviderAccountId(object $virtualAccount): string
    {
        $raw = $virtualAccount->raw_response ?? null;
        if (is_string($raw) && $raw !== '') {
            $raw = json_decode($raw, true);
            if (is_string($raw) && $raw !== '') {
                $raw = json_decode($raw, true);
            }
        }

        return is_array($raw) ? trim((string)($raw['_id'] ?? '')) : '';
    }


    /**
     * Manually force-syncs a user's local wallet to match their spendable SafeHaven balance
     * (Live SafeHaven - Pending Sweeps) with a full TransactionLog + FinancialDiscrepancy audit trail.
     */
    public function forceSyncLocalToSafeHaven(int $userId, string $reason, ?int $adminId = null): array
    {
        if (filter_var(Settings::get('should_sweep', false), FILTER_VALIDATE_BOOLEAN)) {
            return [
                'status'  => 'skipped_auto_sweep',
                'message' => 'Force sync is blocked while global auto-sweep (master pool) is enabled.',
            ];
        }

        $lock = Cache::lock("safehaven:reconcile_user:{$userId}", 60);
        if (!$lock->get()) {
            return ['status' => 'skipped_locked', 'message' => 'Reconciliation already running for this user.'];
        }

        try {
            $user = User::with('wallet')->find($userId);
            if (!$user || !$user->wallet) {
                return ['status' => 'error', 'message' => 'User or wallet not found.'];
            }

            $virtualAccount = $this->resolveSafeHavenVirtualAccount($user);
            if (!$virtualAccount) {
                return ['status' => 'error', 'message' => 'SafeHaven virtual account not found.'];
            }

            $providerAccountId = $this->extractProviderAccountId($virtualAccount);
            if ($providerAccountId === '' || preg_match('/^\d{10}$/', $providerAccountId)) {
                return ['status' => 'error', 'message' => 'Missing SafeHaven provider account _id.'];
            }

            // FAIL-CLOSED SAFETY GUARD 1: Never overwrite local balance while ANY unresolved
            // NGN sweepable debit exists (regardless of age) or any recent transaction is in-flight.
            $hasUnresolvedDebit = TransactionLog::where('user_id', $user->id)
                ->where('type', 'debit')
                ->whereIn('status', SweepConstants::UNRESOLVED_DEBIT_TX_STATUSES)
                ->where(fn ($q) => $q->whereNull('currency')->orWhere('currency', 'NGN'))
                ->where(function ($q) {
                    $q->whereIn('category', SweepConstants::SERVICES)
                        ->orWhere('created_at', '>=', now()->subMinutes(15));
                })
                ->exists();

            if ($hasUnresolvedDebit) {
                ReconcileLogger::warning('[FORCE-SYNC-BLOCKED] Refused force sync due to unresolved debit obligations.', [
                    'user_id' => $user->id,
                    'admin_id' => $adminId,
                    'reason' => $reason,
                ]);

                return [
                    'status'  => 'blocked_unresolved_obligations',
                    'message' => 'Force sync blocked: user has unresolved/pending debit transactions whose funds are committed. Reconcile those transactions first.',
                ];
            }

            // Drain any stuck sweeps & failed subsidies first so pending_sweeps is accurate
            $drained = [
                'sweeps_reconciled' => $this->drainPendingSweeps($user->id),
                'subsidies_retried' => $this->drainFailedSubsidies($user->id),
            ];

            // FAIL-CLOSED SAFETY GUARD 2: Block force sync if ANY unresolved NGN sweep obligation
            // (including historical failed_ngn_sweep or needs_review) still exists after draining.
            $hasUnresolvedSweeps = TransactionLog::where('user_id', $user->id)
                ->where('type', 'debit')
                ->whereIn('category', SweepConstants::SERVICES)
                ->where(fn ($q) => $q->whereNull('currency')->orWhere('currency', 'NGN'))
                ->whereIn('fee_sweep_status', SweepConstants::OUTSTANDING_SWEEP_STATUSES)
                ->exists();

            if ($hasUnresolvedSweeps) {
                ReconcileLogger::warning('[FORCE-SYNC-BLOCKED] Refused force sync due to unresolved revenue sweeps.', [
                    'user_id' => $user->id,
                    'admin_id' => $adminId,
                    'drained' => $drained,
                    'reason' => $reason,
                ]);

                return [
                    'status'  => 'blocked_unresolved_obligations',
                    'message' => 'Force sync blocked: user still has unresolved revenue sweep obligations. Resolve or reconcile all outstanding sweeps before syncing.',
                ];
            }

            $snapshot = $this->fetchAlignmentSnapshot($user, $providerAccountId);
            if (!$snapshot['success']) {
                return ['status' => 'error', 'message' => $snapshot['message']];
            }

            // Target local balance = Live SafeHaven - Pending Sweeps - Unresolved Debits (never gift unswept/committed cash)
            $totalReserved = bcadd(
                $snapshot['pending_sweeps'] ?? '0.00',
                $snapshot['unresolved_debits'] ?? '0.00',
                2
            );
            $targetLocal = bcsub($snapshot['provider_balance'], $totalReserved, 2);
            if (bccomp($targetLocal, '0.00', 2) < 0) {
                $targetLocal = '0.00';
            }

            $result = DB::transaction(function () use ($user, $targetLocal, $reason, $adminId, $snapshot, $drained): array {
                $wallet = $user->wallet()->lockForUpdate()->first();
                $before = $this->normalizeAmount($wallet->amount);
                $diff = bcsub($targetLocal, $before, 2);

                if (bccomp($diff, '0.00', 2) === 0) {
                    return ['changed' => false, 'before' => $before, 'after' => $before, 'diff' => '0.00'];
                }

                $isCredit = bccomp($diff, '0.00', 2) > 0;
                $absDiff = ltrim($diff, '-');
                $category = $isCredit ? 'deposit' : 'charges';
                $serviceType = $isCredit ? 'wallet_funding' : 'charges';
                $description = $isCredit ? 'Wallet Credit' : 'Bank & Service Charge';

                DB::table('wallets')
                    ->where('id', $wallet->id)
                    ->update([
                        'amount' => $targetLocal,
                        'updated_at' => now(),
                    ]);

                $ref = 'MANUAL-SYNC-' . $user->id . '-' . now()->format('YmdHis');

                $log = TransactionLog::create([
                    'user_id' => $user->id,
                    'wallet_id' => $wallet->id,
                    'type' => $isCredit ? 'credit' : 'debit',
                    'amount' => $absDiff,
                    'charges' => '0.00',
                    'image' => SafeHavenOutboundSubsidizationService::getIconForServiceType($serviceType),
                    'category' => $category,
                    'transaction_reference' => $ref,
                    'service_type' => $serviceType,
                    'amount_before' => $before,
                    'amount_after' => $targetLocal,
                    'status' => 'successful',
                    'provider' => 'safehaven',
                    'channel' => 'safehaven',
                    'fee_sweep_status' => 'skipped_no_fee',
                    'currency' => 'NGN',
                    'description' => $description,
                    'payload' => [
                        'source' => 'manual_admin_sync',
                        'admin_id' => $adminId,
                        'reason' => $reason,
                        'drained' => $drained,
                        'snapshot_before' => $snapshot,
                    ],
                ]);

                return [
                    'changed' => true,
                    'type' => $isCredit ? 'credit' : 'debit',
                    'amount' => $absDiff,
                    'before' => $before,
                    'after' => $targetLocal,
                    'reference' => $ref,
                    'transaction_log_id' => $log->id,
                ];
            });

            if ($result['changed']) {
                $summary = sprintf(
                    'Manual sync to SafeHaven (%s ₦%s, #TX-%d). App: ₦%s -> ₦%s | SafeHaven: ₦%s. Reason: %s',
                    $result['type'],
                    $result['amount'],
                    $result['transaction_log_id'],
                    $result['before'],
                    $result['after'],
                    $snapshot['provider_balance'],
                    $reason
                );

                $this->resolveOpenDiscrepancies($user->id, $summary);

                FinancialDiscrepancy::create([
                    'user_id' => $user->id,
                    'transaction_log_id' => $result['transaction_log_id'],
                    'provider' => 'safehaven',
                    'discrepancy_type' => 'manual_balance_sync',
                    'virtual_account_number' => (string)$virtualAccount->account_number,
                    'sweep_reference' => $result['reference'],
                    'local_wallet_balance' => $result['before'],
                    'required_amount' => $result['amount'],
                    'provider_reported_balance' => $snapshot['provider_balance'],
                    'status' => 'resolved',
                    'provider_error_message' => "Manual admin sync requested: {$reason}",
                    'context' => ['manual_sync' => $result, 'drained' => $drained, 'snapshot_before' => $snapshot],
                    'resolved_at' => now(),
                    'resolved_by' => $adminId,
                    'resolution_notes' => $summary,
                ]);
            }

            if ($providerAccountId !== '') {
                Cache::forget("safehaven:account_snapshot:{$providerAccountId}");
            }

            return array_merge([
                'status'           => $result['changed'] ? 'synced' : 'already_aligned',
                'provider_balance' => $snapshot['provider_balance'],
                'pending_sweeps'   => $snapshot['pending_sweeps'],
                'drained'          => $drained,
            ], $result);
        } finally {
            $lock->release();
        }
    }

}
