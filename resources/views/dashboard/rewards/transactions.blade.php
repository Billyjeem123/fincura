@extends('dashboard.layout.sms')

@section('title', 'Referral Transactions')

@section('content')
    <div class="container-fluid">

        <div class="wrapper">
            <div class="content-page sms-page">
                <div class="content">
                    <div class="container-fluid">
        <!-- Page Title -->
        <div class="row">
            <div class="col-12">
                <div class="page-title-box">
                    <div class="page-title-right">
                        <ol class="breadcrumb m-0">
                            <li class="breadcrumb-item"><a href="">Dashboard</a></li>
                            <li class="breadcrumb-item"><a href="{{ route('rewards.index') }}">Referral Management</a></li>
                            <li class="breadcrumb-item active">Transactions</li>
                        </ol>
                    </div>
                    <h4 class="page-title">
                        <i class="uil-transaction me-2"></i>Referral Transactions
                    </h4>
                </div>
            </div>
        </div>

        <!-- Statistics Cards -->
        <div class="row">
            <div class="col-xl-3 col-md-6">
                <div class="card">
                    <div class="card-body">
                        <div class="d-flex justify-content-between">
                            <div>
                                <h4 class="mb-1 mt-1">
                                    ₦{{ number_format($statistics['total_rewards_paid'], 2) }}
                                </h4>
                                <p class="mb-0 text-muted">Total Rewards Paid</p>
                            </div>
                            <div class="avatar-sm">
                            <span class="avatar-title bg-soft-success text-success rounded">
                                <i class="uil-money-bill fs-3"></i>
                            </span>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="col-xl-3 col-md-6">
                <div class="card">
                    <div class="card-body">
                        <div class="d-flex justify-content-between">
                            <div>
                                <h4 class="mb-1 mt-1">{{ number_format($statistics['total_transactions']) }}</h4>
                                <p class="mb-0 text-muted">Total Transactions</p>
                            </div>
                            <div class="avatar-sm">
                            <span class="avatar-title bg-soft-primary text-primary rounded">
                                <i class="uil-file-check-alt fs-3"></i>
                            </span>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="col-xl-3 col-md-6">
                <div class="card">
                    <div class="card-body">
                        <div class="d-flex justify-content-between">
                            <div>
                                <h4 class="mb-1 mt-1">{{ number_format($statistics['total_referrers_rewarded']) }}</h4>
                                <p class="mb-0 text-muted">Unique Referrers</p>
                            </div>
                            <div class="avatar-sm">
                            <span class="avatar-title bg-soft-info text-info rounded">
                                <i class="uil-users-alt fs-3"></i>
                            </span>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="col-xl-3 col-md-6">
                <div class="card">
                    <div class="card-body">
                        <div class="d-flex justify-content-between">
                            <div>
                                <h4 class="mb-1 mt-1">
                                    ₦{{ number_format($statistics['rewards_this_month'], 2) }}
                                </h4>
                                <p class="mb-0 text-muted">This Month</p>
                            </div>
                            <div class="avatar-sm">
                            <span class="avatar-title bg-soft-warning text-warning rounded">
                                <i class="uil-calendar-alt fs-3"></i>
                            </span>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Filters & Table -->
        <div class="row">
            <div class="col-12">
                <div class="card">
                    <div class="card-body">
                        <!-- Filter Tabs -->
                        <ul class="nav nav-pills bg-nav-pills nav-justified mb-3">
                            <li class="nav-item">
                                <a href="{{ route('rewards.transactions', ['status' => 'all']) }}"
                                   class="nav-link rounded-0 {{ $status === 'all' ? 'active' : '' }}">
                                    All Transactions
                                    <span class="badge bg-light text-dark ms-1">{{ $statusCounts['all'] }}</span>
                                </a>
                            </li>
                            <li class="nav-item">
                                <a href="{{ route('rewards.transactions', ['status' => 'paid']) }}"
                                   class="nav-link rounded-0 {{ $status === 'paid' ? 'active' : '' }}">
                                    Paid
                                    <span class="badge bg-success ms-1">{{ $statusCounts['paid'] }}</span>
                                </a>
                            </li>
                            <li class="nav-item">
                                <a href="{{ route('rewards.transactions', ['status' => 'pending']) }}"
                                   class="nav-link rounded-0 {{ $status === 'pending' ? 'active' : '' }}">
                                    Pending
                                    <span class="badge bg-warning ms-1">{{ $statusCounts['pending'] }}</span>
                                </a>
                            </li>
                            <li class="nav-item">
                                <a href="{{ route('rewards.transactions', ['status' => 'failed']) }}"
                                   class="nav-link rounded-0 {{ $status === 'failed' ? 'active' : '' }}">
                                    Failed
                                    <span class="badge bg-danger ms-1">{{ $statusCounts['failed'] }}</span>
                                </a>
                            </li>
                        </ul>

                        <!-- Transactions Table -->
                        <div class="table-responsive">
                            <table class="table table-hover table-centered mb-0">
                                <thead class="table-light">
                                <tr>
                                    <th>Reward ID</th>
                                    <th>Referrer</th>
                                    <th>Referee</th>
                                    <th>Deposit Amount</th>
                                    <th>Reward Amount</th>
                                    <th>Status</th>
                                    <th>Date</th>
                                    <th class="text-end">Actions</th>
                                </tr>
                                </thead>
                                <tbody>
                                @forelse($rewards as $reward)
                                    <tr>
                                        <td>
                                            <span class="badge bg-primary bg-opacity-10 text-primary font-monospace">
                                                #{{ $reward->id }}
                                            </span>
                                        </td>
                                        <td>
                                            <div class="d-flex align-items-center">
                                                <div class="avatar-sm bg-success bg-opacity-10 rounded-circle d-flex align-items-center justify-content-center me-2">
                                                    <i class="uil-user text-success"></i>
                                                </div>
                                                <div>
                                                    <strong class="d-block">
                                                        {{ $reward->referrer->first_name }} {{ $reward->referrer->last_name }}
                                                    </strong>
                                                    <small class="text-muted">{{ $reward->referrer->email }}</small>
                                                </div>
                                            </div>
                                        </td>
                                        <td>
                                            <div class="d-flex align-items-center">
                                                <div class="avatar-sm bg-info bg-opacity-10 rounded-circle d-flex align-items-center justify-content-center me-2">
                                                    <i class="uil-user text-info"></i>
                                                </div>
                                                <div>
                                                    <strong class="d-block">
                                                        {{ $reward->referee->first_name }} {{ $reward->referee->last_name }}
                                                    </strong>
                                                    <small class="text-muted">{{ $reward->referee->email }}</small>
                                                </div>
                                            </div>
                                        </td>
                                        <td>
                                            <strong class="text-dark">₦{{ number_format($reward->referee_deposit_amount, 2) }}</strong>
                                            @if($reward->transaction)
                                                <br><small class="text-muted">Ref: {{ $reward->transaction->transaction_reference }}</small>
                                            @endif
                                        </td>
                                        <td>
                                            <strong class="text-success">₦{{ number_format($reward->reward_amount, 2) }}</strong>
                                            @if($reward->rewardTransaction)
                                                <br><small class="text-muted">Ref: {{ $reward->rewardTransaction->transaction_reference }}</small>
                                            @endif
                                        </td>
                                        <td>
                                            @if($reward->status === 'paid')
                                                <span class="badge bg-success px-2 py-1">
                                                    <i class="uil-check me-1"></i>Paid
                                                </span>
                                            @elseif($reward->status === 'pending')
                                                <span class="badge bg-warning px-2 py-1">
                                                    <i class="uil-clock me-1"></i>Pending
                                                </span>
                                            @else
                                                <span class="badge bg-danger px-2 py-1">
                                                    <i class="uil-times me-1"></i>Failed
                                                </span>
                                            @endif
                                        </td>
                                        <td>
                                            <strong class="d-block">{{ $reward->rewarded_at->format('d M Y') }}</strong>
                                            <small class="text-muted">{{ $reward->rewarded_at->format('h:i A') }}</small>
                                            <br><small class="text-muted">{{ $reward->rewarded_at->diffForHumans() }}</small>
                                        </td>
                                        <td class="text-end">
                                            <div class="btn-group">
                                                <button type="button" class="btn btn-sm btn-light dropdown-toggle" data-bs-toggle="dropdown">
                                                    <i class="uil-ellipsis-h"></i>
                                                </button>
                                                <div class="dropdown-menu dropdown-menu-end">
                                                    <a class="dropdown-item" href="{{ route('rewards.details', $reward->referrer_id) }}">
                                                        <i class="uil-user me-1"></i>View Referrer
                                                    </a>
                                                    <a class="dropdown-item" href="{{ route('rewards.details', $reward->referee_id) }}">
                                                        <i class="uil-user-check me-1"></i>View Referee
                                                    </a>
                                                </div>
                                            </div>
                                        </td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="8" class="text-center py-5">
                                            <i class="uil-file-slash fs-1 text-muted mb-2 d-block"></i>
                                            <p class="text-muted mb-0">No referral transactions found</p>
                                        </td>
                                    </tr>
                                @endforelse
                                </tbody>
                            </table>
                        </div>

                        <!-- Pagination -->
                        @if($rewards->hasPages())
                            <div class="mt-3">
                                {{ $rewards->links() }}
                            </div>
                        @endif
                    </div>
                </div>
            </div>
        </div>
    </div>
                </div>
            </div>
        </div>
    </div>
@endsection

