<?php
declare(strict_types=1);

namespace App\Http\Controllers\v1\Admin;

use App\Helpers\ReconcileLogger;
use App\Http\Controllers\Controller;
use App\Models\FinancialDiscrepancy;
use App\Models\TransactionLog;
use App\Services\SafeHavenDisbursementService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class UserDisbursementController extends Controller
{
    public function __construct(
        private readonly SafeHavenDisbursementService $disbursementService
    )
    {
    }

    private const ACTIVE_DISBURSEMENT_STATUSES = [
        'processing',
        'completed',
        'failed',
        'needs_review',
    ];

    private const DISBURSEMENT_DISCREPANCY_TYPES = [
        'disbursement_uncertain_outcome',
        'disbursement_duplicate_reference',
        'insufficient_revenue_account_liquidity',
        'provider_disbursement_reversed',
        'provider_disbursement_rejected',
    ];

    /**
     * Base query for active platform-to-user disbursements (strictly excludes 'skipped').
     */
    private function activeDisbursementQuery(): Builder
    {
        return TransactionLog::query()
            ->whereNotNull('disbursement_status')
            ->where('disbursement_status', '!=', 'skipped')
            ->whereIn('disbursement_status', self::ACTIVE_DISBURSEMENT_STATUSES);
    }

    /**
     * Render User Disbursements & Discrepancies dashboard.
     */
    public function index(Request $request)
    {
        $baseQuery = $this->activeDisbursementQuery();

        if ($serviceType = $request->input('service_type')) {
            $baseQuery->where(function ($q) use ($serviceType) {
                $q->where('service_type', $serviceType)
                    ->orWhere('category', $serviceType);
            });
        }

        $stats = [
            'total_disbursed_today' => (clone $baseQuery)
                ->where('disbursement_status', 'completed')
                ->whereDate('disbursed_at', today())
                ->sum('amount'),

            'total_disbursed_all_time' => (clone $baseQuery)
                ->where('disbursement_status', 'completed')
                ->sum('amount'),

            'undisbursed_exposure' => (clone $baseQuery)
                ->whereIn('disbursement_status', ['failed', 'processing', 'needs_review'])
                ->sum('amount'),

            'needs_review_count' => (clone $baseQuery)
                ->where('disbursement_status', 'needs_review')
                ->count(),

            'failed_count' => (clone $baseQuery)
                ->where('disbursement_status', 'failed')
                ->count(),

            'open_discrepancies_count' => FinancialDiscrepancy::where('status', 'open')
                ->whereIn('discrepancy_type', self::DISBURSEMENT_DISCREPANCY_TYPES)
                ->count(),
        ];

        return view('dashboard.user_disbursements.index', $stats);
    }

    /**
     * Server-side DataTables feed for active User Disbursements (excludes 'skipped').
     */
    public function disbursementsData(Request $request)
    {
        $query = $this->activeDisbursementQuery()
            ->with(['user'])
            ->select('transaction_logs.*');

        if ($statusFilter = $request->input('disbursement_status')) {
            if ($statusFilter === 'undisbursed') {
                $query->whereIn('disbursement_status', ['failed', 'needs_review', 'processing']);
            } elseif (in_array($statusFilter, self::ACTIVE_DISBURSEMENT_STATUSES, true)) {
                $query->where('disbursement_status', $statusFilter);
            }
        }

        if ($serviceFilter = $request->input('service_type')) {
            $query->where(function ($q) use ($serviceFilter) {
                $q->where('service_type', $serviceFilter)
                    ->orWhere('category', $serviceFilter);
            });
        }

        return datatables()->eloquent($query)
            ->editColumn('id', fn($txn) => '#TX-' . $txn->id)
            ->addColumn('user_info', function ($txn) {
                $name = e(($txn->user->first_name ?? 'N/A') . ' ' . ($txn->user->last_name ?? ''));
                $email = e($txn->user->email ?? 'N/A');

                return "<strong>{$name}</strong><br><small class='text-muted'>{$email}</small>";
            })
            ->addColumn('service_info', function ($txn) {
                $service = e(strtoupper((string)($txn->service_type ?? $txn->category ?? 'CREDIT')));
                $ref = e((string)($txn->reference ?? $txn->transaction_reference ?? '—'));

                return "<span class='badge bg-soft-primary text-primary'>{$service}</span><br><small class='text-muted'>{$ref}</small>";
            })
            ->addColumn('amount_breakdown', function ($txn) {
                $amount = bcadd((string)($txn->amount ?? '0'), '0', 2);
                $charges = bcadd((string)($txn->charges ?? '0'), '0', 2);

                return "<strong>₦" . number_format((float)$amount, 2) . "</strong>"
                    . "<br><small class='text-muted'>Platform Fee Retained: ₦" . number_format((float)$charges, 2) . "</small>";
            })
            ->addColumn('accounts_info', function ($txn) {
                $meta = is_array($txn->disbursement_meta) ? $txn->disbursement_meta : (json_decode((string)$txn->disbursement_meta, true) ?? []);
                $debit = e((string)($meta['debit_account'] ?? '—'));
                $credit = e((string)($meta['credit_account'] ?? '—'));
                $ref = e((string)($txn->disbursement_reference ?? 'Not dispatched'));

                return "<small class='d-block'><strong>Rev:</strong> {$debit} → <strong>User VA:</strong> {$credit}</small>"
                    . "<small class='text-muted'>Ref: {$ref}</small>";
            })
            ->addColumn('disbursement_status_badge', function ($txn) {
                $status = $txn->disbursement_status ?? 'unknown';

                [$color, $label] = match ($status) {
                    'completed' => ['success', 'Completed'],
                    'processing' => ['info text-dark', 'Processing'],
                    'needs_review' => ['warning text-dark', 'Needs Review'],
                    'failed' => ['danger', 'Failed'],
                    default => ['dark', ucfirst($status)],
                };

                $attempts = (int)($txn->disbursement_attempts ?? 0);
                $attemptBadge = $attempts > 0 ? " <span class='badge bg-light text-dark border'>x{$attempts}</span>" : '';

                return "<span class='badge bg-{$color}'>{$label}</span>{$attemptBadge}";
            })
            ->editColumn('created_at', fn($txn) => $txn->created_at?->format('Y-m-d H:i:s') ?? '—')
            ->addColumn('actions', function ($txn) {
                $meta = is_array($txn->disbursement_meta)
                    ? $txn->disbursement_meta
                    : (json_decode((string)$txn->disbursement_meta, true) ?? []);

                $status = $txn->disbursement_status ?? 'unknown';
                $amount = bcadd((string)($txn->amount ?? '0'), '0', 2);

                $inspectBtn = sprintf(
                    '<button type="button" class="btn btn-xs btn-outline-info inspect-disbursement" '
                    . 'data-id="%d" data-user="%s" data-email="%s" data-total="₦%s" '
                    . 'data-status="%s" data-ref="%s" data-error="%s" data-meta=\'%s\'>'
                    . '<i class="uil-eye"></i> Inspect</button>',
                    $txn->id,
                    e(($txn->user->first_name ?? '') . ' ' . ($txn->user->last_name ?? '')),
                    e($txn->user->email ?? ''),
                    number_format((float)$amount, 2),
                    e($status),
                    e((string)($txn->disbursement_reference ?? 'N/A')),
                    e((string)($txn->disbursement_error ?? '')),
                    e(json_encode($meta, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES))
                );

                $actionBtn = '';

                if (in_array($status, ['needs_review', 'processing'], true) && !empty($txn->disbursement_reference)) {
                    $actionBtn = sprintf(
                        '<button type="button" class="btn btn-xs btn-warning text-dark trigger-disbursement-action" '
                        . 'data-url="%s" data-title="Reconcile Disbursement Status?" '
                        . 'data-text="This will query SafeHaven /transfers/status for %s without re-sending money.">'
                        . '<i class="uil-sync"></i> Reconcile</button>',
                        route('user.disbursements.reconcile', $txn->id),
                        e($txn->disbursement_reference)
                    );
                } elseif ($status === 'failed' || ($status === 'processing' && empty($txn->disbursement_reference))) {
                    $actionBtn = sprintf(
                        '<button type="button" class="btn btn-xs btn-danger trigger-disbursement-action" '
                        . 'data-url="%s" data-title="Retry User Disbursement?" '
                        . 'data-text="This will transfer ₦%s from the platform revenue account to the user\'s SafeHaven account.">'
                        . '<i class="uil-redo"></i> Retry Payout</button>',
                        route('user.disbursements.retry', $txn->id),
                        number_format((float)$amount, 2)
                    );
                }

                return "<div class='d-flex gap-1'>{$inspectBtn} {$actionBtn}</div>";
            })
            ->filterColumn('user_info', function ($query, $keyword) {
                $query->whereHas('user', function ($q) use ($keyword) {
                    $q->whereRaw("CONCAT(first_name, ' ', last_name) like ?", ["%{$keyword}%"])
                        ->orWhere('email', 'like', "%{$keyword}%");
                });
            })
            ->filterColumn('id', function ($query, $keyword) {
                $id = str_ireplace('#TX-', '', $keyword);
                $query->where('id', 'like', "%{$id}%");
            })
            ->rawColumns(['user_info', 'service_info', 'amount_breakdown', 'accounts_info', 'disbursement_status_badge', 'actions'])
            ->make(true);
    }

    /**
     * Bulk reconcile all needs_review or processing disbursements older than 5 minutes.
     */
    public function reconcileBulk()
    {
        $admin = Auth::user();

        $pendingIds = $this->activeDisbursementQuery()
            ->whereIn('disbursement_status', ['needs_review', 'processing'])
            ->whereNotNull('disbursement_reference')
            ->where('updated_at', '<=', now()->subMinutes(5))
            ->pluck('id');

        if ($pendingIds->isEmpty()) {
            return back()->with('info', 'No eligible pending disbursements older than 5 minutes found.');
        }

        $completed = 0;
        $stillOpen = 0;

        foreach ($pendingIds as $txId) {
            $res = $this->disbursementService->reconcile((int)$txId);
            if (($res['success'] ?? false) || ($res['status'] ?? '') === 'completed') {
                $completed++;
            } else {
                $stillOpen++;
            }
        }

        ReconcileLogger::log("[ADMIN-DISBURSE-BULK-RECONCILE] Admin #{$admin?->id} ran bulk reconciliation.", [
            'admin_id' => $admin?->id,
            'total' => $pendingIds->count(),
            'completed' => $completed,
            'stillOpen' => $stillOpen,
        ]);

        return back()->with('success', "Bulk reconciliation finished: {$completed} confirmed completed, {$stillOpen} still awaiting resolution.");
    }

    /**
     * Query SafeHaven /transfers/status for a single needs_review/processing disbursement.
     */
    public function reconcileDisbursement(int $id)
    {
        $admin = Auth::user();
        $row = TransactionLog::findOrFail($id);

        if ($row->disbursement_status === 'skipped' || $row->disbursement_status === null) {
            return back()->with('error', "Transaction #{$id} is marked as skipped and ineligible for disbursement.");
        }

        $this->appendAdminAuditMeta($row, 'admin_reconcile_disbursement', $admin?->id);

        $serviceType = (string)($row->service_type ?? $row->category ?? 'payment');
        $result = $this->disbursementService->reconcile($id, $serviceType);

        ReconcileLogger::log("[ADMIN-DISBURSE-RECONCILE] Admin #{$admin?->id} reconciled TX #{$id}.", [
            'admin_id' => $admin?->id,
            'result' => $result,
        ]);

        if (($result['success'] ?? false) || ($result['status'] ?? '') === 'completed') {
            return back()->with('success', $result['message'] ?? "Disbursement #{$id} reconciled and marked completed.");
        }

        return back()->with('warning', $result['message'] ?? 'Reconciliation outcome: ' . ($result['status'] ?? 'unknown'));
    }

    /**
     * Replay a failed disbursement.
     */
    public function retryDisbursement(int $id)
    {
        $admin = Auth::user();
        $row = TransactionLog::findOrFail($id);

        if ($row->disbursement_status === 'skipped' || $row->disbursement_status === null) {
            return back()->with('error', "Transaction #{$id} is marked as skipped and ineligible for disbursement.");
        }

        $this->appendAdminAuditMeta($row, 'admin_retry_disbursement', $admin?->id);

        $serviceType = (string)($row->service_type ?? $row->category ?? 'payment');
        $amount = bcadd((string)($row->amount ?? '0'), '0', 2);

        $result = $this->disbursementService->retryFailedDisbursement($id, $amount, $serviceType);

        ReconcileLogger::log("[ADMIN-DISBURSE-RETRY] Admin #{$admin?->id} retried disbursement for TX #{$id}.", [
            'admin_id' => $admin?->id,
            'amount' => $amount,
            'result' => $result,
        ]);

        if (($result['success'] ?? false) || ($result['status'] ?? '') === 'completed') {
            return back()->with('success', $result['message'] ?? "Disbursement for TX #{$id} completed successfully.");
        }

        return back()->with('error', $result['message'] ?? 'Disbursement retry did not complete: ' . ($result['status'] ?? 'failed'));
    }

    /**
     * Server-side DataTables feed for Disbursement Financial Discrepancies.
     */
    public function discrepanciesData(Request $request)
    {
        $query = FinancialDiscrepancy::with(['user', 'transaction'])
            ->whereIn('discrepancy_type', self::DISBURSEMENT_DISCREPANCY_TYPES)
            ->select('financial_discrepancies.*');

        if ($status = $request->input('discrepancy_status')) {
            $query->where('status', $status);
        }

        return datatables()->eloquent($query)
            ->editColumn('id', fn($row) => '#DISC-' . $row->id)
            ->addColumn('user_info', function ($row) {
                $name = e(($row->user->first_name ?? 'N/A') . ' ' . ($row->user->last_name ?? ''));
                $email = e($row->user->email ?? 'N/A');

                return "<strong>{$name}</strong><br><small class='text-muted'>{$email}</small>";
            })
            ->addColumn('type_formatted', function ($row) {
                $label = ucwords(str_replace('_', ' ', (string)$row->discrepancy_type));
                return "<span class='badge bg-soft-danger text-danger'>{$label}</span>";
            })
            ->addColumn('amounts_comparison', function ($row) {
                $req = number_format((float)($row->required_amount ?? 0), 2);
                return "<strong>Disbursement Amount:</strong> ₦{$req}";
            })
            ->addColumn('reference_info', function ($row) {
                $tx = $row->transaction_log_id ? "#TX-{$row->transaction_log_id}" : 'N/A';
                $ref = e((string)($row->sweep_reference ?? '—'));
                $va = e((string)($row->virtual_account_number ?? '—'));

                return "<small class='d-block'><strong>TX:</strong> {$tx} | <strong>User VA:</strong> {$va}</small>"
                    . "<small class='text-muted'>Disburse Ref: {$ref}</small>";
            })
            ->addColumn('status_badge', function ($row) {
                return $row->status === 'open'
                    ? '<span class="badge bg-danger">Open</span>'
                    : '<span class="badge bg-success">Resolved</span>';
            })
            ->editColumn('created_at', fn($row) => $row->created_at?->format('Y-m-d H:i:s') ?? '—')
            ->addColumn('actions', function ($row) {
                if ($row->status !== 'open') {
                    $note = e((string)($row->resolution_note ?? $row->resolution_notes ?? 'Resolved by admin'));
                    return "<small class='text-muted' title='{$note}'><i class='uil-check-circle text-success'></i> {$note}</small>";
                }

                return sprintf(
                    '<button type="button" class="btn btn-xs btn-success open-resolve-modal" '
                    . 'data-id="%d" data-user="%s" data-error="%s">'
                    . '<i class="uil-check"></i> Mark Resolved</button>',
                    $row->id,
                    e(($row->user->first_name ?? '') . ' ' . ($row->user->last_name ?? '')),
                    e((string)($row->provider_error_message ?? $row->error_message ?? 'No error details'))
                );
            })
            ->filterColumn('user_info', function ($query, $keyword) {
                $query->whereHas('user', function ($q) use ($keyword) {
                    $q->whereRaw("CONCAT(first_name, ' ', last_name) like ?", ["%{$keyword}%"])
                        ->orWhere('email', 'like', "%{$keyword}%");
                });
            })
            ->rawColumns(['user_info', 'type_formatted', 'amounts_comparison', 'reference_info', 'status_badge', 'actions'])
            ->make(true);
    }

    /**
     * Resolve an open disbursement discrepancy.
     */
    public function resolveDiscrepancy(Request $request, int $id)
    {
        $validated = $request->validate([
            'resolution_note' => 'required|string|min:5|max:500',
        ]);

        $admin = Auth::user();
        $discrepancy = FinancialDiscrepancy::findOrFail($id);

        if ($discrepancy->status !== 'open') {
            return back()->with('error', 'This discrepancy is already resolved.');
        }

        $discrepancy->update([
            'status' => 'resolved',
            'resolved_by' => $admin?->id,
            'resolved_at' => now(),
            'resolution_note' => trim($validated['resolution_note']),
        ]);

        ReconcileLogger::log("[ADMIN-DISBURSE-DISCREPANCY-RESOLVED] Admin #{$admin?->id} resolved discrepancy #{$id}.", [
            'admin_id' => $admin?->id,
            'discrepancy_id' => $id,
            'user_id' => $discrepancy->user_id,
            'resolution_note' => $validated['resolution_note'],
        ]);

        return back()->with('success', "Discrepancy #DISC-{$id} marked as resolved.");
    }

    /**
     * Render User Disbursement Analytics & Reports Dashboard (excludes 'skipped').
     */
    public function analytics(Request $request)
    {
        $filterType = $request->input('filter_type', 'month');
        $selectedService = $request->input('service', 'all');

        [$startDate, $endDate] = $this->resolveDateBoundaries($filterType, $request);

        $availableServices = $this->activeDisbursementQuery()
            ->selectRaw('DISTINCT COALESCE(NULLIF(service_type, ""), category) as svc')
            ->whereNotNull('service_type')
            ->pluck('svc')
            ->filter()
            ->values()
            ->all();

        $baseQuery = $this->activeDisbursementQuery()
            ->whereBetween('created_at', [$startDate, $endDate]);

        if ($selectedService !== 'all' && $selectedService !== '') {
            $baseQuery->where(function ($q) use ($selectedService) {
                $q->where('service_type', $selectedService)
                    ->orWhere('category', $selectedService);
            });
        }

        $summary = (clone $baseQuery)
            ->selectRaw("
                COUNT(*) as total_count,
                COALESCE(SUM(CASE WHEN disbursement_status = 'completed' THEN COALESCE(amount, 0) ELSE 0 END), 0) as total_disbursed_volume,
                COALESCE(SUM(CASE WHEN disbursement_status = 'completed' THEN COALESCE(charges, 0) ELSE 0 END), 0) as total_retained_fees,
                SUM(CASE WHEN disbursement_status = 'completed' THEN 1 ELSE 0 END) as completed_count,
                SUM(CASE WHEN disbursement_status = 'failed' THEN 1 ELSE 0 END) as failed_count,
                SUM(CASE WHEN disbursement_status = 'needs_review' THEN 1 ELSE 0 END) as needs_review_count
            ")
            ->first();

        return view('dashboard.user_disbursements.analytics', [
            'summary' => $summary,
            'availableServices' => $availableServices,
            'selectedService' => $selectedService,
            'filterType' => $filterType,
            'startDate' => $startDate->toDateString(),
            'endDate' => $endDate->toDateString(),
        ]);
    }

    /**
     * Server-side DataTables feed for Filtered User Disbursement Analytics (excludes 'skipped').
     */
    public function analyticsData(Request $request)
    {
        $filterType = $request->input('filter_type', 'month');
        $selectedService = $request->input('service', 'all');

        [$startDate, $endDate] = $this->resolveDateBoundaries($filterType, $request);

        $query = $this->activeDisbursementQuery()
            ->with(['user'])
            ->whereBetween('created_at', [$startDate, $endDate])
            ->select('transaction_logs.*');

        if ($selectedService !== 'all' && $selectedService !== '') {
            $query->where(function ($q) use ($selectedService) {
                $q->where('service_type', $selectedService)
                    ->orWhere('category', $selectedService);
            });
        }

        return datatables()->eloquent($query)
            ->editColumn('id', fn($txn) => '#TX-' . $txn->id)
            ->addColumn('user_info', function ($txn) {
                $name = e(($txn->user->first_name ?? 'N/A') . ' ' . ($txn->user->last_name ?? ''));
                $email = e($txn->user->email ?? 'N/A');
                return "<strong>{$name}</strong><br><small class='text-muted'>{$email}</small>";
            })
            ->addColumn('service_info', function ($txn) {
                $service = e(strtoupper((string)($txn->service_type ?? $txn->category ?? 'CREDIT')));
                $ref = e((string)($txn->disbursement_reference ?? $txn->reference ?? '—'));
                return "<span class='badge bg-soft-primary text-primary'>{$service}</span><br><small class='text-muted'>{$ref}</small>";
            })
            ->addColumn('amount_breakdown', function ($txn) {
                $amount = bcadd((string)($txn->amount ?? '0'), '0', 2);
                $charges = bcadd((string)($txn->charges ?? '0'), '0', 2);

                return "<strong>₦" . number_format((float)$amount, 2) . "</strong>"
                    . "<br><small class='text-muted'>Retained Fee: ₦" . number_format((float)$charges, 2) . "</small>";
            })
            ->addColumn('disbursement_status_badge', function ($txn) {
                $status = $txn->disbursement_status ?? 'unknown';
                [$color, $label] = match ($status) {
                    'completed' => ['success', 'Completed'],
                    'processing' => ['info text-dark', 'Processing'],
                    'needs_review' => ['warning text-dark', 'Needs Review'],
                    'failed' => ['danger', 'Failed'],
                    default => ['dark', ucfirst($status)],
                };
                return "<span class='badge bg-{$color}'>{$label}</span>";
            })
            ->editColumn('created_at', fn($txn) => $txn->created_at?->format('Y-m-d H:i:s') ?? '—')
            ->filterColumn('user_info', function ($query, $keyword) {
                $query->whereHas('user', function ($q) use ($keyword) {
                    $q->whereRaw("CONCAT(first_name, ' ', last_name) like ?", ["%{$keyword}%"])
                        ->orWhere('email', 'like', "%{$keyword}%");
                });
            })
            ->filterColumn('id', function ($query, $keyword) {
                $id = str_ireplace('#TX-', '', $keyword);
                $query->where('id', 'like', "%{$id}%");
            })
            ->rawColumns(['user_info', 'service_info', 'amount_breakdown', 'disbursement_status_badge'])
            ->make(true);
    }

    private function appendAdminAuditMeta(TransactionLog $row, string $action, ?int $adminId): void
    {
        $meta = is_array($row->disbursement_meta)
            ? $row->disbursement_meta
            : (json_decode((string)$row->disbursement_meta, true) ?? []);

        $trail = is_array($meta['admin_audit_trail'] ?? null) ? $meta['admin_audit_trail'] : [];
        $trail[] = [
            'action' => $action,
            'admin_id' => $adminId,
            'timestamp' => now()->toISOString(),
        ];

        $meta['admin_audit_trail'] = $trail;

        $row->update(['disbursement_meta' => $meta]);
    }


    private function resolveDateBoundaries(string $type, Request $request): array
    {
        return match ($type) {
            'day' => [
                Carbon::parse($request->input('date', now()))->startOfDay(),
                Carbon::parse($request->input('date', now()))->endOfDay(),
            ],
            'year' => [
                Carbon::create((int)$request->input('year', now()->year), 1, 1)->startOfYear(),
                Carbon::create((int)$request->input('year', now()->year), 1, 1)->endOfYear(),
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
}
