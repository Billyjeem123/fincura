@extends('dashboard.layout.sms')

@section('content')
    <div class="wrapper sweeps-redesign">
        <div class="content-page sms-page">
            <div class="content">
                <div class="container-fluid py-2">

                    <!-- Page Header -->
                    <div class="page-header-bar d-flex flex-column flex-lg-row align-items-lg-center justify-content-between gap-3 mb-4">
                        <div>
                            <div class="d-flex align-items-center gap-2 mb-1">
                                <h4 class="page-title text-dark fw-bold mb-0">Revenue Sweeps &amp; Settlement Reconciliation</h4>
                                <span class="badge rounded-pill bg-success-subtle text-success border border-success-subtle px-2 py-1 small">
                                    SafeHaven Isolated Ledger
                                </span>
                            </div>
                            <p class="text-muted mb-0 small">
                                Monitor multi-service fee sweeps (bills, virtual cards, betting, flights), replay failed transfers, and audit wallet reconciliation events.
                            </p>
                        </div>

                        <div class="d-flex flex-wrap align-items-center gap-2">
                            <form action="{{ route('revenue.sweeps.reconcile.bulk') }}" method="POST" class="d-inline"
                                  onsubmit="return confirm('Reconcile all Needs Review sweeps older than 2 minutes against SafeHaven?');">
                                @csrf
                                <button type="submit" class="btn btn-warning text-dark fw-semibold btn-sm px-3 py-2 shadow-sm">
                                    <i class="uil-sync me-1"></i> Bulk Reconcile Needs Review
                                </button>
                            </form>
                        </div>
                    </div>

                    <!-- Flash Alerts -->
                    @foreach (['success' => 'uil-check-circle', 'warning' => 'uil-exclamation-triangle', 'error' => 'uil-times-circle', 'info' => 'uil-info-circle'] as $flashKey => $icon)
                        @if (session($flashKey))
                            @php $bsType = $flashKey === 'error' ? 'danger' : $flashKey; @endphp
                            <div class="alert alert-{{ $bsType }} alert-dismissible fade show border-0 shadow-sm d-flex align-items-center gap-2 py-2 px-3 mb-3" role="alert">
                                <i class="{{ $icon }} fs-5"></i>
                                <div class="small fw-medium flex-grow-1">{{ session($flashKey) }}</div>
                                <button type="button" class="btn-close btn-sm" data-bs-dismiss="alert" aria-label="Close"></button>
                            </div>
                        @endif
                    @endforeach

                    <!-- KPI Cards -->
                    <div class="row g-3 mb-4">
                        <div class="col-sm-6 col-xl-3">
                            <div class="card kpi-card kpi-success h-100 shadow-sm">
                                <div class="card-body d-flex align-items-start justify-content-between gap-2">
                                    <div>
                                        <span class="kpi-label text-success">Swept Today</span>
                                        <div class="kpi-value text-dark mt-1">₦{{ number_format((float) $total_swept_today, 2) }}</div>
                                        <div class="kpi-sub text-muted mt-1">
                                            All-Time: <span class="fw-semibold text-dark">₦{{ number_format((float) $total_swept_all_time, 2) }}</span>
                                        </div>
                                    </div>
                                    <div class="kpi-icon bg-success-subtle text-success">
                                        <i class="uil-money-withdrawal"></i>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="col-sm-6 col-xl-3">
                            <div class="card kpi-card kpi-info h-100 shadow-sm">
                                <div class="card-body d-flex align-items-start justify-content-between gap-2">
                                    <div>
                                        <span class="kpi-label text-info">Unsettled Exposure</span>
                                        <div class="kpi-value text-dark mt-1">₦{{ number_format((float) $unsettled_exposure, 2) }}</div>
                                        <div class="kpi-sub text-muted mt-1">Uninitiated, Pending, Failed &amp; Review</div>
                                    </div>
                                    <div class="kpi-icon bg-info-subtle text-info">
                                        <i class="uil-clock-eight"></i>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="col-sm-6 col-xl-3">
                            <div class="card kpi-card kpi-warning h-100 shadow-sm">
                                <div class="card-body d-flex align-items-start justify-content-between gap-2">
                                    <div>
                                        <span class="kpi-label text-warning">Needs Review</span>
                                        <div class="kpi-value text-dark mt-1">{{ number_format($needs_review_count) }}</div>
                                        <div class="kpi-sub text-muted mt-1">Awaiting SafeHaven Status Check</div>
                                    </div>
                                    <div class="kpi-icon bg-warning-subtle text-warning">
                                        <i class="uil-search-alt"></i>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="col-sm-6 col-xl-3">
                            <div class="card kpi-card kpi-danger h-100 shadow-sm">
                                <div class="card-body d-flex align-items-start justify-content-between gap-2">
                                    <div>
                                        <span class="kpi-label text-danger">Open Discrepancies</span>
                                        <div class="kpi-value text-dark mt-1">{{ number_format($open_discrepancies_count) }}</div>
                                        <div class="kpi-sub text-muted mt-1">
                                            Failed Sweeps: <span class="fw-semibold text-danger">{{ number_format($failed_count) }}</span>
                                        </div>
                                    </div>
                                    <div class="kpi-icon bg-danger-subtle text-danger">
                                        <i class="uil-exclamation-octagon"></i>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Main Tabbed Panel -->
                    <div class="card border-0 shadow-sm main-panel-card">
                        <div class="card-header bg-white border-bottom px-3 pt-3 pb-0">
                            <ul class="nav nav-tabs sweeps-tabs border-bottom-0" id="reconciliationTabs" role="tablist">
                                <li class="nav-item" role="presentation">
                                    <a href="#tab-sweeps" id="nav-tab-sweeps" data-bs-toggle="tab" role="tab"
                                       aria-controls="tab-sweeps" aria-selected="true" class="nav-link active">
                                        <i class="uil-money-withdrawal me-1"></i>
                                        Revenue Sweeps &amp; Settlements
                                    </a>
                                </li>
                                <li class="nav-item" role="presentation">
                                    <a href="#tab-discrepancies" id="nav-tab-discrepancies" data-bs-toggle="tab" role="tab"
                                       aria-controls="tab-discrepancies" aria-selected="false" class="nav-link">
                                        <i class="uil-exclamation-octagon me-1"></i>
                                        Financial Discrepancies
                                        @if ($open_discrepancies_count > 0)
                                            <span class="badge rounded-pill bg-danger ms-1">{{ $open_discrepancies_count }}</span>
                                        @endif
                                    </a>
                                </li>
                            </ul>
                        </div>

                        <div class="card-body p-3 p-md-4">
                            <div class="tab-content">
                                <!-- TAB 1: Revenue Sweeps DataTable -->
                                <div class="tab-pane fade show active" id="tab-sweeps" role="tabpanel" aria-labelledby="nav-tab-sweeps">
                                    <div class="filter-toolbar d-flex flex-wrap align-items-end justify-content-between gap-2 mb-3">
                                        <div class="d-flex flex-wrap align-items-end gap-2">
                                            <div class="filter-group">
                                                <label for="filter-sweep-status" class="form-label fw-semibold text-muted small mb-1">Sweep Status</label>
                                                <select id="filter-sweep-status" class="form-select form-select-sm">
                                                    <option value="">All Sweepable Transactions</option>
                                                    <option value="unsettled">All Unsettled (Needs Review / Failed / Pending)</option>
                                                    <option value="needs_review">Needs Review</option>
                                                    <option value="failed">Failed</option>
                                                    <option value="pending">Pending / In-Flight</option>
                                                    <option value="uninitiated">Uninitiated (Never Dispatched)</option>
                                                    <option value="processing">Processing</option>
                                                    <option value="completed">Completed</option>
                                                    <option value="skipped_auto_sweep">Skipped (Auto-Sweep Active)</option>
                                                </select>
                                            </div>

                                            <div class="filter-group">
                                                <label for="filter-sweep-category" class="form-label fw-semibold text-muted small mb-1">Service Category</label>
                                                <select id="filter-sweep-category" class="form-select form-select-sm">
                                                    <option value="">All Services</option>
                                                    @foreach (\App\Services\SweepConstants::SERVICES as $svc)
                                                        <option value="{{ $svc }}">{{ ucwords(str_replace('_', ' ', $svc)) }}</option>
                                                    @endforeach
                                                </select>
                                            </div>
                                        </div>

                                        <button type="button" id="btn-reload-sweeps" class="btn btn-light border btn-sm px-3">
                                            <i class="uil-refresh me-1"></i> Refresh
                                        </button>
                                    </div>

                                    <div class="table-responsive sweeps-table-wrap">
                                        <table id="sweeps-datatable" class="table table-hover table-centered align-middle w-100 mb-0">
                                            <thead class="table-light">
                                            <tr>
                                                <th>TX ID</th>
                                                <th>User</th>
                                                <th>Service / Ref</th>
                                                <th>Sweep Total</th>
                                                <th>Sub-Account → Revenue</th>
                                                <th>Sweep Status</th>
                                                <th>Date</th>
                                                <th>Actions</th>
                                            </tr>
                                            </thead>
                                            <tbody></tbody>
                                        </table>
                                    </div>
                                </div>

                                <!-- TAB 2: Financial Discrepancies DataTable -->
                                <div class="tab-pane fade" id="tab-discrepancies" role="tabpanel" aria-labelledby="nav-tab-discrepancies">
                                    <div class="filter-toolbar d-flex flex-wrap align-items-end justify-content-between gap-2 mb-3">
                                        <div class="filter-group">
                                            <label for="filter-discrepancy-status" class="form-label fw-semibold text-muted small mb-1">Discrepancy Status</label>
                                            <select id="filter-discrepancy-status" class="form-select form-select-sm">
                                                <option value="open" selected>Open (Blocked Users)</option>
                                                <option value="resolved">Resolved (Includes Auto-Healed)</option>
                                                <option value="">All Discrepancies</option>
                                            </select>
                                        </div>

                                        <button type="button" id="btn-reload-discrepancies" class="btn btn-light border btn-sm px-3">
                                            <i class="uil-refresh me-1"></i> Refresh
                                        </button>
                                    </div>

                                    <div class="table-responsive sweeps-table-wrap">
                                        <table id="discrepancies-datatable" class="table table-hover table-centered align-middle w-100 mb-0">
                                            <thead class="table-light">
                                            <tr>
                                                <th>ID</th>
                                                <th>User</th>
                                                <th>Discrepancy Type</th>
                                                <th>Required vs SafeHaven</th>
                                                <th>Reference / VA</th>
                                                <th>Status</th>
                                                <th>Logged At</th>
                                                <th>Actions</th>
                                            </tr>
                                            </thead>
                                            <tbody></tbody>
                                        </table>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Sweep & Discrepancy Payload Inspector Modal -->
                    <div class="modal fade" id="sweepInspectModal" tabindex="-1" aria-hidden="true">
                        <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
                            <div class="modal-content border-0 shadow-lg">
                                <div class="modal-header bg-light border-bottom py-3">
                                    <h5 class="modal-title fw-bold text-dark fs-6 mb-0">
                                        <i class="uil-file-search-alt text-success me-1"></i>
                                        <span id="inspect-modal-heading">Sweep Audit Details</span>
                                        <span class="badge bg-dark ms-1" id="inspect-tx-id"></span>
                                    </h5>
                                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                                </div>
                                <div class="modal-body p-4">
                                    <div class="row g-3 mb-3">
                                        <div class="col-md-5">
                                            <div class="inspect-meta-box">
                                                <small class="text-muted text-uppercase fw-semibold d-block">User</small>
                                                <div class="fw-bold text-dark text-truncate" id="inspect-user">---</div>
                                                <small class="text-muted text-break" id="inspect-email">---</small>
                                            </div>
                                        </div>
                                        <div class="col-md-3">
                                            <div class="inspect-meta-box">
                                                <small class="text-muted text-uppercase fw-semibold d-block" id="inspect-amount-label">Sweep Amount</small>
                                                <div class="fw-bold text-success fs-5 tabular-nums" id="inspect-total">---</div>
                                            </div>
                                        </div>
                                        <div class="col-md-4">
                                            <div class="inspect-meta-box">
                                                <small class="text-muted text-uppercase fw-semibold d-block" id="inspect-ref-label">Sweep Reference</small>
                                                <div class="fw-semibold text-dark small text-break" id="inspect-ref">---</div>
                                            </div>
                                        </div>
                                    </div>

                                    <div id="inspect-error-box" class="alert alert-danger border-0 d-none mb-3">
                                        <strong class="d-block small mb-1">
                                            <i class="uil-exclamation-triangle me-1"></i>
                                            <span id="inspect-error-label">Sweep Error Message:</span>
                                        </strong>
                                        <span class="small" id="inspect-error-text"></span>
                                    </div>

                                    <div class="d-flex align-items-center justify-content-between mb-2">
                                        <label class="form-label fw-bold text-muted small text-uppercase mb-0" id="inspect-payload-label">
                                            SafeHaven Metadata &amp; Provider Payload
                                        </label>
                                        <button type="button" id="btn-copy-inspect-json" class="btn btn-outline-secondary btn-xs">
                                            <i class="uil-copy me-1"></i> Copy JSON
                                        </button>
                                    </div>
                                    <pre id="inspect-meta-json" class="bg-dark text-light p-3 rounded-3 small mb-0" style="max-height: 360px; overflow-y: auto;"></pre>
                                </div>
                                <div class="modal-footer bg-light border-top py-2">
                                    <button type="button" class="btn btn-secondary btn-sm px-3" data-bs-dismiss="modal">Close</button>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Resolve Discrepancy Modal -->
                    <div class="modal fade" id="resolveDiscrepancyModal" tabindex="-1" aria-hidden="true">
                        <div class="modal-dialog modal-dialog-centered">
                            <form id="resolveDiscrepancyForm" method="POST">
                                @csrf
                                <div class="modal-content border-0 shadow-lg">
                                    <div class="modal-header bg-light border-bottom">
                                        <h5 class="modal-title fw-bold fs-6 mb-0">
                                            <i class="uil-unlock text-success me-1"></i> Resolve Discrepancy &amp; Unblock User
                                        </h5>
                                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                                    </div>
                                    <div class="modal-body p-4">
                                        <p class="mb-3 small">
                                            You are marking this discrepancy resolved and unblocking <strong id="resolve-user-name" class="text-dark"></strong>.
                                        </p>
                                        <div class="alert alert-danger bg-danger-subtle text-danger border-0 small mb-3">
                                            <strong class="d-block mb-1">Recorded Issue:</strong>
                                            <span id="resolve-error-msg"></span>
                                        </div>
                                        <label for="resolve-note-input" class="form-label fw-semibold small">
                                            Admin Resolution Note <span class="text-danger">*</span>
                                        </label>
                                        <textarea id="resolve-note-input" name="resolution_note" class="form-control" rows="3" minlength="5" maxlength="500" required
                                                  placeholder="e.g., Confirmed SafeHaven deposit settled and replayed sweep successfully."></textarea>
                                        <div class="form-text small">Minimum 5 characters. Saved permanently to the discrepancy audit trail.</div>
                                    </div>
                                    <div class="modal-footer bg-light border-top">
                                        <button type="button" class="btn btn-light border btn-sm px-3" data-bs-dismiss="modal">Cancel</button>
                                        <button type="submit" id="btn-submit-resolve" class="btn btn-success btn-sm px-3 fw-semibold">
                                            Confirm Resolve &amp; Unblock
                                        </button>
                                    </div>
                                </div>
                            </form>
                        </div>
                    </div>

                    <!-- Force Sync Wallet to SafeHaven Modal (High-Impact Action) -->
                    <div class="modal fade" id="forceSyncWalletModal" tabindex="-1" aria-hidden="true">
                        <div class="modal-dialog modal-dialog-centered">
                            <form id="forceSyncWalletForm" method="POST">
                                @csrf
                                <div class="modal-content border-0 shadow">
                                    <div class="modal-header bg-danger text-white py-3">
                                        <h5 class="modal-title fw-bold text-white">
                                            <i class="uil-exclamation-triangle me-1"></i> Force Sync Local Wallet to SafeHaven
                                        </h5>
                                        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                                    </div>
                                    <div class="modal-body p-4">
                                        <div class="alert alert-danger border-danger mb-3">
                                            <div class="d-flex align-items-start gap-2">
                                                <i class="uil-exclamation-circle fs-4 mt-1 flex-shrink-0"></i>
                                                <div class="small">
                                                    <strong class="d-block mb-1">High-Impact Financial Action — Read Before Proceeding:</strong>
                                                    <ul class="mb-0 ps-3">
                                                        <li>Directly <strong>overwrites the user's app wallet balance</strong> to match their live spendable SafeHaven balance (<code>Live SafeHaven − Pending Sweeps</code>).</li>
                                                        <li>Records an immediate <strong>credit or debit transaction</strong> (<code>MANUAL-SYNC-...</code>) with exact <code>amount_before</code> and <code>amount_after</code> on the user's ledger.</li>
                                                        <li>Automatically marks open balance discrepancies as <strong>Resolved</strong> and unblocks the user.</li>
                                                        <li><strong>Cannot be automatically undone.</strong> Run normal <em>Reconcile Wallet</em> first unless you have verified the SafeHaven statement.</li>
                                                    </ul>
                                                </div>
                                            </div>
                                        </div>

                                        <div class="bg-light rounded p-3 mb-3 small">
                                            <div class="mb-1"><strong>User:</strong> <span id="force-sync-user-name"></span></div>
                                            <div class="mb-1">
                                                <strong>Recorded App Bal:</strong> <span id="force-sync-local-bal" class="fw-semibold"></span>
                                                &nbsp;|&nbsp;
                                                <strong>SafeHaven Bal:</strong> <span id="force-sync-provider-bal" class="fw-semibold"></span>
                                            </div>
                                            <div class="text-muted mt-1" id="force-sync-error-msg"></div>
                                        </div>

                                        <div class="mb-3">
                                            <label class="form-label fw-semibold small">Audit Reason <span class="text-danger">*</span></label>
                                            <textarea name="reason"
                                                      class="form-control form-control-sm"
                                                      rows="3"
                                                      minlength="5"
                                                      maxlength="500"
                                                      required
                                                      placeholder="Explain why you are force-syncing this wallet to SafeHaven (recorded in FinancialDiscrepancy & TransactionLog audit trail)..."></textarea>
                                        </div>

                                        <div class="form-check">
                                            <input class="form-check-input" type="checkbox" value="1" id="confirmForceSyncCheckbox" name="confirm_force_sync" required>
                                            <label class="form-check-label small fw-semibold text-danger" for="confirmForceSyncCheckbox">
                                                I understand the implication and confirm overwriting the user's local wallet to match live SafeHaven funds.
                                            </label>
                                        </div>
                                    </div>
                                    <div class="modal-footer bg-light py-2">
                                        <button type="button" class="btn btn-light border btn-sm px-3" data-bs-dismiss="modal">Cancel</button>
                                        <button type="submit" id="btn-submit-force-sync" class="btn btn-danger btn-sm px-3 fw-semibold">
                                            <i class="uil-exclamation-triangle me-1"></i> Confirm Force Sync
                                        </button>
                                    </div>
                                </div>
                            </form>
                        </div>
                    </div>

                    <!-- Hidden Action Form for Reconcile / Replay / Wallet Reconciliation -->
                    <form id="sweepActionForm" method="POST" class="d-none">
                        @csrf
                    </form>

                </div>
            </div>
        </div>
    </div>

    <style>
        .sweeps-redesign .tabular-nums,
        .sweeps-redesign .kpi-value {
            font-variant-numeric: tabular-nums;
        }

        /* KPI Cards */
        .sweeps-redesign .kpi-card {
            border: 1px solid #eef0f4;
            border-radius: 10px;
            border-left-width: 4px;
            transition: transform 0.15s ease, box-shadow 0.15s ease;
        }
        .sweeps-redesign .kpi-card:hover {
            transform: translateY(-2px);
        }
        .sweeps-redesign .kpi-success { border-left-color: #198754; }
        .sweeps-redesign .kpi-info    { border-left-color: #0dcaf0; }
        .sweeps-redesign .kpi-warning { border-left-color: #f59e0b; }
        .sweeps-redesign .kpi-danger  { border-left-color: #dc3545; }

        .sweeps-redesign .kpi-label {
            font-size: 0.72rem;
            font-weight: 700;
            letter-spacing: 0.04em;
            text-transform: uppercase;
        }
        .sweeps-redesign .kpi-value {
            font-size: 1.45rem;
            font-weight: 700;
            line-height: 1.25;
        }
        .sweeps-redesign .kpi-sub {
            font-size: 0.78rem;
        }
        .sweeps-redesign .kpi-icon {
            width: 38px;
            height: 38px;
            border-radius: 8px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            font-size: 1.15rem;
            flex-shrink: 0;
        }

        /* Main Panel & Tabs */
        .sweeps-redesign .main-panel-card {
            border-radius: 10px;
            overflow: hidden;
        }
        .sweeps-redesign .sweeps-tabs .nav-link {
            color: #6c757d;
            font-weight: 600;
            font-size: 0.9rem;
            border: none;
            border-bottom: 2px solid transparent;
            padding: 0.65rem 1rem;
        }
        .sweeps-redesign .sweeps-tabs .nav-link:hover {
            color: #198754;
        }
        .sweeps-redesign .sweeps-tabs .nav-link.active {
            color: #198754;
            background: transparent;
            border-bottom-color: #198754;
        }

        /* Filter Toolbar */
        .sweeps-redesign .filter-group {
            min-width: 220px;
        }

        /* Permanent Table & Action Button Fixes */
        /* Keep table aligned with theme's native .table-centered layout */
        .sweeps-redesign .table-responsive {
            overflow-x: auto;
            -webkit-overflow-scrolling: touch;
        }
        .sweeps-redesign #sweeps-datatable,
        .sweeps-redesign #discrepancies-datatable {
            width: 100% !important;
            margin: 0 !important;
        }
        .sweeps-redesign #sweeps-datatable thead th,
        .sweeps-redesign #discrepancies-datatable thead th {
            font-size: 0.75rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.02em;
            white-space: nowrap;
            vertical-align: middle;
        }
        .sweeps-redesign #sweeps-datatable tbody td,
        .sweeps-redesign #discrepancies-datatable tbody td {
            font-size: 0.84rem;
            vertical-align: middle;
            white-space: normal;
        }

        /* Keep ID, Status badge, and Date on clean single lines */
        .sweeps-redesign #sweeps-datatable td:nth-child(1),
        .sweeps-redesign #sweeps-datatable td:nth-child(6),
        .sweeps-redesign #sweeps-datatable td:nth-child(7),
        .sweeps-redesign #discrepancies-datatable td:nth-child(1),
        .sweeps-redesign #discrepancies-datatable td:nth-child(6),
        .sweeps-redesign #discrepancies-datatable td:nth-child(7) {
            white-space: nowrap;
        }

        /* Compact .btn-xs (Bootstrap 5 does not include .btn-xs) */
        .btn-xs {
            padding: 0.22rem 0.5rem !important;
            font-size: 0.74rem !important;
            font-weight: 600 !important;
            line-height: 1.3 !important;
            border-radius: 5px !important;
            white-space: nowrap !important;
            display: inline-flex;
            align-items: center;
            gap: 0.25rem;
        }

        /* Wrap action buttons cleanly inside the Actions cell without clipping */
        .sweeps-redesign #sweeps-datatable td:last-child .d-flex,
        .sweeps-redesign #discrepancies-datatable td:last-child .d-flex {
            flex-wrap: wrap !important;
            justify-content: center;
            gap: 0.3rem !important;
        }

        /* Inspector Modal Meta Cards */
        .sweeps-redesign .inspect-meta-box {
            background: #f8f9fa;
            border: 1px solid #eef0f4;
            border-radius: 8px;
            padding: 0.7rem 0.85rem;
            height: 100%;
        }

        /* DataTables Pagination & Controls Spacing */
        .sweeps-redesign .dataTables_wrapper .row:first-child {
            padding: 0.65rem 0.85rem 0.35rem;
        }
        .sweeps-redesign .dataTables_wrapper .row:last-child {
            padding: 0.55rem 0.85rem 0.75rem;
        }
    </style>
