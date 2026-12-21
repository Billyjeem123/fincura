<?php

namespace App\Http\Controllers\v1\Admin;

use App\Http\Controllers\Controller;
use App\Models\ReferralReward;
use App\Models\User;
use Illuminate\Http\Request;


class RewardsController extends Controller
{
    public function index()
    {
        $users = User::with(['referral.referrer'])
            ->orderBy('created_at', 'desc')
            ->paginate(20);

        return view('dashboard.rewards.index', compact('users'));
    }

    public function transactions(Request $request)
    {
        // Get filter status from request
        $status = $request->get('status', 'all');

        // Base query for referral rewards with relationships
        $query = ReferralReward::with([
            'referrer:id,first_name,last_name,email',
            'referee:id,first_name,last_name,email',
            'transaction:id,transaction_reference,amount',
            'rewardTransaction:id,transaction_reference,amount'
        ])->orderBy('created_at', 'desc');

        // Apply status filter
        if ($status !== 'all') {
            $query->where('status', $status);
        }

        $rewards = $query->paginate(20);

        // Get statistics
        $statistics = $this->getReferralStatistics();

        // Get status counts
        $statusCounts = [
            'all' => ReferralReward::count(),
            'paid' => ReferralReward::where('status', 'paid')->count(),
            'pending' => ReferralReward::where('status', 'pending')->count(),
            'failed' => ReferralReward::where('status', 'failed')->count(),
        ];

        return view('dashboard.rewards.transactions', compact('rewards', 'statistics', 'statusCounts', 'status'));
    }

    private function getReferralStatistics()
    {
        return [
            'total_rewards_paid' => ReferralReward::where('status', 'paid')->sum('reward_amount'),
            'total_transactions' => ReferralReward::count(),
            'total_referrers_rewarded' => ReferralReward::distinct('referrer_id')->count(),
            'total_qualifying_deposits' => ReferralReward::sum('referee_deposit_amount'),
            'average_reward_amount' => ReferralReward::where('status', 'paid')->avg('reward_amount'),
            'rewards_this_month' => ReferralReward::where('status', 'paid')
                ->whereMonth('created_at', now()->month)
                ->whereYear('created_at', now()->year)
                ->sum('reward_amount'),
            'rewards_today' => ReferralReward::where('status', 'paid')
                ->whereDate('created_at', today())
                ->sum('reward_amount'),
        ];
    }

    public function details($id)
    {
        $user = User::with(['referral.referrer', 'referredUsers.referral'])
            ->findOrFail($id);

        return view('dashboard.rewards.details', compact('user'));


    }

}
