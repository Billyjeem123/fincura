@extends('dashboard.layout.sms')

@section('content')
    <div class="wrapper">
        <div class="content-page sms-page">
            <div class="content">
                <div class="container-fluid">

                    <!-- Page Header -->
                    <div class="row mb-3 align-items-center">
                        <div class="col-md-8">
                            <div class="page-title-box">
                                <h4 class="page-title text-dark">User Disbursements &amp; Reimbursements</h4>
                                <p class="text-muted mb-0">Monitor outbound SafeHaven transfers from the platform revenue account to user virtual accounts (FX conversions, refunds, payouts).</p>
                            </div>
                        </div>
                        <div class="col-md-4 text-md-end mt-2 mt-md-0">
                            <form action="{{ route('user.disbursements.reconcile.bulk') }}" method="POST" class="d-inline"
                                  onsubmit="return confirm('Reconcile all Needs Review disbursements older than 5 minutes against SafeHaven?');">
                                @csrf
                                <button type="submit" class="btn btn-warning text-dark shadow-sm">
                                    <i class="uil-sync me-1"></i> Bulk Reconcile Needs Review
                                </button>
                            </form>
                        </div>
                    </div>

                    @foreach (['success', 'warning', 'error', 'info'] as $alertType)
                        @if (session($alertType))
                            <div class="alert alert-{{ $alertType === 'error' ? 'danger' : $alertType }} alert-dismissible fade show" role="alert">
                                {{ session($alertType) }}
                                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                            </div>
                        @endif
                    @endforeach

                    <!-- KPI Cards -->
                    <div class="row mb-4">
                        <div class="col-md-3">
                            <div class="card stats-card border-left-success shadow-sm">
                                <div class="card-body">
                                    <div class="text-xs font-weight-bold text-success text-uppercase mb-1">Disbursed Today</div>
                                    <div class="h4 mb-0 font-weight-bold text-gray-800">₦{{ number_format((float) $total_disbursed_today, 2) }}</div>
                                    <small class="text-muted">All-Time: ₦{{ number_format((float) $total_disbursed_all_time, 2) }}</small>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="card stats-card border-left-info shadow-sm">
                                <div class="card-body">
                                    <div class="text-xs font-weight-bold text-info text-uppercase mb-1">Undisbursed Exposure</div>
                                    <div class="h4 mb-0 font-weight-bold text-gray-800">₦{{ number_format((float) $undisbursed_exposure, 2) }}</div>
                                    <small class="text-muted">Failed + Needs Review + Processing</small>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="card stats-card border-left-warning shadow-sm">
                                <div class="card-body">
                                    <div class="text-xs font-weight-bold text-warning text-uppercase mb-1">Needs Review</div>
                                    <div class="h4 mb-0 font-weight-bold text-gray-800">{{ number_format($needs_review_count) }}</div>
                                    <small class="text-muted">Awaiting SafeHaven Status</small>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="card stats-card border-left-danger shadow-sm">
                                <div class="card-body">
                                    <div class="text-xs font-weight-bold text-danger text-uppercase mb-1">Open Discrepancies</div>
                                    <div class="h4 mb-0 font-weight-bold text-gray-800">{{ number_format($open_discrepancies_count) }}</div>
                                    <small class="text-muted">Failed Payouts: {{ number_format($failed_count) }}</small>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Navigation Tabs -->
                    <ul class="nav nav-tabs nav-bordered mb-3" role="tablist">
                        <li class="nav-item">
                            <a href="#tab-disbursements" data-bs-toggle="tab" aria-expanded="true" class="nav-link active">
                                <i class="uil-money-withdrawal me-1"></i> Active User Disbursements
                            </a>
                        </li>
                        <li class="nav-item">
                            <a href="#tab-disbursement-discrepancies" data-bs-toggle="tab" aria-expanded="false" class="nav-link">
                                <i class="uil-exclamation-octagon me-1"></i> Disbursement Discrepancies
                                @if ($open_discrepancies_count > 0)
                                    <span class="badge bg-danger ms-1">{{ $open_discrepancies_count }}</span>
                                @endif
                            </a>
                        </li>
                    </ul>

                    <div class="tab-content">
                        <!-- TAB 1: Active User Disbursements DataTable -->
                        <div class="tab-pane show active" id="tab-disbursements">
                            <div class="card shadow-sm">
                                <div class="card-body">
                                    <div class="row mb-3">
                                        <div class="col-md-3">
                                            <label class="form-label fw-semibold text-muted small">Filter by Disbursement Status</label>
                                            <select id="filter-disbursement-status" class="form-select form-select-sm">
                                                <option value="">All Active Disbursements</option>
                                                <option value="undisbursed">All Undisbursed (Needs Review / Failed / Processing)</option>
                                                <option value="needs_review">Needs Review</option>
                                                <option value="failed">Failed</option>
                                                <option value="processing">Processing</option>
                                                <option value="completed">Completed</option>
                                            </select>
                                        </div>
                                    </div>

                                    <table id="disbursements-datatable" class="table table-hover dt-responsive nowrap w-100 table-centered">
                                        <thead class="table-light">
                                        <tr>
                                            <th>TX ID</th>
                                            <th>User</th>
                                            <th>Service / Ref</th>
                                            <th>Disbursed Amount</th>
                                            <th>Revenue → User VA</th>
                                            <th>Status</th>
                                            <th>Date</th>
                                            <th>Actions</th>
                                        </tr>
                                        </thead>
                                        <tbody></tbody>
                                    </table>
                                </div>
                            </div>
                        </div>

                        <!-- TAB 2: Disbursement Discrepancies DataTable -->
                        <div class="tab-pane" id="tab-disbursement-discrepancies">
                            <div class="card shadow-sm">
                                <div class="card-body">
                                    <div class="row mb-3">
                                        <div class="col-md-3">
                                            <label class="form-label fw-semibold text-muted small">Filter Discrepancy Status</label>
                                            <select id="filter-discrepancy-status" class="form-select form-select-sm">
                                                <option value="open" selected>Open</option>
                                                <option value="resolved">Resolved</option>
                                                <option value="">All Discrepancies</option>
                                            </select>
                                        </div>
                                    </div>

                                    <table id="disbursement-discrepancies-datatable" class="table table-hover dt-responsive nowrap w-100 table-centered">
                                        <thead class="table-light">
                                        <tr>
                                            <th>ID</th>
                                            <th>User</th>
                                            <th>Discrepancy Type</th>
                                            <th>Amount</th>
                                            <th>Reference / User VA</th>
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

                    <!-- Disbursement Payload Inspector Modal -->
                    <div class="modal fade" id="disbursementInspectModal" tabindex="-1" aria-hidden="true">
                        <div class="modal-dialog modal-lg modal-dialog-centered">
                            <div class="modal-content border-0 shadow">
                                <div class="modal-header bg-light py-3">
                                    <h5 class="modal-title fw-bold text-dark">
                                        <i class="uil-file-search-alt text-primary me-1"></i>
                                        Disbursement Audit Details — <span id="inspect-tx-id"></span>
                                    </h5>
                                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                                </div>
                                <div class="modal-body p-4">
                                    <div class="row mb-3">
                                        <div class="col-md-6">
                                            <small class="text-muted d-block">Recipient User</small>
                                            <strong id="inspect-user">---</strong> (<span id="inspect-email">---</span>)
                                        </div>
                                        <div class="col-md-3">
                                            <small class="text-muted d-block">Disbursed Amount</small>
                                            <strong class="text-success" id="inspect-total">---</strong>
                                        </div>
                                        <div class="col-md-3">
                                            <small class="text-muted d-block">Disbursement Ref</small>
                                            <strong id="inspect-ref">---</strong>
                                        </div>
                                    </div>

                                    <div id="inspect-error-box" class="alert alert-danger d-none">
                                        <strong class="d-block"><i class="uil-exclamation-triangle me-1"></i> Disbursement Error:</strong>
                                        <span id="inspect-error-text"></span>
                                    </div>

                                    <label class="form-label fw-bold text-muted small text-uppercase">SafeHaven Metadata &amp; Provider Payload</label>
                                    <pre id="inspect-meta-json" class="bg-dark text-light p-3 rounded small" style="max-height: 360px; overflow-y: auto;"></pre>
                                </div>
                                <div class="modal-footer bg-light py-2">
                                    <button type="button" class="btn btn-secondary btn-sm px-3" data-bs-dismiss="modal">Close</button>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Resolve Discrepancy Modal -->
                    <div class="modal fade" id="resolveDiscrepancyModal" tabindex="-1" aria-hidden="true">
                        <div class="modal-dialog">
                            <form id="resolveDiscrepancyForm" method="POST">
                                @csrf
                                <div class="modal-content">
                                    <div class="modal-header bg-light">
                                        <h5 class="modal-title fw-bold">Resolve Disbursement Discrepancy</h5>
                                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                                    </div>
                                    <div class="modal-body">
                                        <p class="mb-2">Resolving discrepancy for <strong id="resolve-user-name"></strong>.</p>
                                        <div class="alert alert-soft-danger border-danger small">
                                            <strong>Recorded Issue:</strong> <span id="resolve-error-msg"></span>
                                        </div>
                                        <label class="form-label fw-semibold">Admin Resolution Note <span class="text-danger">*</span></label>
                                        <textarea name="resolution_note" class="form-control" rows="3" required
                                                  placeholder="e.g., Funded SafeHaven revenue account and retried user disbursement successfully."></textarea>
                                    </div>
                                    <div class="modal-footer">
                                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                                        <button type="submit" class="btn btn-success">Confirm Resolve</button>
                                    </div>
                                </div>
                            </form>
                        </div>
                    </div>

                    <form id="disbursementActionForm" method="POST" class="d-none">
                        @csrf
                    </form>

                </div>
            </div>
        </div>
    </div>

    <style>
        .stats-card { border-radius: 8px; border: none; border-left: 4px solid; }
        .border-left-success { border-left-color: #0acf97 !important; }
        .border-left-info { border-left-color: #39afd1 !important; }
        .border-left-warning { border-left-color: #ffbc00 !important; }
        .border-left-danger { border-left-color: #fa5c7c !important; }
    </style>
@endsection

@push('scripts')
    <script src="https://cdn.datatables.net/1.13.6/js/jquery.dataTables.min.js"></script>
    <script src="https://cdn.datatables.net/1.13.6/js/dataTables.bootstrap5.min.js"></script>

    <script>
        $(document).ready(function () {
            const disbursementsTable = $('#disbursements-datatable').DataTable({
                processing: true,
                serverSide: true,
                ajax: {
                    url: "{{ route('user.disbursements.data') }}",
                    data: function (d) {
                        d.disbursement_status = $('#filter-disbursement-status').val();
                    }
                },
                order: [[6, 'desc']],
                columns: [
                    { data: 'id', name: 'id' },
                    { data: 'user_info', name: 'user_info' },
                    { data: 'service_info', name: 'service_type' },
                    { data: 'amount_breakdown', name: 'amount' },
                    { data: 'accounts_info', name: 'disbursement_reference' },
                    { data: 'disbursement_status_badge', name: 'disbursement_status' },
                    { data: 'created_at', name: 'created_at' },
                    { data: 'actions', orderable: false, searchable: false },
                ]
            });

            $('#filter-disbursement-status').on('change', function () {
                disbursementsTable.ajax.reload();
            });

            const discrepanciesTable = $('#disbursement-discrepancies-datatable').DataTable({
                processing: true,
                serverSide: true,
                ajax: {
                    url: "{{ route('user.disbursements.discrepancies.data') }}",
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

            $('a[data-bs-toggle="tab"]').on('shown.bs.tab', function () {
                $.fn.dataTable.tables({ visible: true, api: true }).columns.adjust();
            });

            $('#disbursements-datatable tbody').on('click', '.inspect-disbursement', function () {
                const btn = $(this);
                $('#inspect-tx-id').text('#TX-' + btn.data('id'));
                $('#inspect-user').text(btn.data('user'));
                $('#inspect-email').text(btn.data('email'));
                $('#inspect-total').text(btn.data('total'));
                $('#inspect-ref').text(btn.data('ref'));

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

                new bootstrap.Modal(document.getElementById('disbursementInspectModal')).show();
            });

            $('#disbursements-datatable tbody').on('click', '.trigger-disbursement-action', function () {
                const btn = $(this);
                if (confirm(btn.data('title') + '\n\n' + btn.data('text'))) {
                    const form = $('#disbursementActionForm');
                    form.attr('action', btn.data('url'));
                    form.trigger('submit');
                }
            });

            const resolveUrlTemplate = "{{ route('user.disbursements.discrepancies.resolve', ':id') }}";
            $('#disbursement-discrepancies-datatable tbody').on('click', '.open-resolve-modal', function () {
                const btn = $(this);
                $('#resolve-user-name').text(btn.data('user'));
                $('#resolve-error-msg').text(btn.data('error'));
                $('#resolveDiscrepancyForm').attr('action', resolveUrlTemplate.replace(':id', btn.data('id')));

                new bootstrap.Modal(document.getElementById('resolveDiscrepancyModal')).show();
            });
        });
    </script>
@endpush
