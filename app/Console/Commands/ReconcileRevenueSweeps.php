<?php

namespace App\Console\Commands;

use App\Helpers\ReconcileLogger;
use App\Models\Settings;
use App\Models\TransactionLog;
use App\Services\SafeHavenSettlementService;
use App\Services\SweepConstants;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;

class ReconcileRevenueSweeps extends Command
{
    protected $signature = 'sweeps:reconcile-revenue
                            {--max-attempts=10 : Max reconciliation attempts before alerting}
                            {--stuck-minutes=2 : Threshold to consider an in-flight sweep stuck}
                            {--batch=100 : Max records per run}
                            {--hours=24 : Lookback window in hours}';

    protected $description = 'Safely reconcile and retry stuck or pending revenue sweeps using exponential backoff';

    protected SafeHavenSettlementService $settlementService;

    public function __construct(SafeHavenSettlementService $settlementService)
    {
        parent::__construct();
        $this->settlementService = $settlementService;
    }

    public function handle(): int
    {
        if (filter_var(Settings::get('should_sweep', false), FILTER_VALIDATE_BOOLEAN)) {
            $this->info('Auto-sweep is enabled. Skipping manual revenue sweep reconciliation.');
            return self::SUCCESS;
        }

        $max   = (int) $this->option('max-attempts');
        $stuck = (int) $this->option('stuck-minutes');
        $batch = (int) $this->option('batch');
        $hours = (int) $this->option('hours');

        ReconcileLogger::log("[SWEEP-RECONCILE-JOB] Starting revenue sweep reconciliation run.", [
            'max_attempts'  => $max,
            'stuck_minutes' => $stuck,
            'batch_limit'   => $batch,
            'hours_window'  => $hours,
        ]);

        $sweepableServices  = SweepConstants::SERVICES;

        // Step 1: Query candidates (NGN SafeHaven sweeps only)
        // Includes:
        //  - Ambiguous transfers (needs_review / stuck processing) with a provider reference -> reconcile()
        //  - Durable outbox obligations (eligible pending without reference) -> settle()
        //  - Confirmed/legacy failed sweeps (failed / failed_ngn_sweep) -> reconcile() if ref exists, else retryFailedSweep()
        ReconcileLogger::log("[SWEEP-RECONCILE-JOB] Step 1: Querying eligible candidate transactions.");

        $query = TransactionLog::query()
            ->where('type', 'debit')
            ->whereIn('status', ['successful', 'success', 'completed', 'delivered'])
            ->whereIn('category', $sweepableServices)
            ->where(fn ($q) => $q->whereNull('currency')->orWhere('currency', 'NGN'))
            ->where(function ($q) use ($stuck) {
                $q->where(function ($ambig) use ($stuck) {
                    $ambig->whereNotNull('fee_sweep_reference')
                        ->where(function ($inner) use ($stuck) {
                            $inner->where('fee_sweep_status', 'needs_review')
                                ->orWhere(fn ($sub) => $sub->whereIn('fee_sweep_status', ['processing', 'pending'])
                                    ->where('updated_at', '<', now()->subMinutes($stuck)));
                        });
                })->orWhere(function ($outbox) use ($stuck) {
                    $outbox->whereNull('fee_sweep_reference')
                        ->where('fee_sweep_status', 'pending')
                        ->where('updated_at', '<', now()->subMinutes($stuck));
                })->orWhere(function ($failed) use ($stuck) {
                    $failed->whereIn('fee_sweep_status', SweepConstants::RETRYABLE_FAILED_SWEEP_STATUSES)
                        ->where('updated_at', '<', now()->subMinutes($stuck));
                });
            });

        if ($hours > 0) {
            $query->where('created_at', '>=', now()->subHours($hours));
        }

        $candidates = $query
            ->orderBy('id')
            ->limit($batch)
            ->get();

        if ($candidates->isEmpty()) {
            ReconcileLogger::log("[SWEEP-RECONCILE-JOB] No eligible revenue sweeps found for reconciliation.");
            $this->info('No eligible revenue sweeps found for reconciliation.');
            return self::SUCCESS;
        }

        ReconcileLogger::log("[SWEEP-RECONCILE-JOB] Step 2: Found candidate count: " . $candidates->count());

        $reconciled = 0;

        // Step 2: Loop candidates and evaluate backoff / max attempts
        foreach ($candidates as $row) {
            $meta = is_array($row->fee_sweep_meta) ? $row->fee_sweep_meta : (json_decode((string) $row->fee_sweep_meta, true) ?? []);
            $attempts = (int) ($row->fee_sweep_attempts ?? 0);
            $lastAttemptAt = $meta['last_reconciled_at'] ?? $row->updated_at?->toISOString();

            ReconcileLogger::log("[SWEEP-RECONCILE-LOOP] Inspecting TX #{$row->id}", [
                'current_status'   => $row->fee_sweep_status,
                'attempts'         => $attempts,
                'payment_ref'      => $row->fee_sweep_reference,
                'last_reconciled'  => $lastAttemptAt,
            ]);

            // Exponential backoff check if it has failed/needs_review multiple times
            if ($row->fee_sweep_status === 'needs_review' && $lastAttemptAt && $attempts > 0) {
                $waitMinutes = min(60, 2 ** min($attempts, 6)); // Caps backoff at 60 minutes
                $nextAllowedTime = Carbon::parse($lastAttemptAt)->addMinutes($waitMinutes);

                if (now()->lt($nextAllowedTime)) {
                    ReconcileLogger::log("[SWEEP-RECONCILE-LOOP] Skipping TX #{$row->id}: Backoff active until {$nextAllowedTime}.");
                    continue;
                }
            }

            if ($attempts >= $max) {
                ReconcileLogger::log("[SWEEP-RECONCILE-LOOP] Skipping TX #{$row->id}: Max attempts ({$max}) reached. Handled by alertHumans.");
                continue;
            }

            try {
                // Persist incremented attempt count on both the column (for backoff & alertHumans) and JSON meta
                $nextAttempt = $attempts + 1;
                $meta['fee_sweep_attempts'] = $nextAttempt;
                $meta['last_reconciled_at'] = now()->toISOString();
                $row->update([
                    'fee_sweep_attempts' => $nextAttempt,
                    'fee_sweep_meta'     => $meta,
                ]);

                $serviceType = !empty($row->category) ? (string) $row->category : 'bill';
                $category = strtolower(trim((string) $row->category));
                $amountStr = number_format(round((float) ($row->amount ?? 0), 2), 2, '.', '');
                $chargesStr = number_format(round((float) ($row->charges ?? 0), 2), 2, '.', '');
                $sweepTotal = in_array($category, SweepConstants::chargeOnlyCategories, true)
                    ? $chargesStr
                    : bcadd($amountStr, $chargesStr, 2);

                ReconcileLogger::log("[SWEEP-RECONCILE-LOOP] Dispatching reconciliation service for TX #{$row->id} (Attempt #{$nextAttempt}).");

                if (!empty($row->fee_sweep_reference) || !empty($meta['transfer_started_at'])) {
                    // Always verify provider outcome before retrying any transfer that may have been dispatched
                    $res = $this->settlementService->reconcile((int) $row->id, $serviceType);
                } elseif (in_array($row->fee_sweep_status, SweepConstants::RETRYABLE_FAILED_SWEEP_STATUSES, true)) {
                    $res = $this->settlementService->retryFailedSweep((int) $row->id, $sweepTotal, $serviceType);
                } else {
                    // Durable outbox recovery: eligible transaction committed as 'pending' without dispatch
                    $res = $this->settlementService->settle([
                        'transaction_id' => (int) $row->id,
                        'service_type'   => $serviceType,
                        'source'         => 'reconcile_revenue_sweeps_outbox',
                    ], $sweepTotal);
                }

                if (($res['success'] ?? false) || ($res['status'] ?? '') === 'completed') {
                    $reconciled++;
                    ReconcileLogger::log("[SWEEP-RECONCILE-SUCCESS] Sweep TX #{$row->id} successfully reconciled and completed.", $res);
                    $this->line("<info>[SUCCESS]</info> Sweep TX #{$row->id} successfully reconciled and completed.");
                } else {
                    ReconcileLogger::log("[SWEEP-RECONCILE-PENDING] Sweep TX #{$row->id} remains open.", $res);
                    $this->line("<comment>[PENDING]</comment> Sweep TX #{$row->id} still open: " . ($res['message'] ?? 'Unknown'));
                }
            } catch (\Throwable $e) {
                ReconcileLogger::error("Reconciler failed checking sweep TX #{$row->id}: " . $e->getMessage(), [
                    'exception' => $e,
                ]);
            }
        }

        // Step 3: Run human alerting for maxed out stuck records
        ReconcileLogger::log("[SWEEP-RECONCILE-JOB] Step 3: Running alert evaluations for maxed-out rows.");
        $alerted = $this->alertHumans($max);

        ReconcileLogger::log("[SWEEP-RECONCILE-JOB] Reconciliation run finished.", [
            'reconciled_count' => $reconciled,
            'alerted_count'    => $alerted,
        ]);

        $this->info("Reconciled {$reconciled} sweep(s); raised {$alerted} admin alert(s).");

        return self::SUCCESS;
    }

