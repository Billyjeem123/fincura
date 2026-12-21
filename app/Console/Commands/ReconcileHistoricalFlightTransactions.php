<?php

namespace App\Console\Commands;

use App\Helpers\ReconcileLogger;
use App\Models\FlightBooking;
use App\Models\FlightTransaction;
use App\Models\Settings;
use App\Models\TransactionLog;
use App\Models\User;
use App\Services\SafeHavenSettlementService;
use App\Services\SafeHavenWalletReconciliationService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Controlled, auditable historical reconciliation command for flight transactions
 * (e.g. TX #15035, #15036, #15038).
 *
 * Guarantees:
 * - Dry-run by default; requires explicit --execute flag to mutate state.
 * - Requires explicit --tx=<ids> selection and --evidence-ref=<ref> (verified provider proof).
 * - Never blindly resets failed_ngn_sweep to pending: if a fee_sweep_reference exists,
 *   queries SafeHaven status via SafeHavenSettlementService::reconcile() first.
 * - Captures before-and-after local balance, SafeHaven balance, pending_sweeps, and
 *   unresolved_debits without assuming the final delta must be zero.
 * - Idempotent and concurrency-protected via Cache::lock + DB row locking.
 */
class ReconcileHistoricalFlightTransactions extends Command
{
    protected $signature = 'flights:reconcile-historical
                            {--tx= : Comma-separated TransactionLog IDs (e.g. 15035,15036,15038)}
                            {--evidence-ref= : Verified Wakanow portal/payment reconciliation reference (required for --execute)}
                            {--ticketing-map= : Optional per-tx ticketing status map (e.g. 15035:issued,15036:manual_ticketing_required)}
                            {--execute : Actually apply state transitions and dispatch SafeHaven settlements (default is read-only dry-run)}';

    protected $description = 'Dry-run or execute controlled, auditable reconciliation for historical flight transactions';

    public function handle(
        SafeHavenSettlementService $settlementService,
        SafeHavenWalletReconciliationService $reconciler
    ): int {
        $isExecute = (bool) $this->option('execute');
        $rawIds = trim((string) $this->option('tx'));
        $evidenceRef = trim((string) $this->option('evidence-ref'));

        if ($rawIds === '') {
            $this->error('REFUSED: --tx=<id1,id2,...> is required. Refusing to scan all transactions blindly.');
            return self::FAILURE;
        }

        $txIds = array_values(array_unique(array_filter(
            array_map('intval', explode(',', $rawIds)),
            fn (int $id) => $id > 0
        )));

        if (empty($txIds)) {
            $this->error('REFUSED: No valid positive integer transaction IDs supplied.');
            return self::FAILURE;
        }

        if ($isExecute && $evidenceRef === '') {
            $this->error('REFUSED: --evidence-ref=<verified_wakanow_reference> is mandatory when using --execute.');
            return self::FAILURE;
        }

        $ticketingMap = $this->parseTicketingMap((string) $this->option('ticketing-map'));

        $this->info(($isExecute ? '[EXECUTE MODE]' : '[DRY-RUN MODE]') . ' Evaluating TX IDs: ' . implode(', ', $txIds));

        $lock = Cache::lock('flights:reconcile-historical:' . implode('-', $txIds), 120);
        if (!$lock->get()) {
            $this->error('REFUSED: Another reconciliation process is already running for these transactions.');
            return self::FAILURE;
        }

        $auditReport = [
            'mode'         => $isExecute ? 'execute' : 'dry_run',
            'evidence_ref' => $evidenceRef !== '' ? $evidenceRef : null,
            'executed_at'  => now()->toISOString(),
            'transactions' => [],
        ];

        try {
            $shouldAutoSweep = filter_var(Settings::get('should_sweep', false), FILTER_VALIDATE_BOOLEAN);
            $preferredProvider = strtolower(trim((string) Settings::get('preferred_provider', '')));

            foreach ($txIds as $txId) {
                $tx = TransactionLog::find($txId);
                if (!$tx) {
                    $this->warn("TX #{$txId}: REFUSED — TransactionLog not found.");
                    $auditReport['transactions'][$txId] = ['action' => 'refused', 'reason' => 'not_found'];
                    continue;
                }

                if ($tx->category !== 'flight_payment' && $tx->service_type !== 'flight_payment') {
                    $this->warn("TX #{$txId}: REFUSED — Not a flight_payment transaction (category='{$tx->category}').");
                    $auditReport['transactions'][$txId] = ['action' => 'refused', 'reason' => 'wrong_category'];
                    continue;
                }

                if ($tx->type !== 'debit') {
                    $this->warn("TX #{$txId}: REFUSED — Not a debit transaction.");
                    $auditReport['transactions'][$txId] = ['action' => 'refused', 'reason' => 'not_debit'];
                    continue;
                }

                $user = User::with('wallet')->find($tx->user_id);
                if (!$user || !$user->wallet) {
                    $this->warn("TX #{$txId}: REFUSED — User or wallet missing.");
                    $auditReport['transactions'][$txId] = ['action' => 'refused', 'reason' => 'user_or_wallet_missing'];
                    continue;
                }

                $sweepTotal = bcadd(
                    bcadd((string) ($tx->amount ?? '0'), '0', 2),
                    bcadd((string) ($tx->charges ?? '0'), '0', 2),
                    2
                );

                $beforeSnapshot = $this->captureSafeSnapshot($user, $settlementService, $reconciler);
                $meta = is_array($tx->fee_sweep_meta)
                    ? $tx->fee_sweep_meta
                    : (json_decode((string) $tx->fee_sweep_meta, true) ?? []);

                $hasExistingSweepRef = !empty($tx->fee_sweep_reference) || !empty($meta['transfer_started_at']);

                $entry = [
                    'transaction_id'        => $tx->id,
                    'user_id'               => $tx->user_id,
                    'reference'             => $tx->transaction_reference,
                    'sweep_amount'          => $sweepTotal,
                    'status_before'         => $tx->status,
                    'fee_sweep_before'      => $tx->fee_sweep_status,
                    'has_existing_sweep_ref'=> $hasExistingSweepRef,
                    'snapshot_before'       => $beforeSnapshot,
                ];

                // Already settled? Idempotent no-op.
                if ($tx->fee_sweep_status === 'completed') {
                    $this->line("TX #{$txId}: ALREADY COMPLETED (idempotent skip).");
                    $entry['action'] = 'skipped_already_completed';
                    $auditReport['transactions'][$txId] = $entry;
                    continue;
                }

                // Already refunded? Refuse!
                if (in_array($tx->fee_sweep_status, ['skipped_refunded'], true) || in_array($tx->status, ['reverted', 'refunded'], true)) {
                    $this->warn("TX #{$txId}: REFUSED — Transaction is already marked refunded/reverted.");
                    $entry['action'] = 'refused_already_refunded';
                    $auditReport['transactions'][$txId] = $entry;
                    continue;
                }

                if (!$isExecute) {
                    $plannedStep = $hasExistingSweepRef
                        ? 'verify_existing_safehaven_reference_via_reconcile'
                        : 'transition_to_successful_and_execute_safehaven_settle';
                    $this->line(sprintf(
                        '[DRY-RUN] TX #%d (ref=%s, user=%d, amount=NGN %s): status=%s, sweep=%s -> planned=%s',
                        $tx->id,
                        $tx->transaction_reference,
                        $tx->user_id,
                        $sweepTotal,
                        $tx->status,
                        $tx->fee_sweep_status ?? 'null',
                        $plannedStep
                    ));
                    $entry['action'] = 'dry_run_planned';
                    $entry['planned_step'] = $plannedStep;
                    $auditReport['transactions'][$txId] = $entry;
                    continue;
                }

                // EXECUTE MODE:
                // 1. If an existing provider sweep reference exists, NEVER reset blindly — verify SafeHaven first!
                if ($hasExistingSweepRef) {
                    $verifyResult = $settlementService->reconcile($tx->id, 'flight');
                    $entry['verify_existing_sweep'] = [
                        'status'    => $verifyResult['status'] ?? 'unknown',
                        'reference' => $verifyResult['reference'] ?? $tx->fee_sweep_reference,
                    ];

                    if (($verifyResult['success'] ?? false) || ($verifyResult['status'] ?? '') === 'completed') {
                        $entry['action'] = 'reconciled_existing_transfer_completed';
                        $entry['snapshot_after'] = $this->captureSafeSnapshot($user, $settlementService, $reconciler);
                        $auditReport['transactions'][$txId] = $entry;
                        $this->info("TX #{$txId}: Verified existing SafeHaven transfer already COMPLETED.");
                        continue;
                    }
                }

                // 2. Atomically transition eligible historical transaction to 'successful' + link booking state
                $ticketingOverride = $ticketingMap[$tx->id] ?? null;

                DB::transaction(function () use ($tx, $evidenceRef, $ticketingOverride): void {
                    /** @var TransactionLog $lockedTx */
                    $lockedTx = TransactionLog::whereKey($tx->id)->lockForUpdate()->firstOrFail();
                    $lockedMeta = is_array($lockedTx->fee_sweep_meta)
                        ? $lockedTx->fee_sweep_meta
                        : (json_decode((string) $lockedTx->fee_sweep_meta, true) ?? []);

                    $updateData = [
                        'status'         => 'successful',
                        'fee_sweep_meta' => array_merge($lockedMeta, [
                            'historical_reconciliation_evidence' => $evidenceRef,
                            'historical_reconciled_at'           => now()->toISOString(),
                        ]),
                    ];

                    // Only reset failed_ngn_sweep -> pending when NO provider transfer was ever started
                    if (
                        $lockedTx->fee_sweep_status === 'failed_ngn_sweep'
                        && empty($lockedTx->fee_sweep_reference)
                        && empty($lockedMeta['transfer_started_at'])
                    ) {
                        $updateData['fee_sweep_status'] = 'pending';
                        $updateData['fee_sweep_error'] = null;
                    }

                    $lockedTx->update($updateData);

                    $payload = is_array($lockedTx->payload)
                        ? $lockedTx->payload
                        : (json_decode((string) $lockedTx->payload, true) ?? []);
                    $providerBookingRef = trim((string) ($payload['transaction_reference'] ?? $lockedTx->transaction_reference));

                    $booking = FlightBooking::where('provider_booking_id', $providerBookingRef)
                        ->orWhere('provider_booking_id', $lockedTx->transaction_reference)
                        ->lockForUpdate()
                        ->first();

                    if ($booking) {
                        $bookingUpdate = [
                            'transaction_log_id'          => $lockedTx->id,
                            'provider_payment_status'     => FlightBooking::PAYMENT_PAID,
                            'provider_paid_at'            => $booking->provider_paid_at ?? $lockedTx->created_at,
                            'provider_verification_notes' => "Historical reconciliation verified ({$evidenceRef})",
                        ];

                        if ($ticketingOverride === 'issued') {
                            $bookingUpdate['status'] = FlightBooking::STATUS_CONFIRMED;
                            $bookingUpdate['ticketing_status'] = FlightBooking::TICKETING_ISSUED;
                            $bookingUpdate['ticketed_at'] = $booking->ticketed_at ?? now();
                        } elseif ($ticketingOverride === 'manual_ticketing_required') {
                            $bookingUpdate['status'] = FlightBooking::STATUS_PAID_TICKETING_PENDING;
                            $bookingUpdate['ticketing_status'] = FlightBooking::TICKETING_MANUAL_REQUIRED;
                        }

                        $booking->update($bookingUpdate);
                    }

                    FlightTransaction::whereIn('reference', array_values(array_unique([$providerBookingRef, $lockedTx->transaction_reference])))
                        ->where('status', 'pending')
                        ->update([
                            'status' => $ticketingOverride === 'manual_ticketing_required'
                                ? FlightBooking::STATUS_PAID_TICKETING_PENDING
                                : 'confirmed',
                        ]);
                });

                // 3. Execute SafeHaven settlement via central engine (respecting should_sweep & preferred_provider)
                $freshTx = $tx->fresh();
                if ($shouldAutoSweep || $preferredProvider !== 'safehaven') {
                    $settlementResult = [
                        'success' => true,
                        'status'  => $shouldAutoSweep ? 'skipped_auto_sweep' : 'skipped_provider',
                    ];
                } else {
                    $settlementResult = $settlementService->settle([
                        'transaction_id'   => $freshTx->id,
                        'service_type'     => 'flight',
                        'source'           => 'historical_flight_reconciliation',
                        'reference_prefix' => 'FLSWEEP',
                        'narration'        => "Flight Revenue Sweep - TX #{$freshTx->id}",
                    ], $sweepTotal);
                }

                $entry['action'] = 'executed';
                $entry['status_after'] = $freshTx->fresh()->status;
                $entry['fee_sweep_after'] = $freshTx->fresh()->fee_sweep_status;
                $entry['settlement_result'] = [
                    'success'   => (bool) ($settlementResult['success'] ?? false),
                    'status'    => $settlementResult['status'] ?? 'unknown',
                    'reference' => $settlementResult['reference'] ?? null,
                ];
                $entry['snapshot_after'] = $this->captureSafeSnapshot($user, $settlementService, $reconciler);

                $auditReport['transactions'][$txId] = $entry;
                $this->info("TX #{$txId}: Executed. Settlement status=" . ($entry['settlement_result']['status']) . '.');
            }

            ReconcileLogger::log('[FLIGHT-HISTORICAL-RECONCILE] Completed run.', $auditReport);

            return self::SUCCESS;
        } finally {
            $lock->release();
        }
    }

    private function captureSafeSnapshot(
        User $user,
        SafeHavenSettlementService $settlementService,
        SafeHavenWalletReconciliationService $reconciler
    ): array {
        $localBalance = number_format(round((float) ($user->wallet?->fresh()?->amount ?? 0), 2), 2, '.', '');
        $pendingSweeps = $settlementService->getPendingUnsweptTotal((int) $user->id);
        $unresolvedDebits = $settlementService->getUnresolvedCommittedDebitTotal((int) $user->id);

        $snapshot = [
            'local_balance'     => $localBalance,
            'pending_sweeps'    => $pendingSweeps,
            'unresolved_debits' => $unresolvedDebits,
            'provider_balance'  => null,
            'delta'             => null,
        ];

        $va = $user->provider_virtual_accounts()
            ->where('provider', 'safehaven')
            ->whereNotNull('account_number')
            ->first();

        if ($va) {
            $raw = is_string($va->raw_response) ? json_decode($va->raw_response, true) : $va->raw_response;
            $providerAccountId = is_array($raw) ? trim((string) ($raw['_id'] ?? '')) : '';
            if ($providerAccountId !== '') {
                $live = $reconciler->fetchAlignmentSnapshot($user, $providerAccountId);
                if ($live['success'] ?? false) {
                    $snapshot['provider_balance'] = $live['provider_balance'];
                    $snapshot['delta'] = $live['delta'];
                }
            }
        }

        return $snapshot;
    }

    private function parseTicketingMap(string $raw): array
    {
        $map = [];
        if (trim($raw) === '') {
            return $map;
        }
        foreach (explode(',', $raw) as $pair) {
            $parts = explode(':', trim($pair), 2);
            if (count($parts) === 2 && is_numeric($parts[0])) {
                $map[(int) $parts[0]] = trim($parts[1]);
            }
        }
        return $map;
    }
}
