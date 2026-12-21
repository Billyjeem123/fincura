<?php

namespace App\Http\Controllers\v1\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdminActivityLog;
use App\Models\User;
use Illuminate\Http\Request;
use Yajra\DataTables\Facades\DataTables;

class KycManagementController extends Controller
{
    // ==========================================
    // TIER 1 MANAGEMENT
    // ==========================================
    public function usersInTier1()
    {
        AdminActivityLog::track('KYC', 'Viewed all users in Tier 1');
        return view('dashboard.kyc.tier_1');
    }

    public function usersInTier1Data(Request $request)
    {
        $users = User::where('account_level', 'tier_1')
            ->with(['kyc' => function ($query) {
                $query->where('bv_is_available', 1);
            }])
            ->select('users.*');

        return DataTables::of($users)
            ->addIndexColumn()
            ->addColumn('name', function ($user) {
                return $user->first_name . ' ' . $user->last_name;
            })
            ->editColumn('account_level', function ($user) {
                return '<span class="badge bg-info">' . ucfirst($user->account_level) . '</span>';
            })
            ->addColumn('bvn_status', function ($user) {
                if ($user->kyc && $user->kyc->bv_is_available) {
                    return '<span class="badge bg-success">BVN Linked</span>';
                }
                return '<span class="badge bg-secondary">No BVN Data</span>';
            })
            ->addColumn('action', function ($user) {
                if ($user->kyc && $user->kyc->bv_is_available) {
                    return '<button class="btn btn-sm btn-primary view-kyc-btn" data-id="' . $user->id . '" data-tier="1">
                                View Details
                            </button>';
                }
                return '<span class="text-muted small">No Action</span>';
            })
            ->rawColumns(['account_level', 'bvn_status', 'action'])
            ->make(true);
    }

    // ==========================================
    // TIER 2 MANAGEMENT
    // ==========================================
    public function usersInTier2()
    {
        AdminActivityLog::track('KYC', 'Viewed all users in Tier 2');
        return view('dashboard.kyc.tier_2');
    }

    public function usersInTier2Data(Request $request)
    {
        $users = User::where('account_level', 'tier_2')
            ->has('kyc')
            ->with('kyc')
            ->select('users.*');

        return DataTables::of($users)
            ->addIndexColumn()
            ->addColumn('name', function ($user) {
                return "<div>
                            <strong class='text-dark'>{$user->first_name} {$user->last_name}</strong><br>
                            <small class='text-muted'>{$user->email}</small>
                        </div>";
            })
            ->addColumn('tier', function ($user) {
                return '<span class="badge bg-info">' . strtoupper($user->kyc->tier ?? 'tier_2') . '</span>';
            })
            ->addColumn('verification_type', function ($user) {
                $type = $user->kyc->document_type ?? $user->kyc->verification_type ?? 'ID Verification';
                return '<span class="fw-semibold text-dark">' . strtoupper($type) . '</span>';
            })
            ->addColumn('status', function ($user) {
                $status = $user->kyc->status ?? 'pending';
                $badgeClass = $status === 'approved' ? 'bg-success' : ($status === 'rejected' ? 'bg-danger' : 'bg-warning');
                return '<span class="badge ' . $badgeClass . ' px-3 py-1">' . ucfirst($status) . '</span>';
            })
            ->addColumn('submitted_at', function ($user) {
                return $user->kyc->created_at ? $user->kyc->created_at->format('d/m/Y H:i') : 'N/A';
            })
            ->addColumn('action', function ($user) {
                return '<button class="btn btn-sm btn-primary view-kyc-btn" data-id="' . $user->id . '" data-tier="2">
                            <i class="uil-eye me-1"></i> View Details
                        </button>';
            })
            ->rawColumns(['name', 'tier', 'verification_type', 'status', 'action'])
            ->make(true);
    }

    // ==========================================
    // TIER 3 MANAGEMENT
    // ==========================================
    public function usersInTier3()
    {
        AdminActivityLog::track('KYC', 'Viewed all users in Tier 3');
        return view('dashboard.kyc.tier_3');
    }

    public function usersInTier3Data(Request $request)
    {
        $users = User::where('account_level', 'tier_3')
            ->has('kyc')
            ->with('kyc')
            ->select('users.*');

        return DataTables::of($users)
            ->addIndexColumn()
            ->addColumn('name', function ($user) {
                return "<div>
                            <strong class='text-dark'>{$user->first_name} {$user->last_name}</strong><br>
                            <small class='text-muted'>{$user->email}</small>
                        </div>";
            })
            ->addColumn('tier', function ($user) {
                return '<span class="badge bg-dark">' . strtoupper($user->kyc->tier ?? 'tier_3') . '</span>';
            })
            ->addColumn('verification_type', function ($user) {
                $type = $user->kyc->document_type ?? 'Address Verification';
                return '<span class="fw-semibold text-dark">' . strtoupper($type) . '</span>';
            })
            ->addColumn('status', function ($user) {
                $status = $user->kyc->status ?? 'pending';
                $badgeClass = $status === 'approved' ? 'bg-success' : ($status === 'rejected' ? 'bg-danger' : 'bg-warning');
                return '<span class="badge ' . $badgeClass . ' px-3 py-1">' . ucfirst($status) . '</span>';
            })
            ->addColumn('submitted_at', function ($user) {
                return $user->kyc->created_at ? $user->kyc->created_at->format('d/m/Y H:i') : 'N/A';
            })
            ->addColumn('action', function ($user) {
                return '<button class="btn btn-sm btn-primary view-kyc-btn" data-id="' . $user->id . '" data-tier="3">
                            <i class="uil-eye me-1"></i> View Audit
                        </button>';
            })
            ->rawColumns(['name', 'tier', 'verification_type', 'status', 'action'])
            ->make(true);
    }

    // ==========================================
    // DYNAMIC AJAX MODAL RENDERER
    // ==========================================
    public function getKycDetails(Request $request, int $id)
    {
        $user = User::where('id', $id)->with('kyc')->firstOrFail();
        $tier = $request->query('tier', '1');

        if ($tier == '2') {
            return view('dashboard.kyc.partials.tier_2_modal_content', compact('user'))->render();
        }

        if ($tier == '3') {
            return view('dashboard.kyc.partials.tier_3_modal_content', compact('user'))->render();
        }

        return view('dashboard.kyc.partials.tier_1_modal_content', compact('user'))->render();
    }
}

