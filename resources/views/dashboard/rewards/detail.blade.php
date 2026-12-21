@extends('dashboard.layout.sms')

@section('title', 'User Referral Details')

@section('content')
    <div class="wrapper">
        <div class="content-page sms-page">
            <div class="content">
                <div class="container-fluid">

                    <!-- Page Header -->
                    <div class="row mb-4">
                        <div class="col-12">
                            <div class="d-flex justify-content-between align-items-center">
                                <div>
                                    <h1 class="page-title text-dark mb-1">Referral Details</h1>
                                    <p class="text-muted">View detailed referral information for this user</p>
                                </div>
                                <a href="{{ route('rewards.index.rewards') }}" class="btn btn-secondary">
                                    <i class="uil-arrow-left me-1"></i> Back to Dashboard
                                </a>
                            </div>
                        </div>
                    </div>

                    <!-- User Info Card -->
                    <div class="row">
                        <div class="col-lg-4">
                            <div class="card">
                                <div class="card-body">
                                    <div class="text-center">
                                        <div class="avatar-lg mx-auto mb-3">
                                            <div class="avatar-title bg-primary bg-opacity-10 text-primary rounded-circle">
                                                <i class="uil-user fs-1"></i>
                                            </div>
                                        </div>
                                        <h4 class="mb-1">{{ $user->first_name }} {{ $user->last_name }}</h4>
                                        <p class="text-muted mb-3">{{ $user->email }}</p>

                                        <div class="mb-3">
                                        <span class="badge bg-primary bg-opacity-10 text-primary px-3 py-2 font-monospace">
                                            {{ $user->referral_code }}
                                        </span>
                                            <p class="text-muted small mt-1">Referral Code</p>
                                        </div>

                                        <div class="row text-center border-top pt-3">
                                            <div class="col-6">
                                                <h5 class="mb-0">{{ $user->referrals->count() }}</h5>
                                                <p class="text-muted small mb-0">Total Referrals</p>
                                            </div>
                                            <div class="col-6">
                                                <h5 class="mb-0">₦{{ number_format($rewardsEarned->sum('reward_amount'), 2) }}</h5>
                                                <p class="text-muted small mb-0">Rewards Earned</p>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <!-- Referral Status -->
                            <div class="card">
                                <div class="card-body">
                                    <h5 class="card-title mb-3">Referral Status</h5>

                                    @if($user->referral)
                                        <div class="alert alert-success" role="alert">
                                            <i class="uil-check-circle me-2"></i>
                                            <strong>Referred User</strong>
                                            <p class="mb-0 mt-2">
                                                Referred by: <strong>{{ $user->referral->referrer->first_name }} {{ $user->referral->referrer->last_name }}</strong><br>
                                                <small class="text-muted">on {{ $user->referral->referred_at->format('d M Y') }}</small>
                                            </p>
                                        </div>

                                        @if($rewardReceived)
                                            <div class="alert alert-info" role="alert">
                                                <i class="uil-gift me-2"></i>
                                                <strong>Reward Triggered</strong>
                                                <p class="mb-0 mt-2">
                                                    Deposited: <strong>₦{{ number_format($rewardReceived->referee_deposit_amount, 2) }}</strong><br>
                                                    Referrer earned: <strong>₦{{ number_format($rewardReceived->reward_amount, 2) }}</strong><br>
                                                    <small class="text-muted">on {{ $rewardReceived->rewarded_at->format('d M Y') }}</small>
                                                </p>
                                            </div>
                                        @else
                                            <div class="alert alert-warning" role="alert">
                                                <i class="uil-clock me-2"></i>
                                                <strong>No Reward Yet</strong>
                                                <p class="mb-0 mt-2">
                                                    User hasn't made qualifying deposit
                                                </p>
                                            </div>
                                        @endif
                                    @else
                                        <div class="alert alert-secondary" role="alert">
                                            <i class="uil-user me-2"></i>
                                            <strong>Organic User</strong>
                                            <p class="mb-0 mt-2">
                                                This user was not referred by anyone
                                            </p>
                                        </div>
                                    @endif
                                </div>
                            </div>
                        </div>

                        <div class="col-lg-8">
                            <!-- Rewards Earned (As Referrer) -->
                            <div class="card">
                                <div class="card-body">
                                    <h5 class="card-title mb-3">
                                        <i class="uil-gift me-2 text-success"></i>Rewards Earned (As Referrer)
                                    </h5>

                                    @if($rewardsEarned->count() > 0)
                                        <div class="table-responsive">
                                            <table class="table table-hover mb-0">
                                                <thead class="table-light">
                                                <tr>
                                                    <th>Referee</th>
                                                    <th>Deposit Amount</th>
                                                    <th>Reward</th>
                                                    <th>Status</th>
                                                    <th>Date</th>
                                                </tr>
                                                </thead>
                                                <tbody>
                                                @foreach($rewardsEarned as $reward)
                                                    <tr>
                                                        <td>
                                                            <strong class="d-block">{{ $reward->referee->first_name }} {{ $reward->referee->last_name }}</strong>
                                                            <small class="text-muted">{{ $reward->referee->email }}</small>
                                                        </td>
                                                        <td>
                                                            <strong>₦{{ number_format($reward->referee_deposit_amount, 2) }}</strong>
                                                        </td>
                                                        <td>
                                                            <strong class="text-success">₦{{ number_format($reward->reward_amount, 2) }}</strong>
                                                            @if($reward->rewardTransaction)
                                                                <br><small class="text-muted">{{ $reward->rewardTransaction->transaction_reference }}</small>
                                                            @endif
                                                        </td>
                                                        <td>
                                                            @if($reward->status === 'paid')
                                                                <span class="badge bg-success">Paid</span>
                                                            @elseif($reward->status === 'pending')
                                                                <span class="badge bg-warning">Pending</span>
                                                            @else
                                                                <span class="badge bg-danger">Failed</span>
                                                            @endif
                                                        </td>
                                                        <td>
                                                            <strong class="d-block">{{ $reward->rewarded_at->format('d M Y') }}</strong>
                                                            <small class="text-muted">{{ $reward->rewarded_at->diffForHumans() }}</small>
                                                        </td>
                                                    </tr>
                                                @endforeach
                                                </tbody>
                                            </table>
                                        </div>
                                    @else
                                        <div class="text-center py-4">
                                            <i class="uil-gift fs-1 text-muted mb-2 d-block"></i>
                                            <p class="text-muted mb-0">No rewards earned yet</p>
                                            <small class="text-muted">This user hasn't earned any referral rewards</small>
                                        </div>
                                    @endif
                                </div>
                            </div>

                            <!-- Users Referred -->
                            <div class="card">
                                <div class="card-body">
                                    <h5 class="card-title mb-3">
                                        <i class="uil-users-alt me-2 text-primary"></i>Users Referred
                                    </h5>

                                    @if($user->referrals->count() > 0)
                                        <div class="table-responsive">
                                            <table class="table table-hover mb-0">
                                                <thead class="table-light">
                                                <tr>
                                                    <th>User</th>
                                                    <th>Referral Code</th>
                                                    <th>Date Referred</th>
                                                    <th>Reward Status</th>
                                                </tr>
                                                </thead>
                                                <tbody>
                                                @foreach($user->referrals as $referral)
                                                    <tr>
                                                        <td>
                                                            <strong class="d-block">{{ $referral->referee->first_name }} {{ $referral->referee->last_name }}</strong>
                                                            <small class="text-muted">{{ $referral->referee->email }}</small>
                                                        </td>
                                                        <td>
                                                            <span class="badge bg-secondary font-monospace">{{ $referral->referral_code }}</span>
                                                        </td>
                                                        <td>
                                                            <strong class="d-block">{{ $referral->referred_at->format('d M Y') }}</strong>
                                                            <small class="text-muted">{{ $referral->referred_at->diffForHumans() }}</small>
                                                        </td>
                                                        <td>
                                                            @if($referral->reward)
                                                                <span class="badge bg-success">
                                                                    <i class="uil-check me-1"></i>Paid
                                                                </span>
                                                            @else
                                                                <span class="badge bg-warning">
                                                                    <i class="uil-clock me-1"></i>Pending
                                                                </span>
                                                            @endif
                                                        </td>
                                                    </tr>
                                                @endforeach
                                                </tbody>
                                            </table>
                                        </div>
                                    @else
                                        <div class="text-center py-4">
                                            <i class="uil-users-alt fs-1 text-muted mb-2 d-block"></i>
                                            <p class="text-muted mb-0">No referrals yet</p>
                                            <small class="text-muted">This user hasn't referred anyone</small>
                                        </div>
                                    @endif
                                </div>
                            </div>
                        </div>
                    </div>

                </div> <!-- container -->
            </div> <!-- content -->
        </div>
    </div>
@endsection

@push('styles')
    <style>
        .avatar-lg {
            width: 80px;
            height: 80px;
        }
        .avatar-title {
            width: 100%;
            height: 100%;
            display: flex;
            align-items: center;
            justify-content: center;
        }
        .font-monospace {
            font-family: 'Courier New', monospace;
        }
    </style>
@endpush