@endsection

@push('scripts')
    <script src="https://cdn.datatables.net/1.13.6/js/jquery.dataTables.min.js"></script>
    <script src="https://cdn.datatables.net/1.13.6/js/dataTables.bootstrap5.min.js"></script>

    <script>
        $(document).ready(function () {
            const ACTIVE_TAB_KEY = 'revenue_sweeps_active_tab';

            // 1. Revenue Sweeps DataTable
            const sweepsTable = $('#sweeps-datatable').DataTable({
                processing: true,
                serverSide: true,
                autoWidth: false,
                ajax: {
                    url: "{{ route('revenue.sweeps.data') }}",
                    data: function (d) {
                        d.sweep_status = $('#filter-sweep-status').val();
                        d.category     = $('#filter-sweep-category').val();
                    }
                },
                order: [[6, 'desc']],
                columns: [
                    { data: 'id', name: 'id' },
                    { data: 'user_info', name: 'user_info' },
                    { data: 'service_info', name: 'category' },
                    { data: 'amount_breakdown', name: 'amount' },
                    { data: 'accounts_info', name: 'fee_sweep_reference' },
                    { data: 'sweep_status_badge', name: 'fee_sweep_status' },
                    { data: 'created_at', name: 'created_at' },
                    { data: 'actions', orderable: false, searchable: false },
                ]
            });

            $('#filter-sweep-status, #filter-sweep-category').on('change', function () {
                sweepsTable.ajax.reload();
            });

            $('#btn-reload-sweeps').on('click', function () {
                sweepsTable.ajax.reload(null, false);
            });

            // 2. Financial Discrepancies DataTable
            const discrepanciesTable = $('#discrepancies-datatable').DataTable({
                processing: true,
                serverSide: true,
                autoWidth: false,
                ajax: {
                    url: "{{ route('revenue.sweeps.discrepancies.data') }}",
                    data: function (d) {
                        d.discrepancy_status = $('#filter-discrepancy-status').val();
                    }
                },
                order: [[6, 'desc']],
                columns: [
                    { data: 'id', name: 'id' },
                    { data: 'user_info', name: 'user_info' },
                    { data: 'type_formatted', name: 'discrepancy_type' },
                    { data: 'amounts_comparison', name: 'required_amount' },
                    { data: 'reference_info', name: 'sweep_reference' },
                    { data: 'status_badge', name: 'status' },
                    { data: 'created_at', name: 'created_at' },
                    { data: 'actions', orderable: false, searchable: false },
                ]
            });

            $('#filter-discrepancy-status').on('change', function () {
                discrepanciesTable.ajax.reload();
            });

            $('#btn-reload-discrepancies').on('click', function () {
                discrepanciesTable.ajax.reload(null, false);
            });

            // 3. Persist Active Tab across redirects & adjust DataTable columns on switch
            const savedTab = window.location.hash || sessionStorage.getItem(ACTIVE_TAB_KEY);
            if (savedTab && $('#reconciliationTabs a[href="' + savedTab + '"]').length) {
                bootstrap.Tab.getOrCreateInstance(document.querySelector('#reconciliationTabs a[href="' + savedTab + '"]')).show();
            }

            $('#reconciliationTabs a[data-bs-toggle="tab"]').on('shown.bs.tab', function (e) {
                const target = $(e.target).attr('href');
                sessionStorage.setItem(ACTIVE_TAB_KEY, target);
                $.fn.dataTable.tables({ visible: true, api: true }).columns.adjust();
            });

            // 4. Shared Inspector Modal Builder (Tab 1 Sweeps + Tab 2 Discrepancies)
            function openInspectModal(btn, config) {
                $('#inspect-modal-heading').text(config.heading);
                $('#inspect-amount-label').text(config.amountLabel);
                $('#inspect-ref-label').text(config.refLabel);
                $('#inspect-error-label').text(config.errorLabel);
                $('#inspect-payload-label').text(config.payloadLabel);

                $('#inspect-tx-id').text(config.idPrefix + btn.data('id'));
                $('#inspect-user').text(btn.data('user') || 'N/A');
                $('#inspect-email').text(btn.data('email') || 'N/A');
                $('#inspect-total').text(btn.data('total') || '---');
                $('#inspect-ref').text(btn.data('ref') || 'N/A');

                const err = btn.data('error');
                if (err) {
                    $('#inspect-error-text').text(err);
                    $('#inspect-error-box').removeClass('d-none');
                } else {
                    $('#inspect-error-box').addClass('d-none');
                }

                const rawMeta = btn.attr('data-meta') || '{}';
                try {
                    $('#inspect-meta-json').text(JSON.stringify(JSON.parse(rawMeta), null, 2));
                } catch (e) {
                    $('#inspect-meta-json').text(rawMeta);
                }

                bootstrap.Modal.getOrCreateInstance(document.getElementById('sweepInspectModal')).show();
            }

            $('#sweeps-datatable tbody').on('click', '.inspect-sweep', function () {
                openInspectModal($(this), {
                    heading: 'Sweep Audit Details',
                    idPrefix: '#TX-',
                    amountLabel: 'Sweep Amount',
                    refLabel: 'Sweep Reference',
                    errorLabel: 'Sweep Error Message:',
                    payloadLabel: 'SafeHaven Metadata & Provider Payload',
                });
            });

            $('#discrepancies-datatable tbody').on('click', '.inspect-discrepancy', function () {
                openInspectModal($(this), {
                    heading: 'Discrepancy Audit Details',
                    idPrefix: '#DISC-',
                    amountLabel: 'Variance / Required',
                    refLabel: 'Reconciliation Ref',
                    errorLabel: 'Recorded Issue / Summary:',
                    payloadLabel: 'Reconciliation Audit Trail & Snapshots',
                });
            });

            // Copy JSON helper inside Inspector Modal
            $('#btn-copy-inspect-json').on('click', function () {
                const btn  = $(this);
                const text = $('#inspect-meta-json').text();
                navigator.clipboard?.writeText(text).then(function () {
                    const original = btn.html();
                    btn.html('<i class="uil-check me-1"></i> Copied');
                    setTimeout(function () { btn.html(original); }, 1500);
                });
            });

            // 5. Confirm & Submit Reconcile / Replay / Reconcile Wallet Action (Tab 1 & Tab 2)
            let actionSubmitting = false;
            $('#sweeps-datatable tbody, #discrepancies-datatable tbody').on('click', '.trigger-sweep-action', function () {
                if (actionSubmitting) {
                    return;
                }

                const btn   = $(this);
                const title = btn.data('title');
                const text  = btn.data('text');
                const url   = btn.data('url');

                if (confirm(title + '\n\n' + text)) {
                    actionSubmitting = true;
                    btn.prop('disabled', true).html('<i class="uil-sync"></i> Processing...');
                    const form = $('#sweepActionForm');
                    form.attr('action', url);
                    form.trigger('submit');
                }
            });

            // 6. Open Resolve Discrepancy Modal (Tab 2)
            const resolveUrlTemplate = "{{ route('revenue.sweeps.discrepancies.resolve', ':id') }}";
            $('#discrepancies-datatable tbody').on('click', '.open-resolve-modal', function () {
                const btn = $(this);
                $('#resolve-user-name').text(btn.data('user'));
                $('#resolve-error-msg').text(btn.data('error'));
                $('#btn-submit-resolve').prop('disabled', false).text('Confirm Resolve & Unblock');
                $('#resolveDiscrepancyForm')
                    .attr('action', resolveUrlTemplate.replace(':id', btn.data('id')))
                    .find('textarea[name="resolution_note"]')
                    .val('');

                bootstrap.Modal.getOrCreateInstance(document.getElementById('resolveDiscrepancyModal')).show();
            });

            $('#resolveDiscrepancyForm').on('submit', function () {
                $('#btn-submit-resolve').prop('disabled', true).text('Resolving...');
            });

            // 7. Open Force Sync Wallet Modal (Tab 2)
            const forceSyncUrlTemplate = "{{ route('revenue.sweeps.users.force-sync', ':user') }}";
            $('#discrepancies-datatable tbody').on('click', '.open-force-sync-modal', function () {
                const btn = $(this);
                $('#force-sync-user-name').text(btn.data('user'));
                $('#force-sync-local-bal').text(btn.data('local'));
                $('#force-sync-provider-bal').text(btn.data('provider'));
                $('#force-sync-error-msg').text(btn.data('error'));
                $('#confirmForceSyncCheckbox').prop('checked', false);
                $('#btn-submit-force-sync').prop('disabled', false).html('<i class="uil-exclamation-triangle me-1"></i> Confirm Force Sync');

                $('#forceSyncWalletForm')
                    .attr('action', forceSyncUrlTemplate.replace(':user', btn.data('user-id')))
                    .find('textarea[name="reason"]')
                    .val('');

                bootstrap.Modal.getOrCreateInstance(document.getElementById('forceSyncWalletModal')).show();
            });

            $('#forceSyncWalletForm').on('submit', function () {
                $('#btn-submit-force-sync').prop('disabled', true).html('<i class="uil-sync me-1"></i> Syncing...');
            });
        });
    </script>
@endpush
