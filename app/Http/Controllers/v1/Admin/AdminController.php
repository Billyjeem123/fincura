<?php

namespace App\Http\Controllers\v1\Admin;

use App\Helpers\FraudLogger;
use App\Http\Controllers\Controller;
use App\Http\Requests\createUserAdmin;
use App\Http\Requests\GlobalRequest;
use App\Http\Requests\PreferredProviderRequest;
use App\Models\Admin;
use App\Models\AdminActivityLog;
use App\Models\AdminRole;
use App\Models\Announcement;
use App\Models\DeliveryFee;
use App\Models\FinancialDiscrepancy;
use App\Models\FraudCheck;
use App\Models\GiftCard;
use App\Models\GiftCardCategory;
use App\Models\GiftCardList;
use App\Models\PaymentServiceCharges;
use App\Models\Settings;
use App\Models\Tier;
use App\Models\TransactionFee;
use App\Models\TransactionLog;
use App\Models\User;
use App\Models\UserActivityLog;
use App\Models\Wallet;
use App\Notifications\AccountBannedNotification;
use App\Notifications\AccountRestrictedNotification;
use App\Notifications\AdminAccountCreatedNotification;
use App\Services\SweepConstants;
use App\Services\VirtualAccountManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use function Ramsey\Uuid\v1;

class AdminController extends Controller
{
    private const SWEEPABLE_SERVICES = SweepConstants::SERVICES;


    private const DEBIT_TYPES = [
        'airtime', 'data', 'electricity', 'cable', 'betting_fund',
        'virtual_card_funding', 'international_airtime', 'flight_payment',
        'epin_payment', 'charges', 'transaction_fee', 'tv', 'jamb', 'waec',
        'wallet_transfer_out', 'external_bank_transfer', 'admin_reversal_debit',
        'sms', 'broadband', 'virtual_card_topup_fee', 'in_app_transfer_debit', 'pending'

    ];

    private const CREDIT_TYPES = [
        'deposit', 'gift_card', 'wallet_transfer_in', 'virtual_card_withdrawal',
        'referral', 'external_bank_deposit', 'refund', 'top_up',
        'admin_reversal_credit', 'in_app_transfer_credit', 'giftcard', 'crypto_exchange', 'crypto_sell', 'manual_reconciliation_credit'
    ];

    #   If admin_reversal can be both, handle it separately
    private const REVERSAL_TYPES = [
        'admin_reversal',
        'refund',
    ];

    public function index(Request $request)
    {
        $user = auth('admin')->user();
        $currApp = config('app.name');

        // User Stats
        $totalUsers = User::count();
        $usersRegisteredToday = User::registeredTodayCount();

        // Financial Flow
        $cashInFlow = TransactionLog::totalCashInflow();
        $totalDebit = TransactionLog::totalCashOutflow();
        $referralSpent = TransactionLog::totalReferralCredits();
        $netBalance = $cashInFlow - $totalDebit;

        // Daily Activity Stats
        $successfulTransfers = TransactionLog::countSuccessfulBankTransfersToday();
        $failedTransfers = TransactionLog::countFailedBankTransfersToday();
        $failedTransferRefunds = TransactionLog::countFailedTransferRefundsToday();
        $todaySuccessfulBillTransaction = TransactionLog::countSuccessfulBillTransactionsToday();

        // Revenue Sweep & Settlement Stats (Only computed if revenue views are enabled & user has permission)
        $revenueStats = [
            'total_swept_today' => 0,
            'unsettled_exposure' => 0,
            'open_discrepancies_count' => 0,
        ];

        $canViewRevenues = $user->hasRole(['super-admin', 'developer']) || $user->hasAnyPermission(['view revenues']);
        $isRevenueActive = !in_array($currApp, ['BillVault'] /* add exclusion if needed */) && $canViewRevenues;

        if ($isRevenueActive) {
            $baseSweepQuery = TransactionLog::query()
                ->where('type', 'debit')
                ->whereIn('status', ['successful', 'success'])
                ->whereIn('category', self::SWEEPABLE_SERVICES)
                ->whereNotIn('fee_sweep_status', ['skipped_auto_sweep', 'skipped_no_fee']);

            $revenueStats = [
                'total_swept_today' => (clone $baseSweepQuery)
                    ->where('fee_sweep_status', 'completed')
                    ->whereDate('fee_swept_at', today())
                    ->sum(DB::raw('COALESCE(amount, 0) + COALESCE(charges, 0)')),

                'unsettled_exposure' => (clone $baseSweepQuery)
                    ->whereIn('fee_sweep_status', ['failed', 'pending'])
                    ->sum(DB::raw('COALESCE(amount, 0) + COALESCE(charges, 0)')),

                'open_discrepancies_count' => FinancialDiscrepancy::where('status', 'open')->count(),
            ];
        }

        return view('dashboard.index', compact(
            'totalUsers',
            'usersRegisteredToday',
            'cashInFlow',
            'totalDebit',
            'referralSpent',
            'netBalance',
            'successfulTransfers',
            'failedTransfers',
            'failedTransferRefunds',
            'todaySuccessfulBillTransaction',
            'revenueStats',
            'isRevenueActive'
        ));

}

