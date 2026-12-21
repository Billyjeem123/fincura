@extends('dashboard.layout.sms')

@section('content')
    <div class="wrapper">
        <div class="content-page">
            <div class="content">
                <div class="container-fluid">
                    <div class="row mb-2">
                        <div class="col-md-6">
                            <div class="page-title-box">
                                <h1 class="page-title text-dark">Balance Migration Report</h1>
                            </div>
                        </div>
                    </div>

                    <div class="row mb-4 g-3">
                        <div class="col-md-3">
                            <div class="card stats-card border-left-success h-100">
                                <div class="card-body">
                                    <div class="text-xs font-weight-bold text-success text-uppercase mb-1">
                                        Successful Transfers
                                    </div>
                                    <div class="h5 mb-0 font-weight-bold text-gray-800">
                                        {{ number_format($refunded_count) }} Users
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="col-md-3">
                            <div class="card stats-card border-left-danger h-100">
                                <div class="card-body">
                                    <div class="text-xs font-weight-bold text-danger text-uppercase mb-1">
                                        Pending Refunds / Retries
                                    </div>
                                    <div class="h5 mb-0 font-weight-bold text-gray-800">
                                        {{ number_format($pending_refunds_count ?? 0) }} Users
                                    </div>
                                    <small class="text-muted">₦{{ number_format($pending_refunds_amount ?? 0, 2) }} pending</small>
                                </div>
                            </div>
                        </div>

                        <div class="col-md-3">
                            <div class="card stats-card border-left-info h-100">
                                <div class="card-body">
                                    <div class="text-xs font-weight-bold text-info text-uppercase mb-1">
                                        Total Successfully Migrated
                                    </div>
                                    <div class="h5 mb-0 font-weight-bold text-gray-800">
                                        ₦{{ number_format($total_migrated_amount, 2) }}
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="col-md-3">
                            <div class="card stats-card border-left-warning h-100">
                                <div class="card-body">
                                    <div class="text-xs font-weight-bold text-warning text-uppercase mb-1">
                                        Restricted Accounts
                                    </div>
                                    <div class="h5 mb-0 font-weight-bold text-gray-800">
                                        {{ number_format($restricted_count) }} Users
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="card shadow-sm border-0">
                        <div class="card-header bg-white border-bottom d-flex justify-content-between align-items-center flex-wrap gap-2">
                            <h5 class="mb-0">Migration Transfers</h5>
                            <div class="d-flex align-items-center gap-2">
                                <label for="migrationStatusFilter" class="form-label mb-0 small text-muted">Status:</label>
                                <select id="migrationStatusFilter" class="form-select form-select-sm" style="width: auto;">
                                    <option value="all" selected>All Statuses</option>
                                    <option value="pending_refunds">Pending Refunds (Needs Attention)</option>
                                    <option value="successful">Successful</option>
                                    <option value="failed">Failed</option>
                                    <option value="pending">Pending</option>
                                    <option value="processing">Processing</option>
                                    <option value="skipped">Skipped</option>
                                </select>
                            </div>
                        </div>
                        <div class="card-body">
                            <table id="migration-datatable"
                                   class="table table-hover dt-responsive nowrap w-100">
                                <thead>
                                <tr>
                                    <th>User ID</th>
                                    <th>User Details</th>
                                    <th>Refund / Transfer Status</th>
                                    <th>Account Status</th>
                                    <th>Amount Sent</th>
                                    <th>Date</th>
                                </tr>
                                </thead>
                                <tbody></tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    @push('scripts')
        <script src="https://cdn.datatables.net/1.13.6/js/jquery.dataTables.min.js"></script>
        <script src="https://cdn.datatables.net/1.13.6/js/dataTables.bootstrap5.min.js"></script>

        <script>
            $(document).ready(function () {
                $.fn.dataTable.ext.errMode = 'none';

                var migrationTable = $('#migration-datatable').DataTable({
                    processing: true,
                    serverSide: true,
                    ajax: {
                        url: "{{ route('balance_migration') }}",
                        data: function (d) {
                            d.status_filter = $('#migrationStatusFilter').val();
                        },
                        error: function (xhr, textStatus) {
                            // Ignore requests aborted by page refresh/navigation
                            if (xhr.status === 0 || textStatus === 'abort') {
                                return;
                            }
                            if (typeof toastr !== 'undefined') {
                                toastr.error('Failed to load migration transfers. Please try again.');
                            }
                        }
                    },
                    columns: [
                        {
                            data: 'user_id',
                            name: 'transaction_logs.user_id'
                        },
                        {
                            data: 'name',
                            name: 'users.email'
                        },
                        {
                            data: 'transfer_status',
                            name: 'transaction_logs.status'
                        },
                        {
                            data: 'account_status',
                            name: 'account_status',
                            searchable: false,
                            orderable: false
                        },
                        {
                            data: 'amount',
                            name: 'transaction_logs.amount'
                        },
                        {
                            data: 'date',
                            name: 'transaction_logs.created_at'
                        }
                    ],
                    order: [[5, 'desc']]
                });

                $('#migrationStatusFilter').on('change', function () {
                    migrationTable.ajax.reload();
                });
            });
        </script>
    @endpush
@endsection
