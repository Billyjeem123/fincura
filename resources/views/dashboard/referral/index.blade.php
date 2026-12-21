@extends('dashboard.layout.sms')

@section('content')
    <div class="wrapper">
        <div class="content-page sms-page">
            <div class="content">
                <div class="container-fluid">

                    <!-- Page Header -->
                    <div class="row mb-4">
                        <div class="col-md-8">
                            <h1 class="page-title text-dark mb-1">Referral Management Dashboard</h1>
                            <p class="text-muted">Track and manage user referrals and commissions</p>
                        </div>
                    </div>

                    <div class="row g-3 mb-5">
                        <!-- Total Referrals -->
                        <div class="col-md-3">
                            <div class="card shadow-sm border-0 h-100">
                                <div class="card-body">
                                    <div class="d-flex justify-content-between align-items-center mb-2">
                                        <p class="text-muted text-uppercase small mb-0">Total Referrals</p>
                                        <i class="fas fa-info-circle text-muted" data-bs-toggle="tooltip" title="Total number of users referred since the beginning."></i>
                                    </div>
                                    <h4 class="fw-bold mb-1">{{ number_format($totalReferrals) }}</h4>
                                    <small class="text-muted">Since launch</small>
                                </div>
                            </div>
                        </div>

                        <!-- Successful Referrals (7d) -->
                        <div class="col-md-3">
                            <div class="card shadow-sm border-0 h-100">
                                <div class="card-body">
                                    <div class="d-flex justify-content-between align-items-center mb-2">
                                        <p class="text-muted text-uppercase small mb-0">Successful Referrals (7d)</p>
                                        <i class="fas fa-info-circle text-muted" data-bs-toggle="tooltip" title="Referrals completed in the last 7 days."></i>
                                    </div>
                                    <h4 class="fw-bold mb-1">{{ number_format($successfulReferralsLast7Days) }}</h4>
                                    <small class="text-success"><i class="fas fa-arrow-up me-1"></i>Trending up this week</small>
                                </div>
                            </div>
                        </div>

                        <!-- Top Referrer -->
                        <div class="col-md-3">
                            <div class="card shadow-sm border-0 h-100">
                                <div class="card-body">
                                    <div class="d-flex justify-content-between align-items-center mb-2">
                                        <p class="text-muted text-uppercase small mb-0">Top Referrer (7d)</p>
                                        <i class="fas fa-info-circle text-muted" data-bs-toggle="tooltip" title="User with the most successful referrals in the last 7 days."></i>
                                    </div>
                                    <h4 class="fw-bold mb-1">
                                        {{ $topReferrer ? $topReferrer->name : 'N/A' }}
                                    </h4>
                                    @if($topReferrer)
                                        <small class="text-muted">{{ $topReferrer->email }}</small>
                                    @endif
                                </div>
                            </div>
                        </div>

                        <!-- Active Referrers -->
                        <div class="col-md-3">
                            <div class="card shadow-sm border-0 h-100">
                                <div class="card-body">
                                    <div class="d-flex justify-content-between align-items-center mb-2">
                                        <p class="text-muted text-uppercase small mb-0">Active Referrers</p>
                                        <i class="fas fa-info-circle text-muted" data-bs-toggle="tooltip" title="Total users who have referred at least one person."></i>
                                    </div>
                                    <h4 class="fw-bold mb-1">{{ number_format($activeReferrers) }}</h4>
                                    <small class="text-muted">Includes new and returning referrers</small>
                                </div>
                            </div>
                        </div>
                    </div>


                    <div class="card-body">
                        <!-- Info Alert -->
                        <div class="alert alert-info border-0 mb-4" role="alert">
                            <div class="d-flex">
                                <div class="flex-shrink-0">
                                    <i class="fas fa-info-circle fs-4 me-3"></i>
                                </div>
                                <div>
                                    <h6 class="alert-heading mb-2">How the Referral Program Works</h6>
                                    <ol class="mb-0 ps-3">
                                        <li><strong>Activate</strong> the referral program using the toggle below</li>
                                        <li><strong>Set minimum deposit</strong> - The amount a referred user must deposit</li>
                                        <li><strong>Set reward amount</strong> - What the referrer earns when conditions are met</li>
                                        <li>When a referred user deposits the minimum amount (or more) for the <strong>first time</strong>, the referrer automatically receives the reward</li>
                                    </ol>
                                </div>
                            </div>
                        </div>

                        <form action="{{ route('referral.saveFee') }}" method="POST">
                            @csrf

                            <!-- Step 1: Activation Status -->
                            <div class="mb-4 p-3 bg-light rounded">
                                <div class="d-flex align-items-center mb-3">
                                    <span class="badge bg-primary me-2">Step 1</span>
                                    <h6 class="mb-0">Program Status</h6>
                                </div>

                                <div class="mb-3">
                                    <label for="referral_status" class="form-label fw-bold">
                                        Referral Program Status
                                        <span class="text-danger">*</span>
                                    </label>
                                    <select name="referral_status" id="referral_status" class="form-select form-select-lg" required>
                                        <option value="inactive" {{ \App\Models\Settings::get('referral_status', 'inactive') === 'inactive' ? 'selected' : '' }}>
                                            <span class="text-danger">⊗</span> Inactive - Program Disabled
                                        </option>
                                        <option value="active" {{ \App\Models\Settings::get('referral_status') === 'active' ? 'selected' : '' }}>
                                            <span class="text-success">✓</span> Active - Program Enabled
                                        </option>
                                    </select>
                                    <div class="form-text">
                                        <i class="fas fa-exclamation-triangle text-warning me-1"></i>
                                        The referral program must be <strong>active</strong> for rewards to be processed.
                                    </div>
                                </div>

                                <!-- Status Indicator -->
                                <div class="alert mb-0" id="statusIndicator" role="alert">
                                    @if(\App\Models\Settings::get('referral_status') === 'active')
                                        <div class="alert alert-success border-0 mb-0">
                                            <i class="fas fa-check-circle me-2"></i>
                                            <strong>Program is Active</strong> - Users can earn referral rewards
                                        </div>
                                    @else
                                        <div class="alert alert-warning border-0 mb-0">
                                            <i class="fas fa-pause-circle me-2"></i>
                                            <strong>Program is Inactive</strong> - No referral rewards will be processed
                                        </div>
                                    @endif
                                </div>
                            </div>

                            <!-- Step 2: Minimum Deposit -->
                            <div class="mb-4 p-3 bg-light rounded">
                                <div class="d-flex align-items-center mb-3">
                                    <span class="badge bg-primary me-2">Step 2</span>
                                    <h6 class="mb-0">Qualification Requirements</h6>
                                </div>

                                <div class="mb-3">
                                    <label for="referral_minimum_deposit" class="form-label fw-bold">
                                        Minimum Qualifying Deposit (₦)
                                        <span class="text-danger">*</span>
                                    </label>
                                    <div class="input-group input-group-lg">
                                        <span class="input-group-text">₦</span>
                                        <input
                                            type="number"
                                            name="referral_minimum_deposit"
                                            id="referral_minimum_deposit"
                                            class="form-control"
                                            value="{{ old('referral_minimum_deposit', \App\Models\Settings::get('referral_minimum_deposit_amount', 1000)) }}"
                                            placeholder="1000"
                                            min="0"
                                            step="0.01"
                                            required>
                                    </div>
                                    <div class="form-text">
                                        <i class="fas fa-wallet me-1"></i>
                                        The <strong>first deposit</strong> a referred user must make to trigger the referral reward.
                                    </div>
                                </div>
                            </div>

                            <!-- Step 3: Reward Amount -->
                            <div class="mb-4 p-3 bg-light rounded">
                                <div class="d-flex align-items-center mb-3">
                                    <span class="badge bg-primary me-2">Step 3</span>
                                    <h6 class="mb-0">Reward Configuration</h6>
                                </div>

                                <div class="mb-3">
                                    <label for="referral_fee" class="form-label fw-bold">
                                        Referral Reward Amount (₦)
                                        <span class="text-danger">*</span>
                                    </label>
                                    <div class="input-group input-group-lg">
                                        <span class="input-group-text">₦</span>
                                        <input
                                            type="number"
                                            name="referral_fee"
                                            id="referral_fee"
                                            class="form-control"
                                            value="{{ old('referral_fee', \App\Models\Settings::get('referral_fee', 20)) }}"
                                            placeholder="20"
                                            min="0"
                                            step="0.01"
                                            required>
                                    </div>
                                    <div class="form-text">
                                        <i class="fas fa-gift me-1"></i>
                                        Amount automatically credited to the referrer when their referee makes a qualifying deposit.
                                    </div>
                                </div>
                            </div>

                            @if(($preferredProvider ?? strtolower(trim((string) \App\Models\Settings::get('preferred_provider', '')))) === 'safehaven')
                                <!-- Step 4: SafeHaven Referral Payout Account -->
                                <div class="mb-4 p-3 bg-light rounded border">
                                    <div class="d-flex align-items-center mb-3">
                                        <span class="badge bg-dark me-2">Step 4</span>
                                        <h6 class="mb-0">SafeHaven Referral Payout Source</h6>
                                    </div>

                                    @if(!($shouldAutoSweep ?? filter_var(\App\Models\Settings::get('should_sweep', false), FILTER_VALIDATE_BOOLEAN)))
                                        <div class="mb-2">
                                            <label for="safehaven_referral_account" class="form-label fw-bold">
                                                SafeHaven Referral Payout Account (10-digit)
                                            </label>
                                            <input
                                                type="text"
                                                name="safehaven_referral_account"
                                                id="safehaven_referral_account"
                                                class="form-control form-control-lg @error('safehaven_referral_account') is-invalid @enderror"
                                                value="{{ old('safehaven_referral_account', $safehavenReferralAccount ?? \App\Models\Settings::get('safehaven_referral_account', '')) }}"
                                                placeholder="Leave blank to use Master Revenue Account ({{ !empty($safehavenRevenueAccount) ? '••••' . substr($safehavenRevenueAccount, -4) : 'Not set' }})"
                                                maxlength="10"
                                                pattern="\d{10}"
                                                inputmode="numeric">
                                            @error('safehaven_referral_account')
                                                <div class="invalid-feedback">{{ $message }}</div>
                                            @enderror
                                            <div class="form-text">
                                                <i class="fas fa-shield-alt text-primary me-1"></i>
                                                Isolated SafeHaven sub-accounts are active. Eligible referral rewards will disburse real NGN from this account (or fallback to <strong>safehaven_revenue_account</strong>) directly into the referrer's SafeHaven virtual account.
                                            </div>
                                        </div>
                                    @else
                                        <div class="alert alert-secondary border-0 mb-0">
                                            <i class="fas fa-pause-circle me-2"></i>
                                            <strong>SafeHaven Bank Disbursement Paused:</strong> Centralized auto-sweep (master pool) is currently enabled, so referral rewards credit in-app wallets only without bank-to-bank transfers.
                                        </div>
                                    @endif
                                </div>
                            @endif

                            <!-- Summary Card -->
                            <div class="card bg-primary bg-opacity-10 border-primary mb-4">
                                <div class="card-body">
                                    <h6 class="text-primary mb-3">
                                        <i class="fas fa-check-circle me-2"></i>Current Program Summary
                                    </h6>
                                    <div class="row g-3">
                                        <div class="col-md-4">
                                            <div class="d-flex align-items-center">
                                                <i class="fas fa-toggle-on fs-4 text-primary me-3"></i>
                                                <div>
                                                    <small class="text-muted d-block">Status</small>
                                                    <strong class="text-dark" id="summaryStatus">
                                                        {{ \App\Models\Settings::get('referral_status') === 'active' ? 'Active' : 'Inactive' }}
                                                    </strong>
                                                </div>
                                            </div>
                                        </div>
                                        <div class="col-md-4">
                                            <div class="d-flex align-items-center">
                                                <i class="fas fa-wallet fs-4 text-primary me-3"></i>
                                                <div>
                                                    <small class="text-muted d-block">Minimum Deposit</small>
                                                    <strong class="text-dark" id="summaryMinDeposit">
                                                        ₦{{ number_format(\App\Models\Settings::get('referral_minimum_deposit_amount', 1000), 2) }}
                                                    </strong>
                                                </div>
                                            </div>
                                        </div>
                                        <div class="col-md-4">
                                            <div class="d-flex align-items-center">
                                                <i class="fas fa-gift fs-4 text-primary me-3"></i>
                                                <div>
                                                    <small class="text-muted d-block">Reward Amount</small>
                                                    <strong class="text-dark" id="summaryReward">
                                                        ₦{{ number_format(\App\Models\Settings::get('referral_fee', 20), 2) }}
                                                    </strong>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <!-- Action Buttons -->
                            <div class="d-grid gap-2 d-md-flex justify-content-md-end">
                                <button type="reset" class="btn btn-outline-secondary">
                                    <i class="fas fa-undo me-2"></i>Reset
                                </button>
                                <button type="submit" class="btn btn-primary btn-lg">
                                    <i class="fas fa-save me-2"></i>Save Referral Settings
                                </button>
                            </div>
                        </form>
                    </div>



                    <!-- Referral Table -->
                    <div class="card shadow-sm border-0">
                        <div class="card-header bg-white border-bottom d-flex justify-content-between align-items-center flex-wrap gap-2">
                            <h5 class="mb-0"><i class="fas fa-users me-2 text-primary"></i>Referrer Overview</h5>
                            <div class="d-flex align-items-center gap-2">
                                <label for="referralFilter" class="form-label mb-0 small text-muted">Filter:</label>
                                <select id="referralFilter" class="form-select form-select-sm" style="width: auto;">
                                    <option value="all" selected>All Users</option>
                                    <option value="referred">Referred Only</option>
                                    <option value="organic">Organic Only</option>
                                </select>
                            </div>
                        </div>
                        <div class="card-body p-3">
                            <div class="table-responsive">
                                <table id="referrals-datatable" class="table table-hover dt-responsive nowrap w-100 table-centered mb-0">
                                    <thead class="table-light">
                                    <tr>
                                        <th>Referrer</th>
                                        <th>Referral Code</th>
                                        <th>Status</th>
                                        <th>Date Referred</th>
                                        <th class="text-end">Actions</th>
                                    </tr>
                                    </thead>
                                    <tbody></tbody>
                                </table>
                            </div>
                        </div>
                    </div>

                </div> <!-- container -->
            </div> <!-- content -->
        </div>
    </div>
@endsection

@push('scripts')
    <script src="https://cdn.datatables.net/1.13.6/js/jquery.dataTables.min.js"></script>
    <script src="https://cdn.datatables.net/1.13.6/js/dataTables.bootstrap5.min.js"></script>
    <script>
        $(document).ready(function () {
            var referralsTable = $('#referrals-datatable').DataTable({
                processing: true,
                serverSide: true,
                pageLength: 25,
                order: [[3, 'desc']],
                ajax: {
                    url: '{{ route("rewards.data") }}',
                    data: function (d) {
                        d.referral_filter = $('#referralFilter').val();
                    }
                },
                columns: [
                    { data: 'referrer', name: 'first_name' },
                    { data: 'referral_code', name: 'referral_code' },
                    { data: 'status', name: 'status', orderable: false, searchable: false },
                    { data: 'date_referred', name: 'created_at' },
                    { data: 'actions', name: 'actions', orderable: false, searchable: false, className: 'text-end' }
                ]
            });

            $('#referralFilter').on('change', function () {
                referralsTable.ajax.reload();
            });
        });
    </script>
@endpush
