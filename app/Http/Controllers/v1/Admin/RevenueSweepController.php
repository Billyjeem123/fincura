<?php

declare(strict_types=1);

namespace App\Http\Controllers\v1\Admin;

use App\Helpers\ReconcileLogger;
use App\Http\Controllers\Controller;
use App\Models\FinancialDiscrepancy;
use App\Models\TransactionLog;
use App\Models\User;
use App\Services\SafeHavenSettlementService;
use App\Services\SafeHavenWalletReconciliationService;
use App\Services\StrollWalletSettlementService;
use App\Services\SweepConstants;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class RevenueSweepController extends Controller
{
    private const SWEEPABLE_SERVICES = SweepConstants::SERVICES;

    private const ELIGIBLE_TX_STATUSES = ['successful', 'success'];

    private const SKIPPED_SWEEP_STATUSES = [
        'skipped_auto_sweep',
        'skipped_no_fee',
        'skipped_zero_amount',
        'skipped_provider',
        'skipped_unsupported_provider',
        'handled_by_auto_sweep',
    ];

    private const UNSETTLED_SWEEP_STATUSES = [
        'pending',
        'processing',
        'failed',
        'failed_usd_sweep',
        'failed_ngn_sweep',
        'swept_exchanged',
        'needs_review',
    ];

    public function __construct(
        private readonly SafeHavenSettlementService $settlementService
    ) {
    }

    /**
     * Render Revenue Sweeps & Financial Discrepancies dashboard.
     */
    public function index(Request $request)
    {
        $baseSweepQuery = $this->baseSweepQuery(includeProcessingTx: false);
        $this->excludeSkippedSweeps($baseSweepQuery);

        if ($provider = $request->input('provider')) {
            $baseSweepQuery->where('provider', $provider);
        }

        $amountExpression = $this->sweepAmountSqlExpression();

        $ngnSweepQuery = (clone $baseSweepQuery)
            ->where(function (Builder $q) {
                $q->whereNull('currency')->orWhere('currency', 'NGN');
            });

        $stats = [
            'total_swept_today' => (clone $ngnSweepQuery)
                ->where('fee_sweep_status', 'completed')
                ->whereDate('fee_swept_at', today())
                ->sum(DB::raw($amountExpression)),

            'total_swept_all_time' => (clone $ngnSweepQuery)
                ->where('fee_sweep_status', 'completed')
                ->sum(DB::raw($amountExpression)),

            'unsettled_exposure' => (clone $ngnSweepQuery)
                ->where(function (Builder $q) {
                    $q->whereNull('fee_sweep_status')
                        ->orWhereIn('fee_sweep_status', self::UNSETTLED_SWEEP_STATUSES);
                })
                ->sum(DB::raw($amountExpression)),

            'needs_review_count' => (clone $baseSweepQuery)
                ->where('fee_sweep_status', 'needs_review')
                ->count(),

            'failed_count' => (clone $baseSweepQuery)
                ->where('fee_sweep_status', 'failed')
                ->count(),

            'open_discrepancies_count' => FinancialDiscrepancy::where('status', 'open')->count(),
        ];

        return view('dashboard.revenue_sweeps.index', $stats);
    }

    /**
     * Server-side DataTables feed for Generalized Revenue Sweeps.
     */
    public function sweepsData(Request $request)
    {
        $query = $this->baseSweepQuery(includeProcessingTx: true)
            ->with(['user'])
            ->select('transaction_logs.*');

        $statusFilter = trim((string) $request->input('sweep_status', ''));

        // Only exclude skipped states when the admin is NOT explicitly asking to view them
        if (!in_array($statusFilter, self::SKIPPED_SWEEP_STATUSES, true)) {
            $this->excludeSkippedSweeps($query);
        }

        if ($statusFilter !== '') {
            if ($statusFilter === 'unsettled') {
                $query->where(function (Builder $q) {
                    $q->whereNull('fee_sweep_status')
                        ->orWhereIn('fee_sweep_status', self::UNSETTLED_SWEEP_STATUSES);
                });
            } elseif ($statusFilter === 'uninitiated') {
                $query->whereNull('fee_sweep_status');
            } else {
                $query->where('fee_sweep_status', $statusFilter);
            }
        }

        if ($categoryFilter = $request->input('category')) {
            $query->where('category', $categoryFilter);
        }

        return datatables()->eloquent($query)
            ->editColumn('id', fn (TransactionLog $txn) => '#TX-' . $txn->id)
            ->addColumn('user_info', fn (TransactionLog $txn) => $this->formatUserInfo($txn->user))
            ->addColumn('service_info', fn (TransactionLog $txn) => $this->formatServiceInfo($txn))
            ->addColumn('amount_breakdown', fn (TransactionLog $txn) => $this->formatAmountBreakdown($txn))
            ->addColumn('accounts_info', function (TransactionLog $txn) {
                $meta   = $this->decodeSweepMeta($txn->fee_sweep_meta);
                $debit  = e((string) ($meta['debit_account'] ?? '—'));
                $credit = e((string) ($meta['credit_account'] ?? '—'));
                $ref    = e((string) ($txn->fee_sweep_reference ?? 'Not dispatched'));

                return "<small class='d-block'><strong>From:</strong> {$debit} → <strong>To:</strong> {$credit}</small>"
                    . "<small class='text-muted'>Ref: {$ref}</small>";
            })
            ->addColumn('sweep_status_badge', fn (TransactionLog $txn) => $this->renderSweepStatusBadge($txn, showAttempts: true))
            ->editColumn('created_at', fn (TransactionLog $txn) => $txn->created_at?->format('Y-m-d H:i:s') ?? '—')
            ->addColumn('actions', function (TransactionLog $txn) {
                $meta   = $this->decodeSweepMeta($txn->fee_sweep_meta);
                $status = $txn->fee_sweep_status ?? 'uninitiated';
                $money  = $this->resolveSweepAmounts($txn);
                $formattedTotal = $money['symbol'] . number_format((float) $money['sweep_total'], 2);

                $inspectBtn = sprintf(
                    '<button type="button" class="btn btn-xs btn-outline-info inspect-sweep" '
                    . 'data-id="%d" data-user="%s" data-email="%s" data-total="%s" '
                    . 'data-status="%s" data-ref="%s" data-error="%s" data-meta=\'%s\'>'
                    . '<i class="uil-eye"></i> Inspect</button>',
                    $txn->id,
                    e(trim(($txn->user->first_name ?? '') . ' ' . ($txn->user->last_name ?? ''))),
                    e($txn->user->email ?? ''),
                    e($formattedTotal),
                    e($status),
                    e((string) ($txn->fee_sweep_reference ?? 'N/A')),
                    e((string) ($txn->fee_sweep_error ?? '')),
                    e(json_encode($meta, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?: '{}')
                );

                $actionBtn = '';
                $hasRef    = !empty($txn->fee_sweep_reference);
                $isUsd     = in_array($money['currency'], ['USD', 'USDT'], true);
                $txConfirmed = in_array(strtolower((string) ($txn->status ?? '')), self::ELIGIBLE_TX_STATUSES, true);
                $isRetryableStatus = $txConfirmed && (
                    in_array($status, ['failed', 'failed_usd_sweep', 'failed_ngn_sweep', 'swept_exchanged', 'uninitiated'], true)
                    || ($status === 'processing' && !$hasRef)
                );

                if (!$isUsd && in_array($status, ['needs_review', 'pending', 'processing'], true) && $hasRef) {
                    $actionBtn = sprintf(
                        '<button type="button" class="btn btn-xs btn-warning text-dark trigger-sweep-action" '
                        . 'data-url="%s" data-title="Reconcile Transfer Status?" '
                        . 'data-text="This will query SafeHaven /transfers/status for %s without re-debiting the user.">'
                        . '<i class="uil-sync"></i> Reconcile</button>',
                        route('revenue.sweeps.reconcile', $txn->id),
                        e((string) $txn->fee_sweep_reference)
                    );
                } elseif ($isRetryableStatus) {
                    $replayPrompt = $isUsd
                        ? "This will convert/payout the USD fee ({$formattedTotal}) via Strowallet into your SafeHaven revenue account."
                        : "This will dispatch a new sweep attempt for {$formattedTotal} from the user's sub-account.";

                    $actionBtn = sprintf(
                        '<button type="button" class="btn btn-xs btn-danger trigger-sweep-action" '
                        . 'data-url="%s" data-title="Replay / Retry Revenue Sweep?" '
                        . 'data-text="%s">'
                        . '<i class="uil-redo"></i> Replay Sweep</button>',
                        route('revenue.sweeps.retry', $txn->id),
                        e($replayPrompt)
                    );
                }

                return "<div class='d-flex gap-1'>{$inspectBtn} {$actionBtn}</div>";
            })
            ->filterColumn('user_info', fn (Builder $q, string $keyword) => $this->applyUserSearchFilter($q, $keyword))
            ->filterColumn('id', function (Builder $q, string $keyword) {
                $id = trim(str_ireplace('#TX-', '', $keyword));
                $q->where('transaction_logs.id', 'like', "%{$id}%");
            })
            ->rawColumns(['user_info', 'service_info', 'amount_breakdown', 'accounts_info', 'sweep_status_badge', 'actions'])
            ->make(true);
    }

    /**
     * Bulk reconcile all NGN needs_review or processing sweeps older than 2 minutes.
     */
    public function reconcileBulk()
    {
        $admin = Auth::guard('admin')->user() ?? Auth::user();

        $pendingRows = $this->baseSweepQuery(includeProcessingTx: true)
            ->where(function (Builder $q) {
                $q->whereNull('currency')
                    ->orWhere('currency', 'NGN');
            })
            ->whereIn('fee_sweep_status', ['needs_review', 'processing'])
            ->whereNotNull('fee_sweep_reference')
            ->where('updated_at', '<=', now()->subMinutes(2))
            ->get(['id', 'category']);

        if ($pendingRows->isEmpty()) {
            return back()->with('info', 'No eligible pending sweeps older than 2 minutes found.');
        }

        $completed = 0;
        $stillOpen = 0;

        foreach ($pendingRows as $tx) {
            $serviceType = !empty($tx->category) ? (string) $tx->category : 'bill';
            $res = $this->settlementService->reconcile((int) $tx->id, $serviceType);

            if (($res['success'] ?? false) || ($res['status'] ?? '') === 'completed') {
                $completed++;
            } else {
                $stillOpen++;
            }
        }

        ReconcileLogger::log("[ADMIN-SWEEP-BULK-RECONCILE] Admin #{$admin?->id} ran bulk reconciliation.", [
            'admin_id'  => $admin?->id,
            'total'     => $pendingRows->count(),
            'completed' => $completed,
            'stillOpen' => $stillOpen,
        ]);

        return back()->with(
            'success',
            "Bulk reconciliation finished: {$completed} confirmed completed, {$stillOpen} still awaiting resolution."
        );
    }

    /**
     * Server-side DataTables feed for Financial Discrepancies.
     */
    public function discrepanciesData(Request $request)
    {
        $query = FinancialDiscrepancy::with(['user', 'transaction'])
            ->select('financial_discrepancies.*');

        if ($status = $request->input('discrepancy_status')) {
            $query->where('status', $status);
        }

        return datatables()->eloquent($query)
            ->editColumn('id', fn (FinancialDiscrepancy $row) => '#DISC-' . $row->id)
            ->addColumn('user_info', fn (FinancialDiscrepancy $row) => $this->formatUserInfo($row->user))
            ->addColumn('type_formatted', function (FinancialDiscrepancy $row) {
                $label = e(ucwords(str_replace('_', ' ', (string) $row->discrepancy_type)));
                return "<span class='badge bg-soft-danger text-danger'>{$label}</span>";
            })
            ->addColumn('amounts_comparison', function (FinancialDiscrepancy $row) {
                $req   = number_format((float) ($row->required_amount ?? 0), 2);
                $local = number_format((float) ($row->local_wallet_balance ?? 0), 2);
                $prov  = $row->provider_reported_balance !== null
                    ? '₦' . number_format((float) $row->provider_reported_balance, 2)
                    : 'Unverified';

                return "<strong>Required:</strong> ₦{$req}"
                    . "<br><small class='text-muted'><strong>App Bal:</strong> ₦{$local} | <strong>SafeHaven Bal:</strong> {$prov}</small>";
            })
            ->addColumn('reference_info', function (FinancialDiscrepancy $row) {
                $tx  = $row->transaction_log_id ? "#TX-{$row->transaction_log_id}" : 'Pre-Vending';
                $ref = e((string) ($row->sweep_reference ?? '—'));
                $va  = e((string) ($row->virtual_account_number ?? '—'));

                return "<small class='d-block'><strong>TX:</strong> {$tx} | <strong>VA:</strong> {$va}</small>"
                    . "<small class='text-muted'>Sweep Ref: {$ref}</small>";
            })
            ->addColumn('status_badge', function (FinancialDiscrepancy $row) {
                return $row->status === 'open'
                    ? '<span class="badge bg-danger">Open (User Blocked)</span>'
                    : '<span class="badge bg-success">Resolved</span>';
            })
            ->editColumn('created_at', fn (FinancialDiscrepancy $row) => $row->created_at?->format('Y-m-d H:i:s') ?? '—')
            // 2. Replace the `actions` column inside discrepanciesData():
            ->addColumn('actions', function (FinancialDiscrepancy $row) {
                $contextJson = e(json_encode($row->context ?? [], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?: '{}');
                $errorMsg    = (string) ($row->provider_error_message ?? 'No error details');
                $userName    = trim(($row->user->first_name ?? '') . ' ' . ($row->user->last_name ?? ''));
                $userEmail   = (string) ($row->user->email ?? '');
                $deltaText   = '₦' . number_format((float) ($row->required_amount ?? 0), 2);

                $inspectBtn = sprintf(
                    '<button type="button" class="btn btn-xs btn-outline-info inspect-discrepancy" '
                    . 'data-id="%d" data-user="%s" data-email="%s" data-total="%s" '
                    . 'data-ref="%s" data-error="%s" data-meta=\'%s\'>'
                    . '<i class="uil-eye"></i> Inspect</button>',
                    $row->id,
                    e($userName),
                    e($userEmail),
                    e($deltaText),
                    e((string) ($row->sweep_reference ?? 'N/A')),
                    e($errorMsg),
                    $contextJson
                );

                if ($row->status !== 'open') {
                    $note = e((string) ($row->resolution_notes ?? 'Resolved'));
                    return "<div class='d-flex align-items-center gap-1'>{$inspectBtn} "
                        . "<small class='text-muted text-truncate' style='max-width:220px;' title='{$note}'>"
                        . "<i class='uil-check-circle text-success'></i> {$note}</small></div>";
                }

                $reconcileBtn = sprintf(
                    '<button type="button" class="btn btn-xs btn-warning text-dark trigger-sweep-action" '
                    . 'data-url="%s" data-title="Reconcile User Wallet?" '
                    . 'data-text="This will drain pending sweeps/subsidies, sync SafeHaven history, and re-verify balances for %s.">'
                    . '<i class="uil-sync"></i> Reconcile Wallet</button>',
                    route('revenue.sweeps.users.reconcile', $row->user_id),
                    e($userName !== '' ? $userName : 'User #' . $row->user_id)
                );

                $forceSyncBtn = sprintf(
                    '<button type="button" class="btn btn-xs btn-danger open-force-sync-modal" '
                    . 'data-user-id="%d" data-user="%s" data-local="₦%s" data-provider="%s" data-error="%s" '
                    . 'title="WARNING: Directly overwrites local wallet balance to match live SafeHaven balance">'
                    . '<i class="uil-exclamation-triangle"></i> Force Sync</button>',
                    $row->user_id,
                    e($userName !== '' ? $userName : 'User #' . $row->user_id),
                    number_format((float) ($row->local_wallet_balance ?? 0), 2),
                    $row->provider_reported_balance !== null
                        ? '₦' . number_format((float) $row->provider_reported_balance, 2)
                        : 'Live SafeHaven',
                    e($errorMsg)
                );

                $resolveBtn = sprintf(
                    '<button type="button" class="btn btn-xs btn-success open-resolve-modal" '
                    . 'data-id="%d" data-user="%s" data-error="%s">'
                    . '<i class="uil-unlock"></i> Resolve & Unblock</button>',
                    $row->id,
                    e($userName),
                    e($errorMsg)
                );

                return "<div class='d-flex flex-wrap gap-1'>{$inspectBtn} {$reconcileBtn} {$forceSyncBtn} {$resolveBtn}</div>";
            })
            ->filterColumn('user_info', fn (Builder $q, string $keyword) => $this->applyUserSearchFilter($q, $keyword))
            ->rawColumns(['user_info', 'type_formatted', 'amounts_comparison', 'reference_info', 'status_badge', 'actions'])
            ->make(true);
    }

    /**
     * Query SafeHaven /transfers/status for a single needs_review/pending sweep.
     */
    public function reconcileSweep(int $id)
    {
        $admin = Auth::guard('admin')->user() ?? Auth::user();
        $row   = TransactionLog::findOrFail($id);

        if (!in_array(strtolower((string) ($row->status ?? '')), self::ELIGIBLE_TX_STATUSES, true)) {
            return back()->with(
                'warning',
                "TX #{$id} has transaction status '{$row->status}' and cannot be swept until the transaction itself succeeds."
            );
        }

        if (in_array($row->fee_sweep_status, ['completed', 'completed_payout'], true)) {
            return back()->with('info', "Transaction #{$id} is already marked completed.");
        }

        $currency = strtoupper(trim((string) ($row->currency ?? 'NGN')));
        if (in_array($currency, ['USD', 'USDT'], true)) {
            return back()->with(
                'warning',
                "TX #{$id} is a {$currency} Strowallet sweep and cannot be reconciled via SafeHaven's transfer-status endpoint. Inspect the Strowallet exchange/payout references before taking action."
            );
        }

        $serviceType = !empty($row->category) ? (string) $row->category : 'bill';

        $this->appendAdminAuditMeta($row, 'admin_reconcile', $admin?->id);

        $result = $this->settlementService->reconcile($id, $serviceType);

        ReconcileLogger::log("[ADMIN-SWEEP-RECONCILE] Admin #{$admin?->id} reconciled TX #{$id}.", [
            'admin_id'     => $admin?->id,
            'service_type' => $serviceType,
            'result'       => $result,
        ]);

        if (($result['success'] ?? false) || ($result['status'] ?? '') === 'completed') {
            return back()->with('success', $result['message'] ?? "Transaction #{$id} reconciled and marked completed.");
        }

        return back()->with('warning', $result['message'] ?? 'Reconciliation outcome: ' . ($result['status'] ?? 'unknown'));
    }

    /**
     * Replay a failed (retryable) or uninitiated revenue sweep.
     */
    public function retrySweep(int $id)
    {
        $admin = Auth::guard('admin')->user() ?? Auth::user();
        $row   = TransactionLog::findOrFail($id);

        if (!in_array(strtolower((string) ($row->status ?? '')), self::ELIGIBLE_TX_STATUSES, true)) {
            return back()->with(
                'warning',
                "TX #{$id} has transaction status '{$row->status}' and cannot be swept until the transaction itself succeeds."
            );
        }

        if (in_array($row->fee_sweep_status, ['completed', 'completed_payout'], true)) {
            return back()->with('info', "Sweep for TX #{$id} is already completed.");
        }

        if ($row->fee_sweep_status === 'needs_review') {
            return back()->with(
                'warning',
                "TX #{$id} is in 'needs_review' state. Click Reconcile first to verify whether SafeHaven already processed the previous transfer."
            );
        }

        $this->appendAdminAuditMeta($row, 'admin_replay_sweep', $admin?->id);

        $serviceType = !empty($row->category) ? (string) $row->category : 'bill';
        $money       = $this->resolveSweepAmounts($row);
        $currency    = $money['currency'];
        $sweepTotal  = $money['sweep_total'];

        $user = User::find($row->user_id);
        if (!$user) {
            return back()->with('error', "Sweep replay failed: User #{$row->user_id} not found for TX #{$id}.");
        }

        if (in_array($currency, ['USD', 'USDT'], true)) {
            $result = app(StrollWalletSettlementService::class)->dispatchUsdtToNgnSweep($sweepTotal, $user, $row);
        } else {
            $result = ($row->fee_sweep_status === 'failed')
                ? $this->settlementService->retryFailedSweep($id, $sweepTotal, $serviceType)
                : $this->settlementService->settle(['transaction_id' => $id, 'service_type' => $serviceType], $sweepTotal);
        }

        ReconcileLogger::log("[ADMIN-SWEEP-REPLAY] Admin #{$admin?->id} replayed sweep for TX #{$id} ({$currency}).", [
            'admin_id'    => $admin?->id,
            'currency'    => $currency,
            'sweep_total' => $sweepTotal,
            'result'      => $result,
        ]);

        if (($result['success'] ?? false) || in_array($result['status'] ?? '', ['completed', 'completed_payout'], true)) {
            return back()->with('success', $result['message'] ?? "Sweep for TX #{$id} ({$currency}) completed successfully.");
        }

        return back()->with('error', $result['message'] ?? 'Sweep replay did not complete: ' . ($result['status'] ?? 'failed'));
    }

    /**
     * Resolve an open financial discrepancy and unblock the user's wallet.
     */
    public function resolveDiscrepancy(Request $request, int $id)
    {
        $validated = $request->validate([
            'resolution_note' => 'required|string|min:5|max:500',
        ]);

        $admin       = Auth::guard('admin')->user() ?? Auth::user();
        $discrepancy = FinancialDiscrepancy::findOrFail($id);

        if ($discrepancy->status !== 'open') {
            return back()->with('error', 'This discrepancy is already resolved.');
        }

        $noteColumn = Schema::hasColumn($discrepancy->getTable(), 'resolution_notes')
            ? 'resolution_notes'
            : 'resolution_note';

        $discrepancy->update([
            'status'           => 'resolved',
            'resolved_by'      => $admin?->id,
            'resolved_at'      => now(),
            'resolution_notes' => trim($validated['resolution_note']),
        ]);

        ReconcileLogger::log("[ADMIN-DISCREPANCY-RESOLVED] Admin #{$admin?->id} resolved discrepancy #{$id} for user #{$discrepancy->user_id}.", [
            'admin_id'        => $admin?->id,
            'discrepancy_id'  => $id,
            'user_id'         => $discrepancy->user_id,
            'resolution_note' => trim($validated['resolution_note']),
        ]);

        return back()->with('success', "Discrepancy #DISC-{$id} resolved and user #{$discrepancy->user_id} unblocked.");
    }

    /**
     * Render the Advanced Revenue Reports / Analytics Dashboard.
     */
    public function analytics(Request $request)
    {
        $filterType      = $request->input('filter_type', 'month');
        $selectedService = $request->input('service', 'all');

        [$startDate, $endDate] = $this->resolveDateBoundaries($filterType, $request);

        $baseQuery = $this->baseSweepQuery(includeProcessingTx: false)
            ->whereBetween('created_at', [$startDate, $endDate]);

        $this->excludeSkippedSweeps($baseQuery);

        if ($selectedService !== 'all' && in_array($selectedService, self::SWEEPABLE_SERVICES, true)) {
            $baseQuery->where('category', $selectedService);
        }

        $amountExpression = $this->sweepAmountSqlExpression();

        $summary = (clone $baseQuery)
            ->selectRaw("
                COUNT(*) as total_count,
                COALESCE(SUM(CASE WHEN fee_sweep_status = 'completed' THEN {$amountExpression} ELSE 0 END), 0) as total_swept_volume,
                SUM(CASE WHEN fee_sweep_status = 'completed' THEN 1 ELSE 0 END) as completed_count,
                SUM(CASE WHEN fee_sweep_status = 'failed' THEN 1 ELSE 0 END) as failed_count,
                SUM(CASE WHEN fee_sweep_status = 'needs_review' THEN 1 ELSE 0 END) as needs_review_count
            ")
            ->first();

        return view('dashboard.revenue_sweeps.analytics', [
            'summary'           => $summary,
            'sweepableServices' => self::SWEEPABLE_SERVICES,
            'selectedService'   => $selectedService,
            'filterType'        => $filterType,
            'startDate'         => $startDate->toDateString(),
            'endDate'           => $endDate->toDateString(),
        ]);
    }

    /**
     * Server-side DataTables feed for Filtered Revenue Analytics.
     */
    public function analyticsData(Request $request)
    {
        $filterType      = $request->input('filter_type', 'month');
        $selectedService = $request->input('service', 'all');

        [$startDate, $endDate] = $this->resolveDateBoundaries($filterType, $request);

        $query = $this->baseSweepQuery(includeProcessingTx: false)
            ->with(['user'])
            ->whereBetween('created_at', [$startDate, $endDate])
            ->select('transaction_logs.*');

        $this->excludeSkippedSweeps($query);

        if ($selectedService !== 'all' && in_array($selectedService, self::SWEEPABLE_SERVICES, true)) {
            $query->where('category', $selectedService);
        }

        return datatables()->eloquent($query)
            ->editColumn('id', fn (TransactionLog $txn) => '#TX-' . $txn->id)
            ->addColumn('user_info', fn (TransactionLog $txn) => $this->formatUserInfo($txn->user))
            ->addColumn('service_info', fn (TransactionLog $txn) => $this->formatServiceInfo($txn))
            ->addColumn('amount_breakdown', fn (TransactionLog $txn) => $this->formatAmountBreakdown($txn))
            ->addColumn('sweep_status_badge', fn (TransactionLog $txn) => $this->renderSweepStatusBadge($txn, showAttempts: false))
            ->editColumn('created_at', fn (TransactionLog $txn) => $txn->created_at?->format('Y-m-d H:i:s') ?? '—')
            ->filterColumn('user_info', fn (Builder $q, string $keyword) => $this->applyUserSearchFilter($q, $keyword))
            ->filterColumn('id', function (Builder $q, string $keyword) {
                $id = trim(str_ireplace('#TX-', '', $keyword));
                $q->where('transaction_logs.id', 'like', "%{$id}%");
            })
            ->rawColumns(['user_info', 'service_info', 'amount_breakdown', 'sweep_status_badge'])
            ->make(true);
    }

    /* ================================================================== *
     | PRIVATE HELPERS
     * ================================================================== */

    private function baseSweepQuery(bool $includeProcessingTx = false): Builder
    {
        $statuses = $includeProcessingTx
            ? array_merge(self::ELIGIBLE_TX_STATUSES, ['processing'])
            : self::ELIGIBLE_TX_STATUSES;

        return TransactionLog::query()
            ->where('type', 'debit')
            ->whereIn('status', $statuses)
            ->whereIn('category', self::SWEEPABLE_SERVICES);
    }

    private function excludeSkippedSweeps(Builder $query): Builder
    {
        return $query->where(function (Builder $q) {
            $q->whereNull('fee_sweep_status')
                ->orWhereNotIn('fee_sweep_status', self::SKIPPED_SWEEP_STATUSES);
        });
    }

    private function sweepAmountSqlExpression(): string
    {
        $chargeOnlyList = SweepConstants::chargeOnlyCategories ?? ['external_bank_transfer'];
        $chargeOnlySql  = "'" . implode("', '", $chargeOnlyList) . "'";

        return "CASE WHEN category IN ({$chargeOnlySql}) "
            . "THEN COALESCE(charges, 0) "
            . "ELSE COALESCE(amount, 0) + COALESCE(charges, 0) END";
    }

    /**
     * @return array{amount: string, charges: string, sweep_total: string, currency: string, symbol: string}
     */
    private function resolveSweepAmounts(TransactionLog $txn): array
    {
        $category = strtolower(trim((string) $txn->category));
        $currency = strtoupper(trim((string) ($txn->currency ?? 'NGN')));
        $symbol   = in_array($currency, ['USD', 'USDT'], true) ? '$' : '₦';

        $amount  = $this->normalizeDecimal($txn->amount);
        $charges = $this->normalizeDecimal($txn->charges);

        $isUsdCardFunding = in_array($currency, ['USD', 'USDT'], true) && $category === 'virtual_card_funding';
        $sweepTotal = (in_array($category, SweepConstants::chargeOnlyCategories, true) || $isUsdCardFunding)
            ? $charges
            : bcadd($amount, $charges, 2);

        return [
            'amount'      => $amount,
            'charges'     => $charges,
            'sweep_total' => $sweepTotal,
            'currency'    => $currency,
            'symbol'      => $symbol,
        ];
    }

    private function normalizeDecimal(mixed $value): string
    {
        if ($value === null || $value === '' || !is_numeric((string) $value)) {
            return '0.00';
        }

        $trimmed = trim((string) $value);
        if (preg_match('/^-?\d+(?:\.\d{1,2})?$/', $trimmed)) {
            return bcadd($trimmed, '0', 2);
        }

        return number_format(round((float) $trimmed, 2), 2, '.', '');
    }

    private function decodeSweepMeta(mixed $meta): array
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

    private function formatUserInfo(?User $user): string
    {
        $name  = e(trim(($user->first_name ?? 'N/A') . ' ' . ($user->last_name ?? '')));
        $email = e($user->email ?? 'N/A');

        return "<strong>{$name}</strong><br><small class='text-muted'>{$email}</small>";
    }

    private function formatServiceInfo(TransactionLog $txn): string
    {
        $service = e(strtoupper((string) ($txn->category ?? $txn->service_type ?? 'VENDING')));
        $ref     = e((string) ($txn->transaction_reference ?? '—'));

        return "<span class='badge bg-soft-primary text-primary'>{$service}</span><br><small class='text-muted'>{$ref}</small>";
    }

    private function formatAmountBreakdown(TransactionLog $txn): string
    {
        $m = $this->resolveSweepAmounts($txn);

        return "<strong>{$m['symbol']}" . number_format((float) $m['sweep_total'], 2) . "</strong>"
            . "<br><small class='text-muted'>Base: {$m['symbol']}" . number_format((float) $m['amount'], 2)
            . " | Fee: {$m['symbol']}" . number_format((float) $m['charges'], 2) . "</small>";
    }

    private function renderSweepStatusBadge(TransactionLog $txn, bool $showAttempts = true): string
    {
        $status = $txn->fee_sweep_status ?? 'uninitiated';

        [$color, $label] = match ($status) {
            'completed'                    => ['success', 'Completed'],
            'completed_payout'             => ['success', 'Completed (USD Payout)'],
            'swept_exchanged'              => ['info text-dark', 'Exchanged (Pending Payout)'],
            'pending'                      => ['info', 'Pending / In-Flight'],
            'processing'                   => ['info text-dark', 'Processing'],
            'needs_review'                 => ['warning text-dark', 'Needs Review'],
            'failed'                       => ['danger', 'Failed'],
            'failed_usd_sweep'             => ['danger', 'Failed (USD Sweep)'],
            'failed_ngn_sweep'             => ['danger', 'Failed (NGN Sweep)'],
            'subsidy_failed'               => ['danger', 'Subsidy Failed'],
            'skipped_auto_sweep'           => ['secondary', 'Skipped (Auto-Sweep)'],
            'skipped_no_fee'               => ['secondary', 'Skipped (No Fee)'],
            'skipped_zero_amount'          => ['secondary', 'Skipped (Zero Amount)'],
            'skipped_provider',
            'skipped_unsupported_provider' => ['secondary', 'Skipped (Provider)'],
            'handled_by_auto_sweep'        => ['secondary', 'Auto-Swept'],
            default                        => ['dark', 'Uninitiated'],
        };

        $attemptBadge = '';
        if ($showAttempts) {
            $attempts = (int) ($txn->fee_sweep_attempts ?? 0);
            $attemptBadge = $attempts > 0 ? " <span class='badge bg-light text-dark border'>x{$attempts}</span>" : '';
        }

        return "<span class='badge bg-{$color}'>{$label}</span>{$attemptBadge}";
    }

    private function applyUserSearchFilter(Builder $query, string $keyword): void
    {
        $query->whereHas('user', function (Builder $q) use ($keyword) {
            $q->whereRaw("CONCAT(first_name, ' ', last_name) like ?", ["%{$keyword}%"])
                ->orWhere('email', 'like', "%{$keyword}%");
        });
    }

    private function appendAdminAuditMeta(TransactionLog $row, string $action, ?int $adminId): void
    {
        $meta  = $this->decodeSweepMeta($row->fee_sweep_meta);
        $trail = is_array($meta['admin_audit_trail'] ?? null) ? $meta['admin_audit_trail'] : [];

        $trail[] = [
            'action'    => $action,
            'admin_id'  => $adminId,
            'timestamp' => now()->toISOString(),
        ];

        $meta['admin_audit_trail'] = $trail;

        $row->update(['fee_sweep_meta' => $meta]);
    }

    private function resolveDateBoundaries(string $type, Request $request): array
    {
        return match ($type) {
            'day' => [
                Carbon::parse($request->input('date', now()))->startOfDay(),
                Carbon::parse($request->input('date', now()))->endOfDay(),
            ],
            'year' => [
                Carbon::create((int) $request->input('year', now()->year), 1, 1)->startOfYear(),
                Carbon::create((int) $request->input('year', now()->year), 1, 1)->endOfYear(),
            ],
            'custom' => [
                Carbon::parse($request->input('start_date', now()->subDays(7)))->startOfDay(),
                Carbon::parse($request->input('end_date', now()))->endOfDay(),
            ],
            'month' => [
                Carbon::parse($request->input('month', now()))->startOfMonth(),
                Carbon::parse($request->input('month', now()))->endOfMonth(),
            ],
            default => [now()->startOfMonth(), now()->endOfMonth()],
        };
    }

    // 3. Add this method to RevenueSweepController.php:
    public function reconcileUserWallet(Request $request, int $user, SafeHavenWalletReconciliationService $reconciler)
    {
        $admin        = Auth::guard('admin')->user() ?? Auth::user();
        $lookbackDays = max(1, min(90, (int) $request->input('days', 30)));

        $result = $reconciler->reconcileUser($user, $lookbackDays);

        ReconcileLogger::log("[ADMIN-WALLET-RECONCILE] Admin #{$admin?->id} triggered wallet reconciliation for User #{$user}.", [
            'admin_id'      => $admin?->id,
            'user_id'       => $user,
            'lookback_days' => $lookbackDays,
            'result'        => $result,
        ]);

        $status = (string) ($result['status'] ?? 'error');

        if (in_array($status, ['aligned', 'healed', 'auto_settled'], true)) {
            return back()->with('success', sprintf(
                'User #%d reconciled (%s). App: ₦%s | SafeHaven: ₦%s | Delta: ₦%s (Deposits healed: %d, Fees logged: %d).',
                $user,
                str_replace('_', ' ', $status),
                $result['local_balance'] ?? '0.00',
                $result['provider_balance'] ?? '0.00',
                $result['delta'] ?? '0.00',
                (int) ($result['healed_deposits'] ?? 0),
                (int) ($result['healed_fees'] ?? 0)
            ));
        }

        if ($status === 'escalated') {
            $localFormatted = number_format((float) ($result['local_balance'] ?? 0), 2);
            $providerFormatted = number_format((float) ($result['provider_balance'] ?? 0), 2);
            $absDeltaFormatted = number_format(abs((float) ($result['delta'] ?? 0)), 2);
            $isSurplus = ($result['discrepancy'] ?? '') === 'unexplained_balance_surplus';

            $friendlyMessage = $isSurplus
                ? "User #{$user}'s SafeHaven account has ₦{$absDeltaFormatted} more than their app wallet (App: ₦{$localFormatted} | SafeHaven: ₦{$providerFormatted}). No missed deposit was found automatically — click Inspect to review, then use Force Sync to align the wallet or Resolve & Unblock if the extra funds belong to the platform."
                : "User #{$user}'s app wallet has ₦{$absDeltaFormatted} more than their SafeHaven account (App: ₦{$localFormatted} | SafeHaven: ₦{$providerFormatted}). Click Inspect to review the shortfall before adjusting the wallet.";

            return back()->with('warning', $friendlyMessage);
        }

        return back()->with('error', $result['message'] ?? "Wallet reconciliation returned status: {$status}.");
    }

    /**
     * Force-sync a user's local wallet to their live spendable SafeHaven balance
     * (Live SafeHaven - Pending Sweeps) with a full TransactionLog + FinancialDiscrepancy audit trail.
     */
    public function forceSyncUserWallet(Request $request, int $user, SafeHavenWalletReconciliationService $reconciler)
    {
        $validated = $request->validate([
            'reason'             => 'required|string|min:5|max:500',
            'confirm_force_sync' => 'accepted',
        ]);

        $admin  = Auth::guard('admin')->user() ?? Auth::user();
        $result = $reconciler->forceSyncLocalToSafeHaven($user, $validated['reason'], $admin?->id);

        ReconcileLogger::log("[ADMIN-FORCE-SYNC] Admin #{$admin?->id} force-synced User #{$user} local wallet to SafeHaven.", [
            'admin_id' => $admin?->id,
            'user_id'  => $user,
            'reason'   => $validated['reason'],
            'result'   => $result,
        ]);

        $status = (string) ($result['status'] ?? 'error');

        if ($status === 'synced') {
            return back()->with('success', sprintf(
                'User #%d force-synced (%s ₦%s, #TX-%d). App: ₦%s -> ₦%s | Live SafeHaven: ₦%s (Pending Sweeps: ₦%s).',
                $user,
                strtoupper((string) ($result['type'] ?? 'sync')),
                $result['amount'] ?? '0.00',
                (int) ($result['transaction_log_id'] ?? 0),
                $result['before'] ?? '0.00',
                $result['after'] ?? '0.00',
                $result['provider_balance'] ?? '0.00',
                $result['pending_sweeps'] ?? '0.00'
            ));
        }

        if ($status === 'already_aligned') {
            return back()->with('info', sprintf(
                'User #%d is already aligned at ₦%s (Live SafeHaven: ₦%s, Pending Sweeps: ₦%s). No wallet adjustment was needed.',
                $user,
                $result['before'] ?? '0.00',
                $result['provider_balance'] ?? '0.00',
                $result['pending_sweeps'] ?? '0.00'
            ));
        }

        return back()->with('error', $result['message'] ?? "Force sync could not be completed (status: {$status}).");
    }
}
