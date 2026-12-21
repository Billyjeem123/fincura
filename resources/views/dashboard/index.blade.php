@extends('dashboard.layout.main')

@section('content')
    <!-- System Notice Modal -->
    <div id="noticeModal" class="modal fade" tabindex="-1" role="dialog" aria-labelledby="noticeModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content border-0 shadow-lg rounded-4">
                <div class="modal-body text-center p-4 p-sm-5">
                    <div class="mx-auto mb-3 d-flex align-items-center justify-content-center rounded-circle bg-soft-success text-success" style="width: 76px; height: 76px; font-size: 38px;">
                        <i class="uil-info-circle"></i>
                    </div>
                    <h3 id="noticeModalLabel" class="text-dark fw-bold mb-2">System Notice</h3>
                    <p class="text-muted mb-4">
                        Welcome to your fintech admin dashboard. Monitor all transactions, manage users, and oversee system operations from here.
                    </p>
                    <button type="button" class="btn btn-primary px-4 py-2 rounded-3 fw-semibold" data-bs-dismiss="modal">Got it</button>
                </div>
            </div>
        </div>
    </div>

    <!-- Wakanow Balance Modal -->
    <div id="wakanowBalanceModal" class="modal fade" tabindex="-1" role="dialog" aria-labelledby="wakanowModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered">
            <div class="modal-content border-0 shadow-lg rounded-4">
                <div class="modal-header border-bottom-0 pb-0 pt-4 px-4">
                    <h5 class="modal-title fw-bold text-dark" id="wakanowModalLabel">
                        <i class="uil-plane-departure text-info me-1"></i> Wakanow Wallet Balance
                    </h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body text-center py-4 px-4">
                    <div id="balanceLoading" style="display: none;">
                        <div class="spinner-border text-info" role="status">
                            <span class="visually-hidden">Loading...</span>
                        </div>
                        <p class="text-muted mt-2 mb-0">Fetching live balance...</p>
                    </div>
                    <div id="balanceContent" style="display: none;">
                        <span class="badge bg-soft-success text-success rounded-pill px-3 py-1 mb-2">Current Balance</span>
                        <h1 class="text-dark fw-bold mb-2 tabular-nums" id="balanceAmount">₦0.00</h1>
                        <p class="text-muted small mb-1" id="balanceMeta"></p>
                        <p class="text-muted small mb-0" id="cacheStatus"></p>
                    </div>
                    <div id="balanceError" style="display: none;">
                        <div class="mx-auto mb-2 d-flex align-items-center justify-content-center rounded-circle bg-soft-danger text-danger" style="width: 64px; height: 64px; font-size: 32px;">
                            <i class="uil-exclamation-circle"></i>
                        </div>
                        <p class="text-danger fw-medium mt-2 mb-0" id="errorMessage">Error fetching balance</p>
                    </div>
                </div>
                <div class="modal-footer border-top-0 pt-0 pb-4 px-4 justify-content-between">
                    <button type="button" class="btn btn-light border rounded-3 px-3" data-bs-dismiss="modal">Close</button>
                    <button type="button" class="btn btn-info text-white rounded-3 px-3 fw-semibold" id="refreshBalanceBtn">
                        <i class="uil-sync me-1"></i> Refresh
                    </button>
                </div>
            </div>
        </div>
    </div>

    <!-- Begin page -->
    <div class="wrapper">
        <div class="content-page">
            <div class="content">

                <!-- Start Content-->
                <div class="container-fluid pt-3 pb-4">

                    <!-- Page Title & Timestamp -->
                    <div class="row align-items-center justify-content-between g-2 mb-4">
                        <div class="col-12 col-md-7">
                            <h1 class="h3 fw-bold text-dark mb-1">Admin Dashboard</h1>
                            <p class="text-muted small mb-0">Real-time overview of user growth, wallet liquidity, settlements, and daily service activity.</p>
                        </div>
                        <div class="col-12 col-md-5 text-md-end">
                            <span class="badge bg-white text-muted border shadow-sm px-3 py-2 rounded-pill fw-normal">
                                <i class="uil-clock text-primary me-1"></i> Last updated: {{ now()->format('M d, Y H:i') }}
                            </span>
                        </div>
                    </div>

                    <!-- 1. User Metrics -->
                    <div class="mb-4">
                        <div class="d-flex align-items-center justify-content-between mb-3">
                            <h5 class="fw-bold text-dark mb-0">User Overview</h5>
                            <span class="text-muted small">Growth &amp; Onboarding</span>
                        </div>

                        <div class="row g-3">
                            <div class="col-12 col-sm-6">
                                <div class="card dash-metric-card border-0 shadow-sm h-100 accent-success">
                                    <div class="card-body p-3 p-sm-4">
                                        <div class="d-flex align-items-start justify-content-between gap-3">
                                            <div>
                                                <div class="text-xs fw-bold text-success text-uppercase mb-1">Total Users</div>
                                                <div class="h3 fw-bold text-dark mb-1 tabular-nums">{{ number_format($totalUsers) }}</div>
                                                <p class="text-muted small mb-0">Total registered users on the platform</p>
                                            </div>
                                            <div class="metric-icon bg-soft-success text-success">
                                                <i class="uil-users-alt"></i>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <div class="col-12 col-sm-6">
                                <div class="card dash-metric-card border-0 shadow-sm h-100 accent-info">
                                    <div class="card-body p-3 p-sm-4">
                                        <div class="d-flex align-items-start justify-content-between gap-3">
                                            <div>
                                                <div class="text-xs fw-bold text-info text-uppercase mb-1">Users Registered Today</div>
                                                <div class="h3 fw-bold text-dark mb-1 tabular-nums">{{ number_format($usersRegisteredToday) }}</div>
                                                <p class="text-muted small mb-0">New signups today</p>
                                            </div>
                                            <div class="metric-icon bg-soft-info text-info">
                                                <i class="uil-user-plus"></i>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- 2. Platform Financial Summary -->
                    <div class="mb-4">
                        <div class="d-flex align-items-center justify-content-between mb-3">
                            <h5 class="fw-bold text-dark mb-0">Platform Financial Summary</h5>
                            <span class="text-muted small">Liquidity &amp; Cash Flow</span>
                        </div>

                        <div class="row g-3">
                            <div class="col-12 col-sm-6 col-xl-3">
                                <div class="card dash-metric-card border-0 shadow-sm h-100 accent-primary">
                                    <div class="card-body p-3 p-sm-4">
                                        <div class="d-flex align-items-start justify-content-between gap-2 mb-2">
                                            <div class="text-xs fw-bold text-primary text-uppercase">Net Platform Balance</div>
                                            <div class="metric-icon-sm bg-soft-primary text-primary">
                                                <i class="uil-wallet"></i>
                                            </div>
                                        </div>
                                        <div class="h4 fw-bold text-dark mb-1 tabular-nums">₦{{ number_format($netBalance, 2) }}</div>
                                        <p class="text-muted small mb-0">Inflow minus outflow</p>
                                    </div>
                                </div>
                            </div>

                            @php $appsWithModal = ['BillVault']; @endphp
                            @if (in_array(config('app.name'), $appsWithModal))
                                <div class="col-12 col-sm-6 col-xl-3">
                                    <div class="card dash-metric-card border-0 shadow-sm h-100 accent-info">
                                        <div class="card-body p-3 p-sm-4 d-flex flex-column justify-content-between">
                                            <div>
                                                <div class="d-flex align-items-start justify-content-between gap-2 mb-2">
                                                    <div class="text-xs fw-bold text-info text-uppercase">Wakanow Wallet</div>
                                                    <button type="button" class="btn btn-sm btn-soft-info rounded-3 px-2 py-1" id="checkBalanceBtn" title="Check Wakanow Balance">
                                                        <i class="uil-sync me-1"></i> Check
                                                    </button>
                                                </div>
                                                <div class="h4 fw-bold text-dark mb-1 tabular-nums" id="wakanowBalanceDisplay">₦0.00</div>
                                                <p class="text-muted small mb-2">Flight provider wallet</p>
                                            </div>
                                            <div>
                                                <span class="badge bg-soft-info text-info rounded-pill" id="wakanowCacheBadge" style="display:none;">Cached</span>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            @endif

                            <div class="col-12 col-sm-6 col-xl-3">
                                <div class="card dash-metric-card border-0 shadow-sm h-100 accent-success">
                                    <div class="card-body p-3 p-sm-4">
                                        <div class="d-flex align-items-start justify-content-between gap-2 mb-2">
                                            <div class="text-xs fw-bold text-success text-uppercase">Total Cash Inflow</div>
                                            <div class="metric-icon-sm bg-soft-success text-success">
                                                <i class="uil-arrow-down-left"></i>
                                            </div>
                                        </div>
                                        <div class="h4 fw-bold text-dark mb-1 tabular-nums">₦{{ number_format($cashInFlow, 2) }}</div>
                                        <p class="text-muted small mb-0">All deposits &amp; funding</p>
                                    </div>
                                </div>
                            </div>

                            <div class="col-12 col-sm-6 col-xl-3">
                                <div class="card dash-metric-card border-0 shadow-sm h-100 accent-danger">
                                    <div class="card-body p-3 p-sm-4">
                                        <div class="d-flex align-items-start justify-content-between gap-2 mb-2">
                                            <div class="text-xs fw-bold text-danger text-uppercase">Total Cash Outflow</div>
                                            <div class="metric-icon-sm bg-soft-danger text-danger">
                                                <i class="uil-arrow-up-right"></i>
                                            </div>
                                        </div>
                                        <div class="h4 fw-bold text-dark mb-1 tabular-nums">₦{{ number_format($totalDebit, 2) }}</div>
                                        <p class="text-muted small mb-0">All withdrawals &amp; debits</p>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- 3. Revenue Sweeps & Settlement Operations (Conditional Check) -->
                    @if ($isRevenueActive)
                        <div class="mb-4">
                            <div class="d-flex align-items-center justify-content-between mb-3">
                                <h5 class="fw-bold text-dark mb-0">Revenue Sweeps &amp; Settlements</h5>
                                <span class="text-muted small">Fee Settlement Health</span>
                            </div>

                            <div class="row g-3">
                                <div class="col-12 col-md-4">
                                    <div class="card dash-metric-card border-0 shadow-sm h-100 accent-success">
                                        <div class="card-body p-3 p-sm-4">
                                            <div class="d-flex align-items-start justify-content-between gap-2 mb-2">
                                                <div class="text-xs fw-bold text-success text-uppercase">Swept Today</div>
                                                <div class="metric-icon-sm bg-soft-success text-success">
                                                    <i class="uil-check-circle"></i>
                                                </div>
                                            </div>
                                            <div class="h4 fw-bold text-dark mb-1 tabular-nums">₦{{ number_format($revenueStats['total_swept_today'], 2) }}</div>
                                            <p class="text-muted small mb-0">Successfully swept fees today</p>
                                        </div>
                                    </div>
                                </div>

                                <div class="col-12 col-md-4">
                                    <div class="card dash-metric-card border-0 shadow-sm h-100 accent-warning">
                                        <div class="card-body p-3 p-sm-4">
                                            <div class="d-flex align-items-start justify-content-between gap-2 mb-2">
                                                <div class="text-xs fw-bold text-warning text-uppercase">Unsettled Exposure</div>
                                                <div class="metric-icon-sm bg-soft-warning text-warning">
                                                    <i class="uil-hourglass"></i>
                                                </div>
                                            </div>
                                            <div class="h4 fw-bold text-dark mb-1 tabular-nums">₦{{ number_format($revenueStats['unsettled_exposure'], 2) }}</div>
                                            <p class="text-muted small mb-0">Pending or failed fee sweeps</p>
                                        </div>
                                    </div>
                                </div>

                                <div class="col-12 col-md-4">
                                    <div class="card dash-metric-card border-0 shadow-sm h-100 accent-danger">
                                        <div class="card-body p-3 p-sm-4">
                                            <div class="d-flex align-items-start justify-content-between gap-2 mb-2">
                                                <div class="text-xs fw-bold text-danger text-uppercase">Open Discrepancies</div>
                                                <div class="metric-icon-sm bg-soft-danger text-danger">
                                                    <i class="uil-exclamation-octagon"></i>
                                                </div>
                                            </div>
                                            <div class="h4 fw-bold text-dark mb-1 tabular-nums">{{ number_format($revenueStats['open_discrepancies_count']) }}</div>
                                            <p class="text-muted small mb-0">Requires manual review / unblock</p>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    @endif

                    <!-- 4. Service Activity Statistics (Today) -->
                    <div class="mb-2">
                        <div class="d-flex align-items-center justify-content-between mb-3">
                            <h5 class="fw-bold text-dark mb-0">Service Activity (Today)</h5>
                            <span class="text-muted small">Transfers, Refunds &amp; Bills</span>
                        </div>

                        <div class="row g-3">
                            <div class="col-12 col-sm-6 col-xl-3">
                                <div class="card dash-metric-card border-0 shadow-sm h-100 accent-primary">
                                    <div class="card-body p-3 p-sm-4">
                                        <div class="d-flex align-items-start justify-content-between gap-2 mb-2">
                                            <div class="text-xs fw-bold text-primary text-uppercase">Successful Transfers</div>
                                            <div class="metric-icon-sm bg-soft-primary text-primary">
                                                <i class="uil-exchange"></i>
                                            </div>
                                        </div>
                                        <div class="h4 fw-bold text-dark mb-1 tabular-nums">{{ number_format($successfulTransfers) }}</div>
                                        <p class="text-muted small mb-0">Processed successfully today</p>
                                    </div>
                                </div>
                            </div>

                            <div class="col-12 col-sm-6 col-xl-3">
                                <div class="card dash-metric-card border-0 shadow-sm h-100 accent-danger">
                                    <div class="card-body p-3 p-sm-4">
                                        <div class="d-flex align-items-start justify-content-between gap-2 mb-2">
                                            <div class="text-xs fw-bold text-danger text-uppercase">Failed Transfers</div>
                                            <div class="metric-icon-sm bg-soft-danger text-danger">
                                                <i class="uil-times-circle"></i>
                                            </div>
                                        </div>
                                        <div class="h4 fw-bold text-dark mb-1 tabular-nums">{{ number_format($failedTransfers) }}</div>
                                        <p class="text-muted small mb-0">Failed transfers today</p>
                                    </div>
                                </div>
                            </div>

                            <div class="col-12 col-sm-6 col-xl-3">
                                <div class="card dash-metric-card border-0 shadow-sm h-100 accent-warning">
                                    <div class="card-body p-3 p-sm-4">
                                        <div class="d-flex align-items-start justify-content-between gap-2 mb-2">
                                            <div class="text-xs fw-bold text-warning text-uppercase">Transfer Refunds</div>
                                            <div class="metric-icon-sm bg-soft-warning text-warning">
                                                <i class="uil-redo"></i>
                                            </div>
                                        </div>
                                        <div class="h4 fw-bold text-dark mb-1 tabular-nums">{{ number_format($failedTransferRefunds) }}</div>
                                        <p class="text-muted small mb-0">Refunds issued today</p>
                                    </div>
                                </div>
                            </div>

                            <div class="col-12 col-sm-6 col-xl-3">
                                <div class="card dash-metric-card border-0 shadow-sm h-100 accent-success">
                                    <div class="card-body p-3 p-sm-4">
                                        <div class="d-flex align-items-start justify-content-between gap-2 mb-2">
                                            <div class="text-xs fw-bold text-success text-uppercase">Successful Bills</div>
                                            <div class="metric-icon-sm bg-soft-success text-success">
                                                <i class="uil-receipt"></i>
                                            </div>
                                        </div>
                                        <div class="h4 fw-bold text-dark mb-1 tabular-nums">{{ number_format($todaySuccessfulBillTransaction) }}</div>
                                        <p class="text-muted small mb-0">Bills paid successfully today</p>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                </div>
            </div>
        </div>
    </div>

    <style>
        .dash-metric-card {
            border-radius: 14px;
            border-left: 4px solid #6c757d !important;
            transition: transform 0.18s ease, box-shadow 0.18s ease;
        }
        .dash-metric-card:hover {
            transform: translateY(-2px);
            box-shadow: 0 0.5rem 1.25rem rgba(15, 23, 42, 0.08) !important;
        }
        .dash-metric-card.accent-primary { border-left-color: #3b82f6 !important; }
        .dash-metric-card.accent-success { border-left-color: #10b981 !important; }
        .dash-metric-card.accent-info { border-left-color: #06b6d4 !important; }
        .dash-metric-card.accent-warning { border-left-color: #f59e0b !important; }
        .dash-metric-card.accent-danger { border-left-color: #ef4444 !important; }

        .metric-icon {
            width: 48px;
            height: 48px;
            border-radius: 12px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            font-size: 24px;
            flex-shrink: 0;
        }
        .metric-icon-sm {
            width: 34px;
            height: 34px;
            border-radius: 10px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            font-size: 18px;
            flex-shrink: 0;
        }
        .bg-soft-primary { background-color: rgba(59, 130, 246, 0.12) !important; }
        .bg-soft-success { background-color: rgba(16, 185, 129, 0.12) !important; }
        .bg-soft-info { background-color: rgba(6, 182, 212, 0.12) !important; }
        .bg-soft-warning { background-color: rgba(245, 158, 11, 0.14) !important; }
        .bg-soft-danger { background-color: rgba(239, 68, 68, 0.12) !important; }
        .btn-soft-info {
            background-color: rgba(6, 182, 212, 0.14);
            color: #0891b2;
            border: 1px solid rgba(6, 182, 212, 0.25);
        }
        .btn-soft-info:hover {
            background-color: #06b6d4;
            color: #fff;
        }
        .tabular-nums {
            font-variant-numeric: tabular-nums;
        }
    </style>
@endsection

@push('scripts')
    <script>
        // Auto-refresh dashboard every 5 minutes
        setInterval(function() {
            location.reload();
        }, 300000);

        // Wakanow Wallet Balance Check Script
        document.addEventListener('DOMContentLoaded', () => {
            const nairaSymbol = '\u20A6';
            const balanceUrl = "{{ route('admin.wakanow.balance') }}";
            const checkBalanceBtn = document.getElementById('checkBalanceBtn');
            const refreshBalanceBtn = document.getElementById('refreshBalanceBtn');
            const wakanowBalanceModalEl = document.getElementById('wakanowBalanceModal');
            let wakanowBalanceModal = null;
            const wakanowBalanceDisplay = document.getElementById('wakanowBalanceDisplay');
            const wakanowCacheBadge = document.getElementById('wakanowCacheBadge');

            const getModal = () => {
                if (wakanowBalanceModal) return wakanowBalanceModal;
                const bootstrapObj = window.bootstrap || (typeof bootstrap !== 'undefined' ? bootstrap : null);
                if (wakanowBalanceModalEl && bootstrapObj && typeof bootstrapObj.Modal === 'function') {
                    wakanowBalanceModal = new bootstrapObj.Modal(wakanowBalanceModalEl);
                }
                return wakanowBalanceModal;
            };

            function formatNaira(amount) {
                return nairaSymbol + new Intl.NumberFormat('en-NG', {
                    minimumFractionDigits: 2,
                    maximumFractionDigits: 2
                }).format(parseFloat(amount || 0));
            }

            function updateCard(balance, cached = false) {
                if (wakanowBalanceDisplay) {
                    wakanowBalanceDisplay.textContent = formatNaira(balance);
                }
                if (wakanowCacheBadge) {
                    wakanowCacheBadge.style.display = 'inline-block';
                    wakanowCacheBadge.textContent = cached ? 'Cached' : 'Live';
                }
            }

            function fetchWakanowBalance() {
                if (!wakanowBalanceDisplay) return;
                showLoading(true);

                fetch(balanceUrl)
                    .then(response => response.json())
                    .then(data => {
                        showLoading(false);
                        if (data.success) {
                            updateCard(data.balance, data.cached);
                            document.getElementById('balanceAmount').textContent = formatNaira(data.balance);
                            document.getElementById('balanceMeta').textContent = 'Last updated: ' + new Date().toLocaleTimeString();
                            document.getElementById('cacheStatus').textContent = data.cached ? '(Cached)' : '(Fresh from API)';
                            showContent('balanceContent');
                        } else {
                            document.getElementById('errorMessage').textContent = data.message || 'Failed to fetch balance';
                            showContent('balanceError');
                        }
                    })
                    .catch(error => {
                        showLoading(false);
                        document.getElementById('errorMessage').textContent = 'Network error. Please try again.';
                        showContent('balanceError');
                    });
            }

            function showLoading(show) {
                document.getElementById('balanceLoading').style.display = show ? 'block' : 'none';
                document.getElementById('balanceContent').style.display = 'none';
                document.getElementById('balanceError').style.display = 'none';
            }

            function showContent(contentId) {
                document.getElementById('balanceLoading').style.display = 'none';
                document.getElementById('balanceContent').style.display = contentId === 'balanceContent' ? 'block' : 'none';
                document.getElementById('balanceError').style.display = contentId === 'balanceError' ? 'block' : 'none';
            }

            if (checkBalanceBtn) {
                checkBalanceBtn.addEventListener('click', function() {
                    const modal = getModal();
                    if (modal) modal.show();
                    fetchWakanowBalance();
                });
            }

            if (refreshBalanceBtn) {
                refreshBalanceBtn.addEventListener('click', function() {
                    fetchWakanowBalance();
                });
            }
        });
    </script>
@endpush
