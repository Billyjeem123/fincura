<?php

namespace App\Http\Controllers\v1\Admin;

use App\Http\Controllers\Controller;
use App\Models\TransactionLog;
use App\Models\UsdtTransaction;
use Illuminate\Http\Request;
use Yajra\DataTables\Facades\DataTables;


class FxConversionManagementController extends Controller
{
    public function index()
    {
        // 1. Calculate Summary Metrics
        $stats = [
            'total_usdt_sold'     => UsdtTransaction::where('action', 'convert_to_ngn')->sum('amount'),
            'total_ngn_payout'    => TransactionLog::where('service_type', 'conversion')->where('type', 'credit')->sum('amount'),
            'total_ngn_bought'    => TransactionLog::where('service_type', 'conversion')->where('type', 'debit')->sum('amount'),
            'total_usdt_credited' => UsdtTransaction::where('action', 'convert_from_ngn')->sum('amount'),
            'total_fx_revenue'    => TransactionLog::where('service_type', 'fee_sweep')->where('description', 'like', '%FX%')->sum('amount'),
            'total_count'         => TransactionLog::where('service_type', 'conversion')->count(),
        ];

        return view('dashboard.conversions.index', compact('stats'));
    }

    public function getData(Request $request)
    {
        // Query conversion logs joining with user details
        $query = TransactionLog::query()
            ->leftJoin('users', 'transaction_logs.user_id', '=', 'users.id')
            ->where('transaction_logs.service_type', 'conversion')
            ->select(
                'transaction_logs.*',
                'users.first_name',
                'users.last_name',
                'users.email',
                'users.phone'
            )
            ->orderBy('transaction_logs.created_at', 'DESC');

        return DataTables::of($query)
            ->addIndexColumn()
            ->addColumn('customer', function ($row) {
                $name = trim("{$row->first_name} {$row->last_name}") ?: 'N/A';
                return "<div>
                            <strong class='text-dark'>{$name}</strong><br>
                            <small class='text-muted'>{$row->email}</small>
                        </div>";
            })
            ->addColumn('direction', function ($row) {
                if ($row->type === 'credit') {
                    return '<span class="badge bg-soft-success text-success px-2 py-1"><i class="uil-arrow-down-left me-1"></i> USDT → NGN (Sale)</span>';
                }
                return '<span class="badge bg-soft-primary text-primary px-2 py-1"><i class="uil-arrow-up-right me-1"></i> NGN → USDT (Purchase)</span>';
            })
            ->addColumn('amount_debited', function ($row) {
                $payload = is_string($row->payload) ? json_decode($row->payload, true) : ($row->payload ?? []);

                if ($row->type === 'credit') {
                    // USDT -> NGN: User debited USDT
                    $usdt = $payload['usdt_amount'] ?? '0.00';
                    return '<strong class="text-danger">$' . number_format((float)$usdt, 2) . ' USDT</strong>';
                }
                // NGN -> USDT: User debited NGN
                return '<strong class="text-danger">₦' . number_format($row->amount, 2) . '</strong>';
            })
            ->addColumn('amount_credited', function ($row) {
                $payload = is_string($row->payload) ? json_decode($row->payload, true) : ($row->payload ?? []);

                if ($row->type === 'credit') {
                    // USDT -> NGN: User credited NGN
                    return '<strong class="text-success">₦' . number_format($row->amount, 2) . '</strong>';
                }
                // NGN -> USDT: User credited USDT
                $usdt = $payload['usdt_amount'] ?? ($payload['converted_usdt'] ?? '0.00');
                return '<strong class="text-success">$' . number_format((float)$usdt, 2) . ' USDT</strong>';
            })
            ->addColumn('wallet_impact', function ($row) {
                return "<small class='d-block text-muted'>Before: ₦" . number_format($row->amount_before, 2) . "</small>
                        <small class='d-block text-dark fw-bold'>After: ₦" . number_format($row->amount_after, 2) . "</small>";
            })
            ->addColumn('status', function ($row) {
                $status = strtolower($row->status);
                $badge = match ($status) {
                    'success', 'completed' => 'bg-success',
                    'failed' => 'bg-danger',
                    default => 'bg-warning',
                };
                return '<span class="badge ' . $badge . ' px-3 py-1">' . strtoupper($status) . '</span>';
            })
            ->addColumn('date', function ($row) {
                return $row->created_at ? date('d/m/Y H:i', strtotime($row->created_at)) : 'N/A';
            })
            ->rawColumns(['customer', 'direction', 'amount_debited', 'amount_credited', 'wallet_impact', 'status'])
            ->make(true);
    }
}
