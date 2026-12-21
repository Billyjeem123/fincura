<?php

namespace App\Http\Controllers\v1\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdminActivityLog;
use App\Models\RestrictedUsers;
use App\Models\RestrictedUsersBalance;
use App\Models\RestrictedTransactionLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Yajra\DataTables\Facades\DataTables;

class RestrictedUserController extends Controller
{
    public function index()
    {
        AdminActivityLog::track('Restricted Users', 'Viewed restricted users index');
        return view('dashboard.restricted_users.index');
    }

    public function getData(Request $request)
    {
        $query = RestrictedUsers::query()->with('restricted_wallet');

        return DataTables::of($query)
            ->addIndexColumn()
            ->addColumn('user_info', function ($row) {
                $name = trim("{$row->first_name} {$row->last_name}") ?: 'N/A';
                return "<div>
                    <strong class='text-dark'>{$name}</strong><br>
                    <small class='text-muted'>{$row->email} | {$row->phone}</small>
                </div>";
            })
            ->addColumn('balance', function ($row) {
                $balance = $row->restricted_wallet->amount ?? 0.00;
                return '<span class="fw-bold text-danger">₦' . number_format($balance, 2) . '</span>';
            })
            ->addColumn('status_badge', function ($row) {
                $badge = $row->is_ban ? 'bg-danger' : 'bg-warning';
                $status = $row->is_ban ? 'BANNED' : 'RESTRICTED';
                return '<span class="badge ' . $badge . ' px-3 py-1">' . $status . '</span>';
            })
            ->addColumn('date', function ($row) {
                return $row->created_at ? $row->created_at->format('d/m/Y H:i') : 'N/A';
            })
            ->addColumn('action', function ($row) {
                return '<div class="btn-group" role="group">
                    <a href="' . route('admin.restricted-users.details', $row->id) . '" class="btn btn-sm btn-info text-white me-1" title="View Details & Transactions">
                        <i class="uil-eye"></i> Details
                    </a>
                    <button class="btn btn-sm btn-success migrate-user-btn" data-id="' . $row->id . '" title="Migrate to Active">
                        <i class="uil-check-circle"></i> Migrate
                    </button>
                </div>';
            })
            ->rawColumns(['user_info', 'balance', 'status_badge', 'action'])
            ->make(true);
    }

    /**
     * Show User Details card and paginated logs table below it.
     */
    public function details($id)
    {
        $user = RestrictedUsers::with('restricted_wallet')->findOrFail($id);
        AdminActivityLog::track('Restricted Users', "Viewed details and logs for restricted user ID: {$id}");

        return view('dashboard.restricted_users.details', compact('user'));
    }

    public function getTransactionsData(Request $request, $id)
    {
        $query = RestrictedTransactionLog::where('restricted_user_id', $id);

        return DataTables::of($query)
            ->addIndexColumn()
            ->addColumn('amount_formatted', function ($row) {
                $color = $row->type === 'credit' ? 'text-success' : 'text-danger';
                $prefix = $row->type === 'credit' ? '+' : '-';
                return '<span class="fw-bold ' . $color . '">' . $prefix . '₦' . number_format($row->amount, 2) . '</span>';
            })
            ->addColumn('status_badge', function ($row) {
                $status = strtolower($row->status);
                $badge = match ($status) {
                    'successful', 'success', 'completed' => 'bg-success',
                    'failed', 'cancelled' => 'bg-danger',
                    default => 'bg-warning',
                };
                return '<span class="badge ' . $badge . '">' . strtoupper($status) . '</span>';
            })
            ->addColumn('date', function ($row) {
                return $row->created_at ? $row->created_at->format('d/m/Y H:i') : 'N/A';
            })
            ->rawColumns(['amount_formatted', 'status_badge'])
            ->make(true);
    }


    /**
     * 1-Click Migration Action: Moves restricted user, wallet, & logs back to live tables.
     */
    public function migrateUser($id)
    {
        DB::beginTransaction();
        try {
            $restrictedUser = RestrictedUsers::with('restricted_wallet')->findOrFail($id);

            DB::table('users')->insert([
                'id' => $restrictedUser->id,
                'first_name' => $restrictedUser->first_name,
                'last_name' => $restrictedUser->last_name,
                'maiden' => $restrictedUser->maiden,
                'email' => $restrictedUser->email,
                'image' => $restrictedUser->image,
                'email_verified_at' => $restrictedUser->email_verified_at,
                'password' => $restrictedUser->password,
                'phone' => $restrictedUser->phone,
                'pin' => $restrictedUser->pin,
                'referral_code' => $restrictedUser->referral_code,
                'username' => $restrictedUser->username,
                'role' => $restrictedUser->role,
                'kyc_status' => $restrictedUser->kyc_status,
                'kyc_type' => $restrictedUser->kyc_type,
                'account_level' => $restrictedUser->account_level,
                'is_account_restricted' => 0,
                'is_ban' => 0,
                'view' => $restrictedUser->view,
                'remember_token' => $restrictedUser->remember_token,
                'created_at' => $restrictedUser->created_at,
                'updated_at' => now(),
            ]);

            $walletAmount = $restrictedUser->restricted_wallet->amount ?? 0.00;
            $walletId = DB::table('wallets')->insertGetId([
                'user_id' => $restrictedUser->id,
                'amount' => $walletAmount,
                'status' => 'active',
                'created_at' => $restrictedUser->restricted_wallet->created_at ?? now(),
                'updated_at' => now(),
            ]);

            $restrictedLogs = RestrictedTransactionLog::where('restricted_user_id', $restrictedUser->id)->get();
            foreach ($restrictedLogs as $log) {

                // 🛡️ Fix: Safely encode array payload into a JSON string to prevent array-to-string conversion errors
                $sanitizedPayload = \App\Models\TransactionLog::stripSensitiveData($log->payload);
                $payloadString = is_array($sanitizedPayload)
                    ? json_encode($sanitizedPayload)
                    : $sanitizedPayload;

                DB::table('transaction_logs')->insert([
                    'id' => $log->id,
                    'transaction_reference' => $log->transaction_reference,
                    'vtpass_transaction_id' => $log->vtpass_transaction_id,
                    'user_id' => $restrictedUser->id,
                    'wallet_id' => $walletId,
                    'type' => $log->type,
                    'amount' => $log->amount,
                    'charges' => $log->charges,
                    'amount_before' => $log->amount_before,
                    'amount_after' => $log->amount_after,
                    'payload' => $payloadString, // 👈 Used string version here
                    'description' => $log->description,
                    'image' => $log->image,
                    'status' => $log->status,
                    'provider' => $log->provider,
                    'channel' => $log->channel,
                    'category' => $log->category,
                    'idempotency_key' => $log->idempotency_key,
                    'service_type' => $log->service_type,
                    'fee_sweep_status' => $log->fee_sweep_status,
                    'created_at' => $log->created_at,
                    'updated_at' => $log->updated_at,
                ]);
            }

            // Cleanup restricted tables (using 'user_id' matching the migration schema)
            RestrictedUsersBalance::where('restricted_user_id', $restrictedUser->id)->delete();
            RestrictedTransactionLog::where('restricted_user_id', $restrictedUser->id)->delete();
            $restrictedUser->delete();

            DB::commit();

            AdminActivityLog::track('Restricted Users', "Successfully migrated restricted user ID: {$id} back to active tables.");
            return response()->json(['success' => true, 'message' => 'User and associated records successfully migrated to active status!']);

        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json(['success' => false, 'message' => 'Migration failed: ' . $e->getMessage()], 500);
        }
    }
}
