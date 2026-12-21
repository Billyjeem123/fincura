<?php

namespace App\Http\Controllers\v1\Admin;

use App\Http\Controllers\Controller;
use App\Models\MigrationRefunds;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class MigrationRefundsController extends Controller
{
    public function index()
    {
        $migrationQuery = DB::table('transaction_logs')
            ->where('category', 'initial_balance_migration');

        $refunded_count = (clone $migrationQuery)
            ->where('status', 'successful')
            ->count();

        $pending_refunds_count = MigrationRefunds::where('status', 'pending')
            ->distinct('user_id')
            ->count('user_id');

        $pending_refunds_amount = (float) MigrationRefunds::where('status', 'pending')
            ->sum('amount');

        $restricted_count = User::where('is_account_restricted', 1)
            ->count();

        $total_migrated_amount = (clone $migrationQuery)
            ->where('status', 'successful')
            ->sum('amount');

        return view('dashboard.transactions.migration_refunds', compact(
            'refunded_count',
            'pending_refunds_count',
            'pending_refunds_amount',
            'restricted_count',
            'total_migrated_amount'
        ));
    }

    public function getMigrationUsersData(Request $request)
    {
        if (!$request->ajax()) {
            return response()->json(['message' => 'Invalid request.'], 400);
        }

        $query = DB::table('transaction_logs')
            ->leftJoin('users', 'users.id', '=', 'transaction_logs.user_id')
            ->leftJoin('migration_refunds', 'migration_refunds.nomba_ref', '=', 'transaction_logs.transaction_reference')
            ->where('transaction_logs.category', 'initial_balance_migration')
            ->select([
                'transaction_logs.id',
                'transaction_logs.user_id',
                'transaction_logs.amount',
                'transaction_logs.status',
                'transaction_logs.created_at',
                'transaction_logs.transaction_reference',
                'users.first_name',
                'users.last_name',
                'users.email',
                'users.is_ban',
                'users.is_account_restricted',
                'users.has_received_migration_transfer',
                'migration_refunds.status as refund_queue_status',
            ]);

        $statusFilter = trim((string) $request->input('status_filter', 'all'));
        if ($statusFilter === 'pending_refunds') {
            $query->where(function ($q) {
                $q->where('migration_refunds.status', 'pending')
                    ->orWhereIn('transaction_logs.status', ['pending', 'processing']);
            });
        } elseif (in_array($statusFilter, ['successful', 'failed', 'pending', 'processing', 'skipped'], true)) {
            $query->where('transaction_logs.status', $statusFilter);
        }

        if ($request->filled('start_date')) {
            $query->whereDate(
                'transaction_logs.created_at',
                '>=',
                $request->start_date
            );
        }

        if ($request->filled('end_date')) {
            $query->whereDate(
                'transaction_logs.created_at',
                '<=',
                $request->end_date
            );
        }

        return datatables()->of($query)
            ->addColumn('user_id', function ($row) {
                return '#USR' . str_pad((string) $row->user_id, 3, '0', STR_PAD_LEFT);
            })
            ->addColumn('name', function ($row) {
                if (!$row->user_id) {
                    return 'Unknown User';
                }

                return '<strong>' .
                    e($row->first_name . ' ' . $row->last_name) .
                    '</strong><br><small class="text-muted">' .
                    e($row->email) .
                    '</small>';
            })
            ->addColumn('transfer_status', function ($row) {
                $status = strtolower((string) $row->status);
                $badges = [
                    'successful' => ['bg-success', 'fa-check-circle', 'Successful'],
                    'pending'    => ['bg-warning text-dark', 'fa-clock', 'Pending'],
                    'processing' => ['bg-info text-dark', 'fa-spinner', 'Processing'],
                    'failed'     => ['bg-danger', 'fa-times-circle', 'Failed'],
                    'skipped'    => ['bg-secondary', 'fa-minus-circle', 'Skipped'],
                ];

                [$badgeClass, $icon, $label] = $badges[$status] ?? ['bg-secondary', 'fa-question-circle', ucfirst($status)];

                $html = '<span class="badge ' . $badgeClass . ' px-2 py-1">'
                    . '<i class="fas ' . $icon . ' me-1"></i>' . e($label) . '</span>';

                if ($status === 'failed') {
                    if ($row->refund_queue_status === 'pending' && !$row->has_received_migration_transfer) {
                        $html .= ' <span class="badge bg-warning text-dark px-2 py-1">Pending Refund</span>';
                    } elseif ($row->refund_queue_status === 'completed' || $row->has_received_migration_transfer) {
                        $html .= ' <span class="badge bg-success bg-opacity-75 px-2 py-1">Retried &amp; Settled</span>';
                    }
                }

                return $html;
            })
            ->addColumn('account_status', function ($row) {
                if (!$row->user_id) {
                    return 'N/A';
                }

                if ($row->is_ban) {
                    return '<span class="badge bg-danger">Banned</span>';
                }

                if ($row->is_account_restricted) {
                    return '<span class="badge bg-warning text-dark">Restricted</span>';
                }

                return '<span class="badge bg-info">Active</span>';
            })
            ->addColumn('amount', function ($row) {
                return '₦' . number_format((float) $row->amount, 2);
            })
            ->addColumn('date', function ($row) {
                return $row->created_at
                    ? date('d/m/Y H:i', strtotime($row->created_at))
                    : 'N/A';
            })
            ->rawColumns([
                'name',
                'transfer_status',
                'account_status',
                'amount',
            ])
            ->make(true);
    }
}