    private function alertHumans(int $max): int
    {
        ReconcileLogger::log("[SWEEP-ALERT] Scanning for transactions exceeding max attempt threshold ({$max}).");

        $stuckRows = TransactionLog::query()
            ->where('type', 'debit')
            ->where(function ($q) use ($max) {
                $q->where(function ($needsReview) use ($max) {
                    $needsReview->where('fee_sweep_status', 'needs_review')
                        ->where('fee_sweep_attempts', '>=', $max);
                })->orWhere(function ($exhausted) {
                    $exhausted->where('fee_sweep_status', 'failed_ngn_sweep');
                });
            })
            ->orderBy('id')
            ->get()
            ->filter(function ($row) {
                $meta = is_array($row->fee_sweep_meta)
                    ? $row->fee_sweep_meta
                    : (json_decode((string) $row->fee_sweep_meta, true) ?? []);

                return empty($meta['alerted_at']);
            });

        if ($stuckRows->isEmpty()) {
            ReconcileLogger::log("[SWEEP-ALERT] No unalerted stuck transactions found.");
            return 0;
        }

        ReconcileLogger::log("[SWEEP-ALERT] Found " . $stuckRows->count() . " stuck transaction(s) requiring human review.");

        $lines = [];
        foreach ($stuckRows as $row) {
            $line = "[TX #{$row->id}] Ref: {$row->fee_sweep_reference} (attempts: {$row->fee_sweep_attempts}) - Error: {$row->fee_sweep_error}";
            ReconcileLogger::error("REVENUE SWEEP NEEDS ATTENTION: {$line}");
            $lines[] = $line;
        }

        if ($to = Settings::get('admin_alert_email')) {
            try {
                ReconcileLogger::log("[SWEEP-ALERT] Dispatching alert email to: {$to}");
                Mail::raw(
                    "These revenue sweeps exceeded max retry thresholds and need human review:\n\n" . implode("\n", $lines),
                    fn ($m) => $m->to($to)->subject('[ACTION REQUIRED] Revenue sweep reconciliation failure')
                );
            } catch (\Throwable $e) {
                ReconcileLogger::error('Could not send sweep reconciliation alert email: ' . $e->getMessage());
            }
        }

        // Stamp 'alerted_at' inside JSON meta to prevent spamming
        foreach ($stuckRows as $row) {
            $meta = is_array($row->fee_sweep_meta)
                ? $row->fee_sweep_meta
                : (json_decode((string) $row->fee_sweep_meta, true) ?? []);

            $meta['alerted_at'] = now()->toISOString();

            $row->update([
                'fee_sweep_meta' => $meta
            ]);

            ReconcileLogger::log("[SWEEP-ALERT] Stamped alerted_at meta for TX #{$row->id}.");
        }

        return $stuckRows->count();
    }
}
