<?php

namespace App\Http\Controllers\v1\Admin;

use App\Http\Controllers\Controller;
use App\Models\Referral;
use App\Models\Settings;
use App\Models\User;
use App\Models\VirtualAccount;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ReferralManagementController extends Controller
{

    public function index()
    {
        $totalReferrals = Referral::count();

        $successfulReferralsLast7Days = Referral::where('status', 'completed')
            ->where('created_at', '>=', now()->subDays(7))
            ->count();

        // Get top referrer by number of successful referrals in the last 7 days
        $topReferrer = Referral::select('referrer_id', DB::raw('count(*) as total'))
            ->where('status', 'completed')
            ->where('created_at', '>=', now()->subDays(7))
            ->groupBy('referrer_id')
            ->orderByDesc('total')
            ->with('referrer') // eager load user
            ->first();

        // Count distinct referrer users who have made at least 1 referral
        $activeReferrers = Referral::distinct('referrer_id')->count('referrer_id');

        $preferredProvider = strtolower(trim((string) Settings::get('preferred_provider', '')));
        $shouldAutoSweep = filter_var(Settings::get('should_sweep', false), FILTER_VALIDATE_BOOLEAN);

        return view('dashboard.referral.index', [
            'totalReferrals' => $totalReferrals,
            'successfulReferralsLast7Days' => $successfulReferralsLast7Days,
            'topReferrer' => $topReferrer?->referrer, // top referrer user
            'activeReferrers' => $activeReferrers,
            'preferredProvider' => $preferredProvider,
            'shouldAutoSweep' => $shouldAutoSweep,
            'safehavenReferralAccount' => Settings::get('safehaven_referral_account', ''),
            'safehavenRevenueAccount' => Settings::get('safehaven_revenue_account', ''),
        ]);
    }

    /**
     * Server-side DataTables endpoint for scalable referral overview pagination & search.
     */
    public function data(Request $request)
    {
        $draw = (int) $request->input('draw', 1);
        $start = max(0, (int) $request->input('start', 0));
        $length = min(100, max(10, (int) $request->input('length', 25)));
        $search = trim((string) $request->input('search.value', ''));
        $filterStatus = trim((string) $request->input('referral_filter', 'all'));

        $baseQuery = User::query();
        $recordsTotal = (clone $baseQuery)->count();

        $filteredQuery = User::query()
            ->with(['referral.referrer:id,first_name,last_name']);

        if ($filterStatus === 'referred') {
            $filteredQuery->whereHas('referral');
        } elseif ($filterStatus === 'organic') {
            $filteredQuery->whereDoesntHave('referral');
        }

        if ($search !== '') {
            $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $search) . '%';
            $filteredQuery->where(function ($q) use ($like) {
                $q->where('first_name', 'like', $like)
                    ->orWhere('last_name', 'like', $like)
                    ->orWhere('email', 'like', $like)
                    ->orWhere('referral_code', 'like', $like);
            });
        }

        $recordsFiltered = (clone $filteredQuery)->count();

        // Map DataTables column index to a safe whitelist of sortable columns
        $orderColIdx = (int) $request->input('order.0.column', 3);
        $orderDir = strtolower((string) $request->input('order.0.dir', 'desc')) === 'asc' ? 'asc' : 'desc';
        $orderColumn = match ($orderColIdx) {
            0 => 'first_name',
            1 => 'referral_code',
            default => 'created_at',
        };

        $users = $filteredQuery
            ->orderBy($orderColumn, $orderDir)
            ->skip($start)
            ->take($length)
            ->get(['id', 'first_name', 'last_name', 'email', 'referral_code', 'created_at']);

        $rows = $users->map(function (User $user) {
            $fullName = e(trim(($user->first_name ?? '') . ' ' . ($user->last_name ?? '')) ?: $user->email);
            $email = e((string) $user->email);
            $registered = $user->created_at ? e($user->created_at->format('d M Y')) : '—';

            $referrerHtml = '<div class="d-flex align-items-center">'
                . '<div class="avatar-sm bg-success bg-opacity-10 rounded-circle d-flex align-items-center justify-content-center me-3">'
                . '<i class="fas fa-user text-success"></i></div>'
                . '<div><strong class="text-dark">' . $fullName . '</strong><br>'
                . '<small class="text-muted">' . $email . '</small><br>'
                . '<small class="text-muted">Registered: ' . $registered . '</small></div></div>';

            if ($user->referral) {
                $code = e((string) ($user->referral_code ?? 'N/A'));
                $fromName = e((string) ($user->referral->referrer->first_name ?? 'N/A'));
                $codeHtml = '<span class="badge bg-primary bg-opacity-10 text-primary px-3 py-2">' . $code . '</span><br>'
                    . '<small class="text-muted">From ' . $fromName . '</small>';

                $statusHtml = '<span class="badge bg-success fw-bold px-3 py-2">'
                    . '<i class="fas fa-check-double me-1"></i> Referred</span>';

                $refDate = $user->referral->referred_at ?? $user->referral->created_at;
                $dateHtml = $refDate
                    ? '<strong class="text-dark">' . e($refDate->format('d/m/Y')) . '</strong><br>'
                        . '<small class="text-muted">' . e($refDate->diffForHumans()) . '</small>'
                    : '<em class="text-muted">—</em>';
            } else {
                $codeHtml = '<span class="badge bg-secondary bg-opacity-10 text-secondary px-3 py-2">N/A</span>';
                $statusHtml = '<span class="badge bg-warning fw-bold px-3 py-2">'
                    . '<i class="fas fa-question-circle me-1"></i> Organic</span>';
                $dateHtml = '<em class="text-muted">—</em>';
            }

            $detailsUrl = e(route('rewards.details', ['id' => $user->id]));
            $actionsHtml = '<a href="' . $detailsUrl . '" class="btn btn-sm btn-primary">'
                . '<i class="fas fa-eye me-1"></i> View Details</a>';

            return [
                'referrer'      => $referrerHtml,
                'referral_code' => $codeHtml,
                'status'        => $statusHtml,
                'date_referred' => $dateHtml,
                'actions'       => $actionsHtml,
            ];
        })->values();

        return response()->json([
            'draw'            => $draw,
            'recordsTotal'    => $recordsTotal,
            'recordsFiltered' => $recordsFiltered,
            'data'            => $rows,
        ]);
    }


    public function details($referrerId)
    {
        $referrer = User::findOrFail($referrerId);

        $referrals = Referral::with('referred')
            ->where('referrer_id', $referrerId)
            ->latest()
            ->get();
        return view('dashboard.referral.details', compact('referrer', 'referrals'));
    }


    public function saveReferralFee(Request $request)
    {
        try {
            $validated = $request->validate([
                'referral_fee' => 'required|numeric|min:0',
                'referral_minimum_deposit' => 'required|numeric|min:0',
                'referral_status' => 'required|in:active,inactive',
                'safehaven_referral_account' => ['nullable', 'string', 'regex:/^\d{10}$/'],
            ], [
                'safehaven_referral_account.regex' => 'SafeHaven referral payout account must be a valid 10-digit account number.',
            ]);

            $preferredProvider = strtolower(trim((string) Settings::get('preferred_provider', '')));
            $shouldAutoSweep = filter_var(Settings::get('should_sweep', false), FILTER_VALIDATE_BOOLEAN);

            // Only allow updating the SafeHaven referral payout account when SafeHaven is active and auto-sweep is OFF
            if ($preferredProvider === 'safehaven' && !$shouldAutoSweep && $request->has('safehaven_referral_account')) {
                $referralAccount = trim((string) ($validated['safehaven_referral_account'] ?? ''));

                if ($referralAccount !== '') {
                    // Security guard: never allow a customer's virtual account to be configured as the payout source
                    if (VirtualAccount::where('account_number', $referralAccount)->exists()) {
                        return back()
                            ->withErrors(['safehaven_referral_account' => 'This account belongs to a customer virtual account and cannot be used as the referral payout source.'])
                            ->withInput()
                            ->with('error', 'Invalid referral payout account.');
                    }
                }

                $previousAccount = trim((string) Settings::get('safehaven_referral_account', ''));
                Settings::set('safehaven_referral_account', $referralAccount);

                if ($previousAccount !== $referralAccount) {
                    Log::info('[ADMIN-AUDIT] SafeHaven referral payout account updated', [
                        'admin_id'          => Auth::guard('admin')->id() ?? Auth::id(),
                        'previous_last_4'   => $previousAccount !== '' ? substr($previousAccount, -4) : null,
                        'new_last_4'        => $referralAccount !== '' ? substr($referralAccount, -4) : null,
                    ]);
                }
            }

            // Save all settings
            Settings::set('referral_fee', $validated['referral_fee']);
            Settings::set('referral_minimum_deposit_amount', $validated['referral_minimum_deposit']);
            Settings::set('referral_status', $validated['referral_status']);

            return back()->with('success', 'Referral settings updated successfully.');

        } catch (\Illuminate\Validation\ValidationException $e) {
            return back()
                ->withErrors($e->errors())
                ->withInput()
                ->with('error', 'Please check the form for errors.');

        } catch (\Throwable $e) {
            Log::error('Failed to save referral settings: ' . $e->getMessage(), [
                'referral_fee' => $request->referral_fee ?? 'unknown',
                'referral_minimum_deposit' => $request->referral_minimum_deposit ?? 'unknown',
                'referral_status' => $request->referral_status ?? 'unknown',
                'exception' => $e,
            ]);

            return back()
                ->withInput()
                ->with('error', 'Something went wrong. Please try again.');
        }
    }

}