    public function checkWakanowBalance()
    {
        try {
            $flightService = new \App\Services\FlightService();

            $cachedBalance = \Illuminate\Support\Facades\Cache::get('wakanow_wallet_balance');

            if ($cachedBalance) {
                return response()->json([
                    'success' => true,
                    'message' => 'Wakanow wallet balance (cached)',
                    'balance' => $cachedBalance,
                    'cached' => true,
                ]);
            }

            $response = $flightService->walletBalance();

            if ($response['success']) {
                $balance = $response['data']['Result']['Balance'] ?? $response['data']['Balance'] ?? $response['data']['balance'] ?? 0;

                \Illuminate\Support\Facades\Cache::put('wakanow_wallet_balance', $balance, 1800);

                return response()->json([
                    'success' => true,
                    'message' => 'Wakanow wallet balance retrieved successfully',
                    'balance' => $balance,
                    'cached' => false,
                ]);
            }

            return response()->json([
                'success' => false,
                'message' => $response['message'] ?? 'Failed to fetch wallet balance',
                'balance' => 0,
            ], 400);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error: ' . $e->getMessage(),
                'balance' => 0,
            ], 500);
        }
    }


    public function userManagement()
    {
        $totalUsers     = User::count();
        $activeUsers    = User::where('is_account_restricted', false)->where('is_ban', false)->count();
        $blockedUsers   = User::banned()->count();
        $recentSignups  = User::recentSignups()->count();
        $restrictedUsers = User::restricted()->count();

        AdminActivityLog::track("User Management", "View all user management");
        return view('dashboard.user.index', compact(
            'totalUsers',
            'activeUsers',
            'blockedUsers',
            'recentSignups',
            'restrictedUsers',
        ));


    }


    public function getAllActiveUsers(Request $request)
    {
        if ($request->ajax()) {
            $query = User::select([
                'id',
                'first_name',
                'last_name',
                'email',
                'phone',
                'is_ban',
                'is_account_restricted',
                'created_at'
            ])->where('is_account_restricted', false)
                ->where('is_ban', false);


            // 2. Apply Date Filters (Ensure these match the keys in your JS 'd.start_date')
            if ($request->filled('start_date')) {
                $query->whereDate('created_at', '>=', $request->start_date);
            }

            if ($request->filled('end_date')) {
                $query->whereDate('created_at', '<=', $request->end_date);
            }





            return datatables()->of($query)
                ->addColumn('user_id', function ($user) {
                    return '#USR' . str_pad($user->id, 3, '0', STR_PAD_LEFT);
                })
                ->addColumn('name', function ($user) {
                    return [
                        'full_name' => $user->first_name . ' ' . $user->last_name,
                        'id' => $user->id
                    ];
                })
                ->addColumn('status', function ($user) {
                    if ($user->is_ban) {
                        return 'banned';
                    } elseif ($user->is_account_restricted) {
                        return 'restricted';
                    }
                    return 'active';
                })
                ->addColumn('registered', function ($user) {
                    return [
                        'formatted' => $user->created_at->format('d/m/Y'),
                        'human' => $user->created_at->diffForHumans()
                    ];
                })
                ->addColumn('actions', function ($user) {
                    return route('user.info', $user->id);
                })
                ->filterColumn('name', function($query, $keyword) {
                    $query->whereRaw("CONCAT(first_name, ' ', last_name) like ?", ["%{$keyword}%"]);
                })
                ->orderColumn('name', function ($query, $order) {
                    $query->orderBy('first_name', $order)->orderBy('last_name', $order);
                })
                ->rawColumns(['user_id', 'name', 'status', 'registered', 'actions'])
                ->make(true);
        }
    }





    public function getAllInActiveUsers(Request $request)
    {
        if ($request->ajax()) {
            $query = User::select([
                'id',
                'first_name',
                'last_name',
                'email',
                'phone',
                'is_ban',
                'is_account_restricted',
                'created_at'
            ])->where('is_account_restricted', true)
                ->Orwhere('is_ban', true);


            return datatables()->of($query)
                ->addColumn('user_id', function ($user) {
                    return '#USR' . str_pad($user->id, 3, '0', STR_PAD_LEFT);
                })
                ->addColumn('name', function ($user) {
                    return [
                        'full_name' => $user->first_name . ' ' . $user->last_name,
                        'id' => $user->id
                    ];
                })
                ->addColumn('status', function ($user) {
                    if ($user->is_ban) {
                        return 'banned';
                    } elseif ($user->is_account_restricted) {
                        return 'restricted';
                    }
                    return 'active';
                })
                ->addColumn('registered', function ($user) {
                    return [
                        'formatted' => $user->created_at->format('d/m/Y'),
                        'human' => $user->created_at->diffForHumans()
                    ];
                })
                ->addColumn('actions', function ($user) {
                    return route('user.info', $user->id);
                })
                ->filterColumn('name', function($query, $keyword) {
                    $query->whereRaw("CONCAT(first_name, ' ', last_name) like ?", ["%{$keyword}%"]);
                })
                ->orderColumn('name', function ($query, $order) {
                    $query->orderBy('first_name', $order)->orderBy('last_name', $order);
                })
                ->rawColumns(['user_id', 'name', 'status', 'registered', 'actions'])
                ->make(true);
        }
    }


    public function getUsersData(Request $request)
    {
        if ($request->ajax()) {
            $query = User::select([
                'id',
                'first_name',
                'last_name',
                'email',
                'phone',
                'is_ban',
                'is_account_restricted',
                'created_at'
            ]);#   Only select needed columns


            // Apply Date Filters
            if ($request->filled('start_date')) {
                $query->whereDate('created_at', '>=', $request->start_date);
            }

            if ($request->filled('end_date')) {
                $query->whereDate('created_at', '<=', $request->end_date);
            }

            return datatables()->of($query)
                ->addColumn('user_id', function ($user) {
                    return '#USR' . str_pad($user->id, 3, '0', STR_PAD_LEFT);
                })
                ->addColumn('name', function ($user) {
                    return [
                        'full_name' => $user->first_name . ' ' . $user->last_name,
                        'id' => $user->id
                    ];
                })
                ->addColumn('status', function ($user) {
                    if ($user->is_ban) {
                        return 'banned';
                    } elseif ($user->is_account_restricted) {
                        return 'restricted';
                    }
                    return 'active';
                })
                ->addColumn('registered', function ($user) {
                    return [
                        'formatted' => $user->created_at->format('d/m/Y'),
                        'human' => $user->created_at->diffForHumans()
                    ];
                })
                ->addColumn('actions', function ($user) {
                    return route('user.info', $user->id);
                })
                ->filterColumn('name', function($query, $keyword) {
                    $query->whereRaw("CONCAT(first_name, ' ', last_name) like ?", ["%{$keyword}%"]);
                })
                ->orderColumn('name', function ($query, $order) {
                    $query->orderBy('first_name', $order)->orderBy('last_name', $order);
                })
                ->rawColumns(['user_id', 'name', 'status', 'registered', 'actions'])
                ->make(true);
        }
    }


    public function bulkDeleteUsers(Request $request)
    {
        $validated = $request->validate([
            'ids'   => 'required|array|min:1',
            'ids.*' => 'integer|exists:users,id',
        ]);

        // Guard against an admin nuking their own account by accident
        $ids = collect($validated['ids'])->reject(fn ($id) => $id == auth()->id());

        if ($ids->isEmpty()) {
            return response()->json([
                'message' => 'No valid users to delete (you cannot delete your own account).'
            ], 422);
        }

        $count = User::whereIn('id', $ids)->delete();

        return response()->json([
            'success' => true,
            'deleted' => $count,
            'message' => "{$count} user(s) deleted successfully.",
        ]);
    }




    public function getUsersActivityLogs(Request $request)
    {
        if ($request->ajax()) {
            $query = User::select([
                'id',
                'first_name',
                'last_name',
                'email',
                'phone',
                'is_ban',
                'is_account_restricted',
                'created_at'
            ]);#   Only select needed columns

            return datatables()->of($query)
                ->addColumn('user_id', function ($user) {
                    return '#USR' . str_pad($user->id, 3, '0', STR_PAD_LEFT);
                })
                ->addColumn('name', function ($user) {
                    return [
                        'full_name' => $user->first_name . ' ' . $user->last_name,
                        'id' => $user->id
                    ];
                })
                ->addColumn('status', function ($user) {
                    if ($user->is_ban) {
                        return 'banned';
                    } elseif ($user->is_account_restricted) {
                        return 'restricted';
                    }
                    return 'active';
                })
                ->addColumn('registered', function ($user) {
                    return [
                        'formatted' => $user->created_at->format('d/m/Y'),
                        'human' => $user->created_at->diffForHumans()
                    ];
                })
                ->addColumn('actions', function ($user) {
                    return route('users.log-details', $user->id);
                })
                ->filterColumn('name', function($query, $keyword) {
                    $query->whereRaw("CONCAT(first_name, ' ', last_name) like ?", ["%{$keyword}%"]);
                })
                ->orderColumn('name', function ($query, $order) {
                    $query->orderBy('first_name', $order)->orderBy('last_name', $order);
                })
                ->rawColumns(['user_id', 'name', 'status', 'registered', 'actions'])
                ->make(true);
        }
    }



    public function getWalletsData(Request $request)
    {
        if ($request->ajax()) {
            $query = User::select('id', 'first_name', 'last_name', 'email')
                ->with(['wallet' => function($query) {
                    $query->select('user_id', 'amount', 'locked_amount', 'status');
                }])
                ->whereHas('wallet');#   Only users with wallets

            return datatables()->of($query)
                ->addColumn('user_info', function ($user) {
                    return [
                        'name' => $user->first_name . ' ' . $user->last_name,
                        'email' => $user->email
                    ];
                })
                ->addColumn('balance', function ($user) {
                    return $user->wallet ? $user->wallet->amount : 0;
                })
                ->addColumn('locked_amount', function ($user) {
                    return $user->wallet ? $user->wallet->locked_amount : 0;
                })
                ->addColumn('available_balance', function ($user) {
                    if ($user->wallet) {
                        return $user->wallet->amount - $user->wallet->locked_amount;
                    }
                    return 0;
                })
                ->addColumn('status', function ($user) {
                    return $user->wallet ? $user->wallet->status : 'inactive';
                })
                ->addColumn('actions', function ($user) {
                    return route('wallet-transactions', $user->id);
                })
                ->filterColumn('user_info', function($query, $keyword) {
                    $query->whereRaw("CONCAT(first_name, ' ', last_name, ' ', email) like ?", ["%{$keyword}%"]);
                })
                ->make(true);
        }
    }



    public function allTransactionsData(Request $request)
    {
        $query = TransactionLog::with('user:id,first_name,email')->latest();

        // 2. Apply Date Filters (Ensure these match the keys in your JS 'd.start_date')
        if ($request->filled('start_date')) {
            $query->whereDate('created_at', '>=', $request->start_date);
        }

        if ($request->filled('end_date')) {
            $query->whereDate('created_at', '<=', $request->end_date);
        }

        return datatables()->eloquent($query)
            ->addColumn('transaction_id', function ($txn) {
                return '#TXN' . str_pad($txn->id, 3, '0', STR_PAD_LEFT);
            })
            ->addColumn('user', function ($txn) {
                return [
                    'name' => $txn->user->first_name ?? 'N/A',
                    'email' => $txn->user->email ?? 'N/A',
                ];
            })
            ->addColumn('amount_formatted', function ($txn) {
                return [
                    'amount' => number_format($txn->amount, 2),
                    'before' => number_format($txn->amount_before, 2),
                    'after'  => number_format($txn->amount_after, 2),
                ];
            })
            ->addColumn('actions', function ($txn) {
                return view('dashboard.transactions.partials.actions', compact('txn'))->render();
            })
            ->rawColumns(['actions'])
            ->toJson();
    }



    public function allPendingTransactions(Request $request)
    {
        $query = TransactionLog::with('user:id,first_name,email')->where('status', 'pending')->latest();

        return datatables()->eloquent($query)
            ->addColumn('transaction_id', function ($txn) {
                return '#TXN' . str_pad($txn->id, 3, '0', STR_PAD_LEFT);
            })
            ->addColumn('user', function ($txn) {
                return [
                    'name' => $txn->user->first_name ?? 'N/A',
                    'email' => $txn->user->email ?? 'N/A',
                ];
            })
            ->addColumn('amount_formatted', function ($txn) {
                return [
                    'amount' => number_format($txn->amount, 2),
                    'before' => number_format($txn->amount_before, 2),
                    'after'  => number_format($txn->amount_after, 2),
                ];
            })
            ->addColumn('actions', function ($txn) {
                return view('dashboard.transactions.partials.actions', compact('txn'))->render();
            })
            ->rawColumns(['actions'])
            ->toJson();
    }




    public function allFailedTransactions(Request $request)
    {
        $query = TransactionLog::with('user:id,first_name,email')->where('status', 'failed')->latest();

        return datatables()->eloquent($query)
            ->addColumn('transaction_id', function ($txn) {
                return '#TXN' . str_pad($txn->id, 3, '0', STR_PAD_LEFT);
            })
            ->addColumn('user', function ($txn) {
                return [
                    'name' => $txn->user->first_name ?? 'N/A',
                    'email' => $txn->user->email ?? 'N/A',
                ];
            })
            ->addColumn('amount_formatted', function ($txn) {
                return [
                    'amount' => number_format($txn->amount, 2),
                    'before' => number_format($txn->amount_before, 2),
                    'after'  => number_format($txn->amount_after, 2),
                ];
            })
            ->addColumn('actions', function ($txn) {
                return view('dashboard.transactions.partials.actions', compact('txn'))->render();
            })
            ->rawColumns(['actions'])
            ->toJson();
    }



    public function allSuccessfulTransactions(Request $request)
    {
        $query = TransactionLog::with('user:id,first_name,email')->whereIn('status', ['success', 'successful'])->latest();

        return datatables()->eloquent($query)
            ->addColumn('transaction_id', function ($txn) {
                return '#TXN' . str_pad($txn->id, 3, '0', STR_PAD_LEFT);
            })
            ->addColumn('user', function ($txn) {
                return [
                    'name' => $txn->user->first_name ?? 'N/A',
                    'email' => $txn->user->email ?? 'N/A',
                ];
            })
            ->addColumn('amount_formatted', function ($txn) {
                return [
                    'amount' => number_format($txn->amount, 2),
                    'before' => number_format($txn->amount_before, 2),
                    'after'  => number_format($txn->amount_after, 2),
                ];
            })
            ->addColumn('actions', function ($txn) {
                return view('dashboard.transactions.partials.actions', compact('txn'))->render();
            })
            ->rawColumns(['actions'])
            ->toJson();
    }




    public function allUsersTransactions(Request $request)
    {
        $query = TransactionLog::with('user:id,first_name,email')->
            where('user_id', $request->user_id)->latest();

        return datatables()->eloquent($query)
            ->addColumn('transaction_id', function ($txn) {
                return '#TXN' . str_pad($txn->id, 3, '0', STR_PAD_LEFT);
            })
            ->addColumn('user', function ($txn) {
                return [
                    'name' => $txn->user->first_name ?? 'N/A',
                    'email' => $txn->user->email ?? 'N/A',
                ];
            })
            ->addColumn('amount_formatted', function ($txn) {
                return [
                    'amount' => number_format($txn->amount, 2),
                    'before' => number_format($txn->amount_before, 2),
                    'after'  => number_format($txn->amount_after, 2),
                ];
            })
            ->addColumn('actions', function ($txn) {
                return view('dashboard.transactions.partials.actions', compact('txn'))->render();
            })
            ->rawColumns(['actions'])
            ->toJson();
    }


    public function UserFullInformation($user_id)
    {
        $user = User::with('kyc', 'activity_logs', 'virtual_accounts', 'virtual_cards', 'wallet','usdtWallet')->find($user_id);

        if (!$user) {
            abort(404, 'User not found');
        }

        return view('dashboard.user.full-information', compact('user'));
    }





    private function getTierCounts(): array
    {
        return [
            'tier_1' => User::where('account_level', 'tier_1')->count(),
            'tier_2' => User::where('account_level', 'tier_2')->count(),
            'tier_3' => User::where('account_level', 'tier_3')->count(),
            'all_users' =>   $totalUsers = User::count()
        ];
    }




    public function activeUsers(){


        AdminActivityLog::track("User Management", "Viewed all active management");
        return view('dashboard.user.active-users');
    }
    public function suspendedUsers(){

        AdminActivityLog::track("User Management", "Viewed all suspended management");
        return view('dashboard.user.suspended-users');
    }

    public function pendingVerificationUsers(){
        return view('dashboard.user.pending-verification-users');
    }

    public function userKyc()
    {
        $tierCounts = $this->getTierCounts();

        #  Get users that have submitted KYC with their KYC data
        $usersWithKyc = User::with('kyc')
            ->whereHas('kyc') #  ensures only users with kyc records
            ->get();


        return view('dashboard.kyc.index', compact('tierCounts', 'usersWithKyc'));
    }


    public function usersInTier1()
    {
        $usersWithKyc = User::where('account_level', 'tier_1')
            ->with(['kyc' => function($query) {
                $query->where('bv_is_available', 1);
            }])
            ->get();

        AdminActivityLog::track('KYC', 'Viewed all users in Tier 1');

        return view('dashboard.kyc.tier_1', compact('usersWithKyc'));
    }



    public function usersInTier2()
    {
        $usersWithKyc = User::with('kyc')
            ->select('id', 'first_name', 'last_name', 'account_level')
            ->where('account_level', 'tier_2')
            ->whereHas('kyc')#   ensures only users with kyc
            ->get();

        AdminActivityLog::track(
            'KYC',
            'Viewed all users in Tier 2'
        );

        return view('dashboard.kyc.tier_2', compact('usersWithKyc'));
    }




    public function usersInTier3()
    {
        $usersWithKyc = User::with('kyc')
            ->select('id', 'first_name', 'last_name', 'account_level')
            ->where('account_level', 'tier_3')
            ->whereHas('kyc')#   ensures only users with kyc
            ->get();

        AdminActivityLog::track(
            'KYC',
            'Viewed all users in Tier 3'
        );


        return view('dashboard.kyc.tier_3', compact( 'usersWithKyc'));
    }

    public function userRoles(){

        $roles = Role::all();
        return view('dashboard.user.roles', compact('roles'));
    }



    public function saverole(Request $request)
    {
        $request->validate([
            'name' => 'required|string|unique:roles,name',
        ]);

        $role = AdminRole::create([
            'name' => $request->name,
           #   'guard_name' is already set to 'admin' in model
        ]);

        return redirect()
            ->back()
            ->with('success', "Role '{$role->name}' created successfully!");
    }




    public function permissions($id)
    {
        $admin = Admin::findOrFail($id);

        return response()->json([
            'permissions' => $admin->permissions
                ? json_decode($admin->permissions, true)
                : []
        ]);
    }


    public function userPermission(){
        #  Fetch all admin users with their relationships
        $admins = Admin::orderBy('created_at', 'desc')->get();


        $roles = Role::all();

        #  Fetch all available permissions (you'll need to create a Permission model or use a simple array)
        $permissions = Permission::all();
        #  Calculate statistics
        $totalUsers = $admins->count();
        $activeUsers = $admins->where('status', 'active')->count();
        $pendingUsers = $admins->where('status', 'pending')->count();
        $totalRoles = count($roles);

        return view('dashboard.user.assign-permission', compact(
            'admins',
            'roles',
            'permissions',
            'totalUsers',
            'activeUsers',
            'pendingUsers',
            'totalRoles'
        ));
    }


    public function ActivityLogs()
    {
        $metrics = UserActivityLog::metrics();
        $stats = $this->buildActivityStats($metrics);
        return view('dashboard.user.activity-logs', [
            ...$metrics,
            'stats' => $stats,
        ]);
    }

    public function adminActivityLogs($id)
    {

        $metrics = AdminActivityLog::where('user_id', $id)
            ->latest()
            ->get();


        return view('dashboard.user.admin-activity-logs', [
            'metrics' => $metrics,
        ]);
    }



    public function deleteUser($id)
    {
        $authAdmin = auth('admin')->user();
        $admin = Admin::findOrFail($id);

       #   Prevent deleting self
        if ($authAdmin->id === $admin->id) {
            return back()->with('error', 'You cannot delete your own account');
        }

       #   Prevent deleting super-admin
        if ($admin->role === 'super-admin') {
            return back()->with('error', 'You cannot delete a Super Admin user');
        }

        $admin->delete();

        return back()->with('success', 'Admin deleted successfully');
    }




    public function ActivityLogsDetails($id){

        $activityLogs = $this->getUserActivityLogs($id);
        return view('dashboard.user.activity-details', compact('activityLogs'));
    }

    private function getUserActivityLogs($userId) {
        return UserActivityLog::where('user_id', $userId)
            ->with('user')
            ->orderBy('created_at', 'desc')
            ->get();
    }



    public function allTransactions()
    {
        $stats = [
            'total_transactions' => TransactionLog::count(),
            'total_amount' => TransactionLog::sum('amount'),
            'pending_count' => TransactionLog::where('status', 'pending')->count(),
            'failed_count' => TransactionLog::where('status', 'failed')->count(),
        ];



        return view('dashboard.transactions.all-transaction', $stats);
    }

    public function saveSafeHavenSweepSettings(Request $request)
    {
        // Check if the toggle is present/checked
        $shouldSweep = $request->has('should_sweep') ? true : false;

        if ($shouldSweep) {
            $request->validate([
                'safehaven_sweep_account'   => 'required|numeric|digits:10'
            ]);
        } else {
            // Validate BOTH independent accounts when sweep is false
            $request->validate([
                'safehaven_revenue_account'        => 'required|numeric|digits:10',
                'safehaven_fee_absorption_account' => 'required|numeric|digits:10',
            ]);
        }

        try {
            DB::beginTransaction();

            Settings::set('should_sweep', $shouldSweep);

            if ($shouldSweep) {
                Settings::set('safehaven_sweep_account', $request->input('safehaven_sweep_account'));

                // Clear out independent accounts when sweep is active
                Settings::set('safehaven_revenue_account', null);
                Settings::set('safehaven_fee_absorption_account', null); // Added clean-up
                Settings::set('vtpass_revenue_account', null);
            } else {
                // Save BOTH independent accounts when sweep is inactive
                Settings::set('safehaven_revenue_account', $request->input('safehaven_revenue_account'));
                Settings::set('safehaven_fee_absorption_account', $request->input('safehaven_fee_absorption_account')); // Added save logic

                Settings::set('safehaven_sweep_account', null);
            }

            AdminActivityLog::track(
                'Settings',
                'Updated SafeHaven & VTPass Settlement Mappings'
            );

            DB::commit();
            return redirect()->back()->with('success', 'SafeHaven and VTPass settlement configurations updated successfully.');

        } catch (\Exception $e) {
            DB::rollBack();
            return redirect()->back()->with('error', 'Failed to update settlement settings: ' . $e->getMessage());
        }
    }




    public function saveNombaAccountSettings(Request $request)
    {
        $request->validate([
            'nomba_account_trigger' => 'required|in:immediate,tier_1',
        ]);

        $enableGeneration = $request->has('enable_nomba_account_generation') ? true : false;

        try {
            DB::beginTransaction();

            Settings::set('enable_nomba_account_generation', $enableGeneration);

            Settings::set('nomba_account_trigger', $request->input('nomba_account_trigger'));

            AdminActivityLog::track(
                'Settings',
                'Updated Nomba Virtual Account Provisioning Rules'
            );

            DB::commit();
            return redirect()->back()->with('success', 'Nomba account configurations updated successfully.');

        } catch (\Exception $e) {
            DB::rollBack();
            return redirect()->back()->with('error', 'Failed to update Nomba rules: ' . $e->getMessage());
        }
    }

    public function KYCConfiguration()
    {

        return view('dashboard.kyc.kyc_configuaration');

    }

    public function updateAlertEmail(Request $request)
    {
        $request->validate([
            'admin_alert_email' => ['required', 'email', 'max:255'],

        ]);

        Settings::set('admin_alert_email', $request->admin_alert_email);

        // 3. Return with success flash message
        return redirect()->back()->with('success', 'Alert Email Updated Successfully');
    }


    public function updateVirtualCardThresholdBalance(Request $request)
    {
        // Handle saving if the setting type is low_balance_threshold
        if ($request->input('setting_type') === 'low_balance_threshold') {
            $request->validate([
                'low_balance_threshold' => ['required', 'numeric', 'min:0'],
            ]);

            Settings::set('low_balance_threshold', $request->low_balance_threshold);

            return redirect()->back()->with('success', 'Low balance threshold updated successfully.');
        }

    }

        //


    private function getAllTransactionStats() {
       #   Check if this is a DataTables AJAX request
        if (request()->ajax() && request()->has('draw')) {
            return $this->getDataTablesData();
        }

       #   For initial page load, just return stats (no transactions yet)
        return [
            'transactions' => [],#   Empty - DataTables will fetch via AJAX
            'total_transactions' => TransactionLog::count(),
            'total_amount' => TransactionLog::sum('amount'),
            'pending_count' => TransactionLog::where('status', 'pending')->count(),
            'failed_count' => TransactionLog::where('status', 'failed')->count(),
        ];
    }

    private function getDataTablesData() {
        $draw = request()->get('draw');
        $start = request()->get('start', 0);
        $length = request()->get('length', 10);
        $searchValue = request()->get('search')['value'] ?? '';
        $orderColumn = request()->get('order')[0]['column'] ?? 0;
        $orderDir = request()->get('order')[0]['dir'] ?? 'desc';

       #   Column mapping for sorting
        $columns = ['id', 'user_id', 'provider', 'category', 'amount', 'type', 'status', 'created_at'];
        $orderBy = $columns[$orderColumn] ?? 'created_at';

       #   Base query
        $query = TransactionLog::select([
            'id', 'user_id', 'provider', 'category', 'amount',
            'amount_before', 'amount_after', 'type', 'status',
            'created_at', 'updated_at', 'transaction_reference',
            'channel', 'currency', 'service_type', 'description',
            'provider_response'
        ])->with(['user:id,first_name,email']);

       #   Search functionality
        if (!empty($searchValue)) {
            $query->where(function($q) use ($searchValue) {
                $q->where('transaction_reference', 'like', "%{$searchValue}%")
                    ->orWhere('provider', 'like', "%{$searchValue}%")
                    ->orWhere('category', 'like', "%{$searchValue}%")
                    ->orWhere('status', 'like', "%{$searchValue}%")
                    ->orWhereHas('user', function($q) use ($searchValue) {
                        $q->where('first_name', 'like', "%{$searchValue}%")
                            ->orWhere('email', 'like', "%{$searchValue}%");
                    });
            });
        }

       #   Get total records (before pagination)
        $totalRecords = TransactionLog::count();
        $filteredRecords = $query->count();

       #   Apply sorting and pagination
        $transactions = $query->orderBy($orderBy, $orderDir)
            ->skip($start)
            ->take($length)
            ->get();

       #   Format data for DataTables
        $data = $transactions->map(function($txn) {
            return [
                'id' => $txn->id,
                'user' => [
                    'name' => $txn->user->first_name ?? 'N/A',
                    'email' => $txn->user->email ?? 'N/A'
                ],
                'provider' => ucfirst($txn->provider ?? 'N/A'),
                'category' => ucfirst($txn->category ?? 'N/A'),
                'amount' => number_format($txn->amount, 2),
                'amount_before' => number_format($txn->amount_before, 2),
                'amount_after' => number_format($txn->amount_after, 2),
                'type' => $txn->type ?? 'N/A',
                'status' => ucfirst($txn->status),
                'created_at' => \Carbon\Carbon::parse($txn->created_at)->format('d/m/Y h:i A'),
                'updated_at' => \Carbon\Carbon::parse($txn->updated_at)->format('d/m/Y h:i A'),
                'transaction_reference' => $txn->transaction_reference,
                'channel' => $txn->channel ?? 'N/A',
                'currency' => $txn->currency,
                'service_type' => $txn->service_type ?? 'N/A',
                'description' => $txn->description ?? 'N/A',
                'provider_response' => $txn->provider_response
            ];
        });

        return response()->json([
            'draw' => intval($draw),
            'recordsTotal' => $totalRecords,
            'recordsFiltered' => $filteredRecords,
            'data' => $data
        ]);
    }


    public function getTransactionFees()
    {
        $fees = TransactionFee::orderBy('provider')
            ->orderBy('type')
            ->paginate(15);
        return view('dashboard.transactions.transaction-fee', compact('fees'));
    }

    public function getDeliveryFees()
    {
        $fees = DeliveryFee::orderBy('state', 'asc')->get();

        return view('dashboard.transactions.delivery-fee', compact('fees'));
    }


    public function getGiftCardListing()
    {
        $listing = GiftCardList::with('category')->get();
        $categories = GiftCardCategory::all();
        return view('dashboard.giftCard.giftcard-list', compact('listing', 'categories'));
    }

    public function getGiftCards()
    {
        $giftCards = GiftCard::with(['user', 'type'])
            ->when(request('status'), fn($q) => $q->where('status', request('status')))
            ->when(request('type_id'), fn($q) => $q->where('type_id', request('type_id')))
            ->when(request('country'), fn($q) => $q->where('country', 'like', '%' . request('country') . '%'))
            ->latest()
            ->paginate(20);

        return view('dashboard.giftCard.index', compact('giftCards'));
    }
    public function show($id)
    {
        $giftCard = GiftCard::with(['user', 'type'])->findOrFail($id);
        return view('dashboard.giftCard.show', compact('giftCard'));
    }





    private function getAllSuccessfulTransactions()
    {
        $baseQuery = TransactionLog::whereIn('status', ['success', 'successful']);

        return [


            'total_successful_count' => (clone $baseQuery)->count(),

            'today_successful_count' => (clone $baseQuery)
                ->whereDate('created_at', now()->toDateString())
                ->count(),

            'today_successful_amount' => (clone $baseQuery)
                ->whereDate('created_at', now()->toDateString())
                ->sum('amount'),

            'total_successful_amount' => (clone $baseQuery)->sum('amount'),
        ];
    }




    private function getAllPendingStats()
    {
        $transactions = TransactionLog::with('wallet', 'user')
            ->where('status', 'pending')
            ->latest()
            ->get();

        return [
            'transactions' => $transactions,
            'total_transactions' => $transactions->count(),
        ];
    }

    public function pendingTransactions()
    {
        $total_transactions = 0; # Or fetch from DB

        return view('dashboard.transactions.pending-transactions', [
            'total_transactions' => $total_transactions
        ]);
    }



    public function reportTransactions(){
        return view('dashboard.transactions.transactions-report');
    }

    public function walletOverview()
    {
        $total_amount_in_wallet = $this->moneyInWallet();
        $total_money_locked_in_wallet = Wallet::moneyInsideLockedWallet();
        $total_locked_amount = Wallet::totalLockedWallet();
        $usersWithWallets = $this->loadUsersWithWallets();

        return view('dashboard.wallet.wallet-report', compact(
            'total_amount_in_wallet',
            'total_money_locked_in_wallet',
            'total_locked_amount',
            'usersWithWallets',
        ));
    }

    private function loadUsersWithWallets()
    {
        return User::select('id', 'first_name', 'email')
            ->with('wallet')
            ->latest()
            ->get();
    }

    public  function moneyInWallet()
    {
        return Wallet::MoneyInsideWallet();
    }







    public function walletFund(){
        $stats = $this->getWalletFundingStatus();
        return view('dashboard.wallet.wallet-funding', compact('stats'));
    }



    private function getWalletFundingStatus()
    {
        $today = now()->startOfDay();

        # Get total internal deposit
        $walletFundingTotal = TransactionLog::where('category', 'deposit')
            ->sum('amount');

        # Get today's internal deposit
        $walletFundingToday = TransactionLog::where('category', 'deposit')
            ->where('created_at', '>=', $today)
            ->sum('amount');

        $externalFundingTotal = TransactionLog::where('category', 'external_bank_deposit')
            ->sum('amount');

        # Get today's external deposit
        $externalFundingToday = TransactionLog::where('category', 'external_bank_deposit')
            ->where('created_at', '>=', $today)
            ->sum('amount');

        # Count pending & failed
        $pendingCount = TransactionLog::where('status', 'pending')->count();
        $failedCount = TransactionLog::where('status', 'failed')->count();
        $users =  $this->loadUsersWithWallets();

        return [
            'wallet_funding_total' => $walletFundingTotal,
            'wallet_funding_today' => $walletFundingToday,
            'external_funding_total' => $externalFundingTotal,
            'external_funding_today' => $externalFundingToday,
            'pending_count' => $pendingCount,
            'failed_count' => $failedCount,
            'users' => $users,
        ];
    }




    public function walletTransactions($user_id)
    {
        $user = \App\Models\User::findOrFail($user_id);

        // Distinct category spending breakdown directly from transaction_logs
        $categoryBreakdown = \App\Models\TransactionLog::query()
            ->where('user_id', $user_id)
            ->selectRaw("
            COALESCE(NULLIF(category, ''), NULLIF(service_type, ''), 'uncategorized') as category_name,
            COUNT(*) as tx_count,
            SUM(amount) as total_amount,
            SUM(charges) as total_charges
        ")
            ->groupBy('category_name')
            ->orderByDesc('total_amount')
            ->get();

        // Full user transaction logs (newest first) with clear before/after balances
        $transactions = \App\Models\TransactionLog::query()
            ->where('user_id', $user_id)
            ->latest('id')
            ->paginate(25);

        return view('dashboard.wallet.wallet-transactions', [
            'user'              => $user,
            'user_id'           => $user_id,
            'categoryBreakdown' => $categoryBreakdown,
            'transactions'      => $transactions,
        ]);
    }

    private function getUserTransactionStats($user_id): array
    {
       #   Base query for this user
        $baseQuery = TransactionLog::where('user_id', $user_id);

       #   Totals
        $total_transactions = $baseQuery->count();
        $total_amount = $baseQuery->sum('amount');

       #   Credits
        $creditQuery = (clone $baseQuery)->whereIn('category', self::CREDIT_TYPES);
        $credit_count = $creditQuery->whereIn('status', ['success','successful'])->count();
        $credit_sum = $creditQuery->whereIn('status', ['success','successful'])->sum('amount');
        $failed_credit_count = $creditQuery->where('status','failed')->count();
        $failed_credit_sum = $creditQuery->where('status','failed')->sum('amount');

       #   Debits
        $debitQuery = (clone $baseQuery)->whereIn('category', self::DEBIT_TYPES);
        $debit_count = $debitQuery->whereIn('status', ['success','successful'])->count();
        $debit_sum = $debitQuery->whereIn('status', ['success','successful'])->sum('amount');
        $failed_debit_count = $debitQuery->where('status','failed')->count();
        $failed_debit_sum = $debitQuery->where('status','failed')->sum('amount');

       #   Refunds
        $refundQuery = (clone $baseQuery)->where('category','refund')->whereIn('status',['success','successful']);
        $refund_count = $refundQuery->count();
        $refund_sum = $refundQuery->sum('amount');

       #   Net flow
        $net_flow = $credit_sum - $debit_sum;

       #   Status breakdown
        $pending_count = (clone $baseQuery)->where('status','pending')->count();
        $failed_count = (clone $baseQuery)->where('status','failed')->count();
        $successful_count = (clone $baseQuery)->whereIn('status',['success','successful'])->count();

        return [
            'total_transactions' => $total_transactions,
            'total_amount' => $total_amount,
            'credit_count' => $credit_count,
            'credit_sum' => $credit_sum,
            'failed_credit_count' => $failed_credit_count,
            'failed_credit_sum' => $failed_credit_sum,
            'debit_count' => $debit_count,
            'debit_sum' => $debit_sum,
            'failed_debit_count' => $failed_debit_count,
            'failed_debit_sum' => $failed_debit_sum,
            'refund_count' => $refund_count,
            'refund_sum' => $refund_sum,
            'net_flow' => $net_flow,
            'pending_count' => $pending_count,
            'failed_count' => $failed_count,
            'successful_count' => $successful_count,
        ];
    }


    /**
     * Get complete reconciliation report for a user with Forensic Accuracy
     * * @param int $userId
     * @return array
     */

    private function getUserReconciliation(int $userId): array
    {
        $creditTypes   = self::CREDIT_TYPES;
        $debitTypes    = self::DEBIT_TYPES;
        $reversalTypes = array_diff(self::REVERSAL_TYPES, self::CREDIT_TYPES);

        FraudLogger::log('Reconciliation started', ['user_id' => $userId]);

        # 1. Initial Balance
        $firstTx = DB::selectOne("
        SELECT amount_before FROM transaction_logs
        WHERE user_id = ? ORDER BY created_at ASC, id ASC LIMIT 1
    ", [$userId]);

        $initialBalance = (float)($firstTx->amount_before ?? 0);

        FraudLogger::log('Initial balance fetched', [
            'user_id'         => $userId,
            'initial_balance' => $initialBalance,
            'has_first_tx'    => !is_null($firstTx),
        ]);

        # 2. Summary Union Query
        $summary = DB::select("
        SELECT 'Total Deposits (Successful)' as description, COALESCE(SUM(amount), 0) as amount, COUNT(*) as count
        FROM transaction_logs WHERE user_id = ? AND category IN ('" . implode("','", $creditTypes) . "') AND status IN ('successful', 'success')
        UNION ALL
        SELECT 'Total Transfers Out (Successful)', COALESCE(SUM(amount), 0), COUNT(*)
        FROM transaction_logs WHERE user_id = ? AND category = 'external_bank_transfer' AND status IN ('successful', 'success')
        UNION ALL
        SELECT 'Total Airtime (Successful)', COALESCE(SUM(amount), 0), COUNT(*)
        FROM transaction_logs WHERE user_id = ? AND category = 'airtime' AND status IN ('successful', 'success')
        UNION ALL
        SELECT 'Total Charges (Successful)', COALESCE(SUM(amount), 0), COUNT(*)
        FROM transaction_logs WHERE user_id = ? AND category = 'charges' AND status IN ('successful', 'success')
        UNION ALL
        SELECT 'Total Other Debits (Successful)', COALESCE(SUM(amount), 0), COUNT(*)
        FROM transaction_logs WHERE user_id = ? AND category IN ('" . implode("','", $debitTypes) . "')
        AND category NOT IN ('external_bank_transfer', 'airtime', 'charges') AND status IN ('successful', 'success')
        UNION ALL
        SELECT 'Pending Debits', COALESCE(SUM(amount), 0), COUNT(*)
        FROM transaction_logs WHERE user_id = ? AND category IN ('" . implode("','", $debitTypes) . "') AND status = 'pending'
    ", [$userId, $userId, $userId, $userId, $userId, $userId]);

        $summaryMapped = collect($summary)->mapWithKeys(fn($row) => [$row->description => [
            'amount' => $row->amount,
            'count'  => $row->count,
        ]]);

        FraudLogger::log('Summary union query completed', [
            'user_id' => $userId,
            'summary' => $summaryMapped,
        ]);

        # 3. Category Breakdown
        $breakdown = DB::select("
        SELECT
            CASE
                WHEN category IN ('" . implode("','", $creditTypes) . "') THEN 'CREDITS'
                WHEN category IN ('" . implode("','", $debitTypes) . "') THEN 'DEBITS'
                WHEN category IN ('" . implode("','", $reversalTypes) . "') THEN 'REVERSALS'
                ELSE 'UNKNOWN'
            END as transaction_type,
            category, status, COUNT(*) as transaction_count, COALESCE(SUM(amount), 0) as total_amount
        FROM transaction_logs WHERE user_id = ?
        GROUP BY transaction_type, category, status
    ", [$userId]);

        FraudLogger::log('Category breakdown fetched', [
            'user_id'        => $userId,
            'breakdown_rows' => count($breakdown),
            'breakdown'      => $breakdown,
        ]);

        # 4. Last Successful Transaction (Moment of Truth)
        $lastTransaction = DB::selectOne("
        SELECT amount_after, amount_before, amount, category, status, created_at, type, charges
        FROM transaction_logs
        WHERE user_id = ?
        AND status IN ('successful', 'success')
        ORDER BY created_at DESC, id DESC LIMIT 1
    ", [$userId]);

        $recordedBalance   = $lastTransaction ? (float)$lastTransaction->amount_after : 0;
        $calculatedBalance = $recordedBalance;

        FraudLogger::log('Last successful transaction fetched', [
            'user_id'           => $userId,
            'has_last_tx'       => !is_null($lastTransaction),
            'recorded_balance'  => $recordedBalance,
            'last_tx_category'  => $lastTransaction->category ?? null,
            'last_tx_type'      => $lastTransaction->type ?? null,
            'last_tx_status'    => $lastTransaction->status ?? null,
            'last_tx_date'      => $lastTransaction->created_at ?? null,
            'last_tx_amount'    => $lastTransaction->amount ?? null,
            'last_tx_charges'   => $lastTransaction->charges ?? null,
            'last_tx_before'    => $lastTransaction->amount_before ?? null,
            'last_tx_after'     => $lastTransaction->amount_after ?? null,
        ]);

        # 5. Math Integrity Check on Last Transaction
        $isMathValid   = true;
        $expectedAfter = null;
        $isCredit      = false;

        if ($lastTransaction) {
            $amountBefore  = (float)$lastTransaction->amount_before;
            $amount        = (float)$lastTransaction->amount;
            $amountAfter   = (float)$lastTransaction->amount_after;
            $charges       = (float)($lastTransaction->charges ?? 0);

            $isCredit = in_array($lastTransaction->category, $creditTypes)
                || ($lastTransaction->type ?? '') === 'credit';

            $expectedAfter = $isCredit
                ? ($amountBefore + $amount)
                : ($amountBefore - ($amount + $charges));

            $isMathValid = abs($expectedAfter - $amountAfter) < 0.01;

            FraudLogger::log('Math integrity check performed', [
                'user_id'          => $userId,
                'is_credit'        => $isCredit,
                'amount_before'    => $amountBefore,
                'amount'           => $amount,
                'charges'          => $charges,
                'expected_after'   => $expectedAfter,
                'actual_after'     => $amountAfter,
                'difference'       => abs($expectedAfter - $amountAfter),
                'is_math_valid'    => $isMathValid,
            ]);
        } else {
            FraudLogger::log('Math integrity check skipped — no last transaction found', [
                'user_id' => $userId,
            ]);
        }

        # 6. Top Spending
        $topSpending = DB::select("
        SELECT category, COUNT(*) as transaction_count, COALESCE(SUM(amount), 0) as total_spent
        FROM transaction_logs WHERE user_id = ? AND category IN ('" . implode("','", $debitTypes) . "')
        AND status IN ('successful', 'success') GROUP BY category ORDER BY total_spent DESC LIMIT 10
    ", [$userId]);

        FraudLogger::log('Top spending categories fetched', [
            'user_id'      => $userId,
            'top_spending' => $topSpending,
        ]);

        # 7. Spending Percentage Breakdown
        $totalSpent = collect($topSpending)->sum('total_spent');
        $spendingBreakdown = collect($topSpending)->map(function ($item) use ($totalSpent) {
            $item->percentage = $totalSpent > 0 ? round(($item->total_spent / $totalSpent) * 100, 1) : 0;
            return $item;
        });

        $balanceDifference = round(abs($calculatedBalance - $recordedBalance), 2);

        $result = [
            'user_id'                  => $userId,
            'summary'                  => $summary,
            'breakdown'                => $breakdown,
            'top_spending'             => $topSpending,
            'spending_report'          => ['spending_breakdown' => $spendingBreakdown],
            'initial_balance'          => $initialBalance,
            'calculated_balance'       => round($calculatedBalance, 2),
            'net_balance'              => round($calculatedBalance, 2),
            'recorded_balance'         => round($recordedBalance, 2),
            'last_transaction_balance' => $recordedBalance,
            'balance_difference'       => $balanceDifference,
            'reconciliation_matches'   => $isMathValid,
            'last_transaction'         => [
                'balance'  => $recordedBalance,
                'date'     => $lastTransaction->created_at ?? null,
                'category' => $lastTransaction->category ?? null,
                'amount'   => $lastTransaction->amount ?? 0,
                'status'   => $lastTransaction->status ?? null,
            ],
        ];

        FraudLogger::log('Reconciliation completed', [
            'user_id'                => $userId,
            'calculated_balance'     => $result['calculated_balance'],
            'recorded_balance'       => $result['recorded_balance'],
            'balance_difference'     => $balanceDifference,
            'reconciliation_matches' => $isMathValid,
            'is_math_valid'          => $isMathValid,
        ]);

        return $result;
    }



    private function getUserSpendingReport(int $userId): array
    {
        $debitTypes = self::DEBIT_TYPES;

        $placeholders = implode(',', array_fill(0, count($debitTypes), '?'));

        $spendingReport = DB::select("
        SELECT
            category,
            COUNT(*) AS transaction_count,
            COALESCE(SUM(amount), 0) AS total_spent,
            ROUND(
                (
                    COALESCE(SUM(amount), 0) /
                    NULLIF(
                        (
                            SELECT COALESCE(SUM(amount), 0)
                            FROM transaction_logs
                            WHERE user_id = ?
                            AND category IN ($placeholders)
                            AND status = 'successful'
                        ),
                        0
                    )
                ) * 100,
                2
            ) AS percentage
        FROM transaction_logs
        WHERE user_id = ?
        AND category IN ($placeholders)
        AND status = 'successful'
        GROUP BY category
        ORDER BY total_spent DESC
    ", array_merge(
            [$userId],
            $debitTypes,
            [$userId],
            $debitTypes
        ));

        return [
            'user_id' => $userId,
            'spending_breakdown' => $spendingReport,
            'total_spent' => collect($spendingReport)->sum('total_spent'),
            'total_transactions' => collect($spendingReport)->sum('transaction_count'),
        ];
    }

    private function getUserSpendingReport001(int $userId): array
    {
        $debitTypes = self::DEBIT_TYPES;

       #   Use NULLIF to prevent Division by Zero error
        $spendingReport = DB::select("
        WITH total_spending AS (
            SELECT COALESCE(SUM(amount), 0) as total
            FROM transaction_logs
            WHERE user_id = ?
            AND category IN (" . implode(',', array_fill(0, count($debitTypes), '?')) . ")
            AND status = 'successful'
        )
        SELECT
            category,
            COUNT(*) as transaction_count,
            COALESCE(SUM(amount), 0) as total_spent,
            ROUND(
                (COALESCE(SUM(amount), 0) / NULLIF((SELECT total FROM total_spending), 0)) * 100,
                2
            ) as percentage
        FROM transaction_logs
        WHERE user_id = ?
        AND category IN (" . implode(',', array_fill(0, count($debitTypes), '?')) . ")
        AND status = 'successful'
        GROUP BY category
        ORDER BY total_spent DESC
    ", array_merge([$userId], $debitTypes, [$userId], $debitTypes));

        return [
            'user_id' => $userId,
            'spending_breakdown' => $spendingReport,
            'total_spent' => collect($spendingReport)->sum('total_spent'),
            'total_transactions' => collect($spendingReport)->sum('transaction_count'),
        ];
    }




    private function getWalletFunding($user_id)
    {
        $transactions = TransactionLog::with('wallet', 'user')
            ->where('user_id', $user_id)
            ->latest()
            ->get();

        $today = now()->startOfDay();

        # Wallet funding (internal deposits)
        $walletFunding = $transactions->where('category', 'deposit');
        $todayWalletFunding = $walletFunding->where('created_at', '>=', $today);

        # External deposits (e.g. direct bank transfers)
        $externalFunding = $transactions->where('category', 'external_deposit');
        $todayExternalFunding = $externalFunding->where('created_at', '>=', $today);

        return [
            'transactions' => $transactions,
            'wallet_funding_total' => $walletFunding->sum('amount'),
            'wallet_funding_today' => $todayWalletFunding->sum('amount'),

            # External funding stats
            'external_funding_total' => $externalFunding->sum('amount'),
            'external_funding_today' => $todayExternalFunding->sum('amount'),
        ];
    }


    public function walletTransactionFraudChecks()
    {
        $fraudToday     = true;
        $date_scope     = $fraudToday ? 'Today (' . now()->format('jS M Y') . ')' : 'All Time';
        $total_checks   = FraudCheck::totalChecks($fraudToday);
        $action_stats   = FraudCheck::actionStats($fraudToday);
        $top_txn_types  = FraudCheck::topFlaggedTransactionTypes($fraudToday);


        AdminActivityLog::track(
            'Wallet Analysis',
            "Viewed Fraud Transaction"
        );


        return view('dashboard.wallet.wallet-transactions-fraud-checks', compact(
            'fraudToday',
            'date_scope',
            'total_checks',
            'action_stats',
            'top_txn_types',
        ));
    }



    public function walletTransactionFraudChecksHistory(){
        return view('dashboard.wallet.wallet-fraud-details');
    }


    public function broadcastMessage(){

        $totalUsers = User::count();
        return view('dashboard.notification.broadcast-message', compact('totalUsers'));
    }





    public function BroadcasterMessage(){
        $totalUsers = User::count();
        return view('dashboard.notification.all-broadcast-messages', compact('totalUsers'));
    }




    public function TransactionReportAnalysis(){

        $transactions = TransactionLog::with('user')
            ->orderBy('created_at', 'desc')
            ->paginate(15);

        $stats = [
            'totalTransactions' => TransactionLog::count(),
            'totalAmount' => TransactionLog::where('status', 'completed')->sum('amount'),
            'pendingCount' => TransactionLog::where('status', 'pending')->count(),
            'pendingAmount' => TransactionLog::where('status', 'pending')->sum('amount'),
            'failedCount' => TransactionLog::where('status', 'failed')->count(),
            'failedAmount' => TransactionLog::where('status', 'failed')->sum('amount'),
            'paystackCount' => TransactionLog::where('provider', 'paystack')->count(),
            'flutterwaveCount' => TransactionLog::where('provider', 'flutterwave')->count(),
            'vtpassCount' => TransactionLog::where('provider', 'vtpass')->count(),
        ];

        return view('dashboard.transactions.transaction-analysis-reports', compact('transactions') + $stats);
    }
    public function TransactionHistory(){
        return view('dashboard.transactions.bank-transfer');
    }

    public function failedTransactions()
    {
        $failed_count = 0;
        return view('dashboard.transactions.failed-transaction', [
            'failed_count' => $failed_count
        ]);
    }


    public function successfulTransactions(){
        $stats = $this->getAllSuccessfulTransactions();
        AdminActivityLog::track(
            'Transactions',
            'Viewed all succssful Translations'
        );

        return view('dashboard.transactions.successful-transactions', $stats);
    }
    public function review(){
        return view('dashboard.sms.review');
    }
    public function text2pay(){
        return view('dashboard.sms.text2pay');
    }

    public function contacts(){
        return view('dashboard.contact.index');
    }

    public function reports(){
        return view('dashboard.report.index');
    }


    public function email(){
        return view('dashboard.email.index');
    }

    public function settings(){
        return view('dashboard.settings.index');
    }

    public function notification()
    {
        $admin = auth('admin')->user();

        $admin->unreadNotifications->markAsRead();

        $notifications = $admin->notifications;

        return view('dashboard.notification.index', compact('notifications'));
    }


    public function setDollarRate()
    {
        $currentDollarRate = Settings::get('dollar_conversion_rate', 0);

        AdminActivityLog::track(
            'Transactions',
            'Set dollar rate'
        );


        return view('dashboard.transactions.dollar_rate', compact('currentDollarRate'));
    }

    public function setProvider()
    {

        return view('dashboard.settings.provider');
    }

    public function toggleRestrict(User $user)
    {
        $user->is_account_restricted = !$user->is_account_restricted;
        $user->restriction_date = now();
        $user->save();

        if ($user->is_account_restricted) {
            $user->tokens()->delete();
        }

        # Update wallet status if wallet exists
        if ($user->wallet) {
            $shouldBeActive = !$user->is_account_restricted && !$user->is_ban && !$user->trashed();
            $user->wallet->update([
                'status' => $shouldBeActive ? 'active' : 'locked'
            ]);
        }

        $user->notify(new AccountRestrictedNotification($user));

        AdminActivityLog::track('User', ($user->is_account_restricted ? 'Suspended' : 'Unsuspended') . " user #{$user->id} ({$user->email})");

        return back()->with('success', 'User restriction status updated successfully.');
    }


    public function toggleBan(User $user)
    {
        $user->is_ban = !$user->is_ban;
        $user->restriction_date = now();
        $user->save();

        if ($user->is_ban) {
            $user->tokens()->delete();
        }

        # Update wallet status if wallet exists
        if ($user->wallet) {
            $shouldBeActive = !$user->is_ban && !$user->is_account_restricted && !$user->trashed();
            $user->wallet->update([
                'status' => $shouldBeActive ? 'active' : 'locked'
            ]);
        }

        $user->notify(new AccountBannedNotification($user));

        AdminActivityLog::track('User', ($user->is_ban ? 'Banned' : 'Unbanned') . " user #{$user->id} ({$user->email})");

        return back()->with('success', 'User ban status updated successfully.');
    }

    public function deletedUsers()
    {
        $deletedCount = User::onlyTrashed()->count();
        AdminActivityLog::track('User', 'Viewed deleted users list');

        return view('dashboard.user.deleted-users', compact('deletedCount'));
    }

    public function deletedUsersData(Request $request)
    {
        $query = User::onlyTrashed()->with('wallet');

        return \Yajra\DataTables\Facades\DataTables::of($query)
            ->addIndexColumn()
            ->addColumn('name', function ($user) {
                $full = e(trim(($user->first_name ?? '') . ' ' . ($user->last_name ?? '')) ?: 'N/A');
                $username = e($user->username ?? '');
                return "<div><strong class='text-dark'>{$full}</strong><br><small class='text-muted'>@{$username}</small></div>";
            })
            ->addColumn('contact', function ($user) {
                $email = e($user->email ?? 'N/A');
                $phone = e($user->phone ?? 'N/A');
                return "<div><span>{$email}</span><br><small class='text-muted'>{$phone}</small></div>";
            })
            ->addColumn('wallet_balance', function ($user) {
                $bal = $user->wallet ? number_format((float) $user->wallet->amount, 2) : '0.00';
                return "<span class='fw-bold text-dark'>₦{$bal}</span>";
            })
            ->addColumn('deleted_at_formatted', function ($user) {
                if (!$user->deleted_at) {
                    return 'N/A';
                }
                $formatted = e($user->deleted_at->format('d M Y, h:i A'));
                $human = e($user->deleted_at->diffForHumans());
                return "<div><span>{$formatted}</span><br><small class='text-muted'>{$human}</small></div>";
            })
            ->addColumn('action', function ($user) {
                $url = route('admin.users.restore', $user->id);
                $csrf = csrf_token();
                return '<form action="' . $url . '" method="POST" class="d-inline" onsubmit="return confirm(\'Restore this user account and allow them to log in again?\');">'
                    . '<input type="hidden" name="_token" value="' . $csrf . '">'
                    . '<button type="submit" class="btn btn-sm btn-success"><i class="uil-redo me-1"></i> Restore</button>'
                    . '</form>';
            })
            ->filter(function ($query) use ($request) {
                $search = trim((string) ($request->input('search.value') ?? ''));
                if ($search !== '') {
                    $query->where(function ($q) use ($search) {
                        $q->where('first_name', 'like', "%{$search}%")
                            ->orWhere('last_name', 'like', "%{$search}%")
                            ->orWhere('email', 'like', "%{$search}%")
                            ->orWhere('phone', 'like', "%{$search}%")
                            ->orWhere('username', 'like', "%{$search}%");
                    });
                }
            })
            ->rawColumns(['name', 'contact', 'wallet_balance', 'deleted_at_formatted', 'action'])
            ->make(true);
    }

    public function softDeleteUser(Request $request, int $id)
    {
        $user = User::with('wallet')->findOrFail($id);

        DB::transaction(function () use ($user) {
            $user->is_active = false;
            $user->device_token = null;
            $user->save();

            if ($user->wallet) {
                $user->wallet->update(['status' => 'locked']);
            }

            $user->tokens()->delete();
            $user->delete();
        });

        AdminActivityLog::track('User', "Soft-deleted user #{$user->id} ({$user->email})");

        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'message' => 'User soft-deleted, logged out, and moved to Deleted Users.',
            ]);
        }

        return redirect()->route('admin.users.deleted')
            ->with('success', "User #{$user->id} ({$user->email}) has been soft-deleted and logged out.");
    }

    public function restoreUser(Request $request, int $id)
    {
        $user = User::onlyTrashed()->with('wallet')->findOrFail($id);

        DB::transaction(function () use ($user) {
            $user->restore();
            $user->is_active = true;
            $user->save();

            if ($user->wallet && !$user->is_ban && !$user->is_account_restricted) {
                $user->wallet->update(['status' => 'active']);
            }
        });

        AdminActivityLog::track('User', "Restored soft-deleted user #{$user->id} ({$user->email})");

        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'message' => 'User account restored successfully.',
            ]);
        }

        return back()->with('success', "User #{$user->id} ({$user->email}) has been restored.");
    }

    public function saveNewDevicePolicy(Request $request)
    {
        $validated = $request->validate([
            'new_device_policy_enabled' => 'nullable|boolean',
            'new_device_limit'          => 'required|numeric|min:100|max:100000000',
        ]);

        $enabled = $request->boolean('new_device_policy_enabled');
        $limit = number_format((float) $validated['new_device_limit'], 2, '.', '');

        Settings::set('new_device_policy_enabled', $enabled ? '1' : '0');
        Settings::set('new_device_limit', $limit);

        AdminActivityLog::track(
            'Settings',
            'Updated New Device Security Policy: ' . ($enabled ? 'ENABLED' : 'DISABLED') . " (24h limit: ₦{$limit})"
        );

        return back()->with('success', 'New Device Security Policy updated successfully.');
    }


    public function saveAdminUser(createUserAdmin $request) {
        $validated = $request->validated();

        try {
            $admin = Admin::create([
                'first_name' => $validated['first_name'],
                'last_name' => $validated['last_name'] ?? $validated['first_name'],
                'email' => $validated['email'],
                'password' => Hash::make($validated['password']),
                'role' => $validated['role'],
                'is_active' => true,
            ]);

            AdminActivityLog::track(
                'User',
                'Created admin user ' . $validated['first_name']
            );

            $admin->notify(new AdminAccountCreatedNotification($admin, $validated['password']));


            return redirect()->back()->with('success', 'User created successfully!');

        }catch (\Exception $e) {
            \Log::error('Failed to create admin user: ' . $e->getMessage());
            return redirect()->back()->with('error', $e->getMessage());
        }
    }


    public function updatePermissions(Request $request) :RedirectResponse
    {
        $request->validate([
            'user_id' => 'required|exists:admins,id',
            'role' => 'required|string',
            'permissions' => 'array',
        ]);

        $admin = Admin::findOrFail($request->user_id);
        $admin->update([
            'role' => $request->role,
            'permissions' => json_encode($request->permissions ?? []),
        ]);

        return redirect()->back()->with('success', 'Permissions updated successfully!');
    }

    public function destroy($id)
    {
        $admin = Admin::findOrFail($id);

        #  Prevent deleting the last super admin
        if ($admin->role === 'super-admin' && Admin::where('role', 'super-admin')->count() <= 1) {
            return redirect()->back()->with('error', 'Cannot delete the last super admin!');
        }

        $admin->delete();

        return redirect()->back()->with('success', 'User deleted successfully!');
    }


    public function logout(Request $request)
    {
        AdminActivityLog::track(
            'Logged out',
            'Admin logged out'
        );

        Auth::guard('admin')->logout();#   Logout the admin guard

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()
            ->route('admin.login')
            ->with('success', 'Logged out successfully.');
    }



    private function buildActivityStats(array $metrics): array
    {
        return [
            [
                'label' => 'Total Activities',
                'value' => $metrics['totalActivities'],
                'change' => '+12.3% from last week', #  Placeholder
                'icon' => 'uil-chart-line',
                'color' => 'primary',
                'trend' => 'up',
            ],
            [
                'label' => 'Active Users (24h)',
                'value' => $metrics['activeUsers24h'],
                'change' => '+8.7% increase',
                'icon' => 'uil-users-alt',
                'color' => 'success',
                'trend' => 'up',
            ],
            [
                'label' => 'Unique IPs (7d)',
                'value' => $metrics['uniqueIps'],
                'change' => '-2.1% decrease',
                'icon' => 'uil-globe',
                'color' => 'warning',
                'trend' => 'down',
            ],
            [
                'label' => 'Flagged Activities',
                'value' => $metrics['flaggedActivities'],
                'change' => 'Needs attention',
                'icon' => 'uil-shield-exclamation',
                'color' => 'danger',
                'trend' => 'alert',
            ],
            [
                'label' => 'Top Page Visited',
                'value' => ($metrics['topPage'] ?? null)
                    ? basename(parse_url($metrics['topPage'], PHP_URL_PATH)) . ' page'
                    : 'N/A',
                'change' => 'Most viewed',
                'icon' => 'uil-file-alt',
                'color' => 'info',
                'trend' => 'neutral',
            ],
            [
                'label' => 'Top Activity',
                'value' => $metrics['topActivity'] ?? 'N/A',
                'change' => 'Most common action',
                'icon' => 'uil-activity',
                'color' => 'dark',
                'trend' => 'neutral',
            ],
            [
                'label' => 'Hourly Stats Recorded',
                'value' => $metrics['hourlyStats']->count(),
                'change' => 'Hourly breakdown',
                'icon' => 'uil-clock',
                'color' => 'secondary',
                'trend' => 'neutral',
            ],
            [
                'label' => 'Most Active User',
                'value' => $metrics['mostActiveUserName'], #  Fixed: removed ->count()
                'change' => 'Top contributor',
                'icon' => 'uil-user-circle',
                'color' => 'secondary',
                'trend' => 'neutral',
            ],
        ];
    }


    public function savePreferredProvider(PreferredProviderRequest $request)
    {
        try {
            $validated = $request->validated();

            # Handle Betting Provider Update
            if (!empty($validated['preferred_betting_provider'])) {
                $newBettingProvider = $validated['preferred_betting_provider'];
                Settings::set('preferred_betting_provider', $newBettingProvider);

                return redirect()->back()->with('success', 'Default betting provider updated successfully to ' . strtoupper($newBettingProvider));
            }

            # Handle Payment Provider Update
            if (!empty($validated['preferred_provider'])) {
                $newProvider = $validated['preferred_provider'];
                Settings::set('preferred_provider', $newProvider);

                $result = (new VirtualAccountManager())->proceedToAccountCreation($newProvider);
                $message = "Default payment provider updated successfully. " . ($result['message'] ?? '');

                return redirect()->back()->with('success', $message);
            }

            return redirect()->back()->with('error', 'No provider was selected.');

        } catch (\Exception $e) {
            return redirect()->back()->with('error', 'An error occurred while updating the provider: ' . $e->getMessage());
        }
    }


    public function saveTierThreeVerificationMode(\Illuminate\Http\Request $request)
    {
        try {
            $validated = $request->validate([
                'tier_three_mode' => 'required|in:passport,address'
            ]);

            $newMode = $validated['tier_three_mode'];

            Settings::set('tier_three_verification_mode', $newMode);

            // Dynamic readable message depending on what was selected
            $friendlyName = $newMode === 'passport' ? 'International Passport' : 'Address Verification';
            $message = "Tier 3 verification pipeline updated successfully to " . $friendlyName . ".";

            return redirect()->back()->with('success', $message);
        } catch (\Exception $e) {
            return redirect()->back()->with('error', 'An error occurred while updating the verification mode: ' . $e->getMessage());
        }
    }



    public function tierSettings()
    {
        $tiers = Tier::get()->map(function($tier) {
           #   Clean and convert string values to float
            $tier->daily_limit = (float) preg_replace('/[₦,\s]/', '', $tier->daily_limit);

           #   If tier is tier_3, make wallet_balance 'unlimited'
            if (strtolower($tier->name) === 'tier_3') {
                $tier->wallet_balance = 'unlimited';
            } else {
                $tier->wallet_balance = (float) preg_replace('/[₦,\s]/', '', $tier->wallet_balance);
            }

            return $tier;
        });

        $totalTiers = $tiers->count();
        $highestDailyLimit = $tiers->max('daily_limit') ?: 0;

       #   Get the numeric wallet balances only (ignore 'unlimited')
        $numericBalances = $tiers->filter(function($tier) {
            return is_numeric($tier->wallet_balance);
        })->pluck('wallet_balance');

        $maxWalletBalance = $numericBalances->max() ?: 0;

        $stats = [
            'total_tiers' => $totalTiers,
            'highest_daily_limit' => $highestDailyLimit,
            'max_wallet_balance' => $maxWalletBalance
        ];

        return view('dashboard.transactions.tier-settings', compact('tiers', 'stats'));
    }




    public function updateTier(Request $request): \Illuminate\Http\RedirectResponse
    {
        try {
           #   Find the tier by ID from the request
            $tier = Tier::findOrFail($request->id);

           #   Selectively update only these specific columns (exclude 'id')
            $updateData = $request->only([
                'status',
                'daily_limit',
                'wallet_balance'
            ]);

            $tier->update($updateData);
            return redirect()->back()->with('success', 'Tier updated successfully!');

        } catch (\Exception $e) {
           #   Log the error for debugging
            \Log::error('Failed to update tier', [
                'tier_id' => $tier->id,
                'data' => $updateData ?? [],
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);

            return redirect()->back()->with('error', 'Unable to process request. Please try again.');
        }
    }


    public function saveDollarRate(GlobalRequest $request)
    {
        try {
            $validated = $request->validated();
            Settings::set('dollar_conversion_rate', $validated['dollar_rate']);

            return back()->with('success', 'Dollar conversion rate updated successfully.');
        } catch (\Throwable $e) {
            \Log::error('Failed to save dollar rate: ' . $e->getMessage());
            return back()->with('error', 'Something went wrong. Try again.');
        }
    }

    public  function getPaymentServices()
    {
        $charges = PaymentServiceCharges::all();
        return view('dashboard.transactions.set_payment_service', compact('charges'));

    }

    public function saveServiceCharges(GlobalRequest $request)
    {
        $validated = $request->validated();
        foreach ($validated['services'] as $service) {
            PaymentServiceCharges::updateOrCreate(
                ['services' => $service['type']],
                ['amount' => $service['rate']]
            );
        }

        return back()->with('success', 'Payment service rates saved successfully.');
    }


    public function deleteServiceCharge($id)
    {
        try {
            $charge = PaymentServiceCharges::findOrFail($id);
            $charge->delete();

            return redirect()->back()->with('success', 'Service charge deleted successfully.');
        } catch (\Exception $e) {
            Log::error('Error deleting payment service charge: ' . $e->getMessage());
            return redirect()->back()->with('error', 'Failed to delete service charge.');
        }
    }



    /**
     * Display the emergency notification page
     */
    public function allAnnoucement()
    {
        $announcement = Announcement::get();
        return view('dashboard.notification.announcement', compact('announcement'));
    }

    /**
     * Send emergency notification to all users
     */

    public function sendAnnouncement(Request $request)
    {
        try {
            $announcement = Announcement::first();

            if ($announcement) {
                $announcement->update([
                    'message' => $request->message
                ]);
            } else {
                Announcement::create([
                    'message' => $request->message
                ]);
            }
            AdminActivityLog::track(
                'Announcement',
                "Sent announcement broadcast"
            );

            return redirect()->back()->with('success', 'Announcement sent.');

        } catch (\Exception $e) {
            Log::error('Failed to send emergency notification: ' . $e->getMessage());

            return redirect()->back()
                ->with('error', 'Failed to send emergency notification. Please try again.')
                ->withInput();
        }
    }


    /**
     * Delete an emergency notification
     */
    public function delete($id)
    {
        try {
            $notification = Announcement::findOrFail($id);

            $notification->delete();

            return redirect()->back()->with('success', 'record deleted successfully.');

        } catch (\Exception $e) {
            Log::error('Failed to delete emergency notification: ' . $e->getMessage());
            return redirect()->back()->with('error', 'Failed to delete emergency notification.');
        }
    }

    public function fraudChecksData(Request $request)
    {
        if ($request->ajax()) {

            $query = FraudCheck::with('user')
                ->select([
                    'id',
                    'user_id',
                    'status',
                    'risk_score',
                    'action_taken',
                    'risk_factors',
                    'check_details',
                    'context',
                    'message',
                    'created_at'
                ]);

            return datatables()->of($query)

                ->addColumn('fraud_id', function ($check) {
                    return '#FC' . str_pad($check->id, 3, '0', STR_PAD_LEFT);
                })

                ->addColumn('user', function ($check) {
                    return [
                        'name'  => $check->user->first_name . ' ' . $check->user->last_name,
                        'email' => $check->user->email
                    ];
                })

                // SEARCH BY EMAIL, FIRST NAME, LAST NAME
                ->filterColumn('user', function ($query, $keyword) {
                    $query->whereHas('user', function ($q) use ($keyword) {
                        $q->where('email', 'like', "%{$keyword}%")
                            ->orWhere('first_name', 'like', "%{$keyword}%")
                            ->orWhere('last_name', 'like', "%{$keyword}%");
                    });
                })

                ->addColumn('status_badge', function ($check) {

                    if ($check->status === 'passed') {
                        return 'passed';
                    }

                    if ($check->status === 'failed') {
                        return 'failed';
                    }

                    return 'pending';
                })

                ->addColumn('action_text', function ($check) {
                    return ucwords(str_replace('_', ' ', $check->action_taken));
                })

                ->addColumn('actions', function ($check) {

                    return [
                        'id'      => $check->id,
                        'score'   => $check->risk_score,
                        'status'  => $check->status,
                        'action'  => $check->action_taken,
                        'factors' => $check->risk_factors,
                        'details' => $check->check_details,
                        'context' => $check->context,
                        'message' => $check->message,
                        'user'    => $check->user->first_name . ' ' . $check->user->last_name,
                        'email'   => $check->user->email
                    ];
                })

                ->rawColumns(['fraud_id','user','status_badge','actions'])

                ->make(true);
        }
    }

    public function updateUserTier(Request $request, User $user)
    {
        $request->validate([
            'account_level' => 'required|in:tier_1,tier_2,tier_3',
        ]);

        $oldTier = $user->account_level;

        $user->update([
            'account_level' => $request->account_level,
        ]);



        return back()->with('success', 'User tier updated successfully.');
    }


    public function updateUserEmail(Request $request, User $user)
    {
        $validated = $request->validate([
            'email' => 'required|email|max:255|unique:users,email,' . $user->id,
        ]);

        $user->update([
            'email' => $validated['email'],
        ]);

        return back()->with('success', 'User email updated successfully.');
    }


    public function updateUser(Request $request, User $user)
    {
        $validated = $request->validate([
            'first_name'               => 'required|string|max:191',
            'last_name'                => 'required|string|max:191',
            'maiden'                   => 'nullable|string|max:191',
            'email'                    => 'required|email|max:191|unique:users,email,' . $user->id,
            'phone'                    => 'required|string|max:191|unique:users,phone,' . $user->id,
            'username'                 => 'required|string|max:191|unique:users,username,' . $user->id,
            'dob'                      => 'nullable|date',
            'gender'                   => 'nullable|in:male,female,other',
            'country'                  => 'nullable|string|max:191',
            'referral_code'            => 'nullable|string|max:191',
            'referral_bonus'           => 'nullable|numeric|min:0',
            'role'                     => 'required|string|max:191',
            'account_type'             => 'required|string|max:191',
            'account_level'            => 'nullable|in:tier_0,tier_1,tier_2,tier_3',
            'kyc_status'               => 'required|in:pending,verified,rejected,failed',
            'kyc_type'                 => 'required|string|max:191',
            'reason_restriction'       => 'nullable|string|max:191',
            'new_password'             => 'nullable|string|min:8',
            'new_pin'                  => 'nullable|digits:4',
            'wallet_status'            => 'nullable|in:active,locked,suspended,inactive',
        ]);

        DB::transaction(function () use ($request, $user, $validated) {
            $isRestricted = $request->boolean('is_account_restricted');

            $updateData = [
                'first_name'               => $validated['first_name'],
                'last_name'                => $validated['last_name'],
                'maiden'                   => $validated['maiden'] ?? null,
                'email'                    => $validated['email'],
                'phone'                    => $validated['phone'],
                'username'                 => $validated['username'],
                'dob'                      => $validated['dob'] ?? null,
                'gender'                   => $validated['gender'] ?? null,
                'country'                  => $validated['country'] ?? null,
                'referral_code'            => $validated['referral_code'] ?? null,
                'referral_bonus'           => $validated['referral_bonus'] ?? '0',
                'role'                     => $validated['role'],
                'account_type'             => $validated['account_type'],
                'account_level'            => $validated['account_level'] ?? null,
                'kyc_status'               => $validated['kyc_status'],
                'kyc_type'                 => $validated['kyc_type'],
                'is_active'                => $request->boolean('is_active'),
                'is_account_restricted'    => $isRestricted,
                'reason_restriction'       => $isRestricted
                    ? ($validated['reason_restriction'] ?? $user->reason_restriction)
                    : null,
                'restriction_date'         => $isRestricted
                    ? ($user->restriction_date ?? now()->toDateTimeString())
                    : null,
                'is_ban'                   => $request->boolean('is_ban'),
                'view'                     => $request->boolean('view'),
                'has_completed_onboarding' => $request->boolean('has_completed_onboarding'),
                'email_verified_at'        => $request->boolean('email_verified')
                    ? ($user->email_verified_at ?? now())
                    : null,
            ];

            if (!empty($validated['new_password'])) {
                $updateData['password'] = Hash::make($validated['new_password']);
            }

            if (!empty($validated['new_pin'])) {
                $updateData['pin'] = Hash::make($validated['new_pin']);
            }

            $user->update($updateData);

            // Update Wallet Status & Limit Breach Flag
            if ($user->wallet && !empty($validated['wallet_status'])) {
                $wallet = $user->wallet()->lockForUpdate()->first();
                $newWalletStatus = $validated['wallet_status'];

                $wallet->update([
                    'status'             => $newWalletStatus,
                    // Automatically clear limit-exceeded lock flag when reactivating
                    'has_exceeded_limit' => !($newWalletStatus === 'active') && $request->boolean('has_exceeded_limit'),
                ]);
            }
        });

        return back()->with('success', 'User and wallet status updated successfully.');
    }

}
