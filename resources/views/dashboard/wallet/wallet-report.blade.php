@extends('dashboard.layout.sms')

@section('content')

    <div class="wrapper">
        <div class="content-page sms-page">
            <div class="content">
                <div class="container-fluid">

                    <!-- Header -->
                    <div class="row mb-2">
                        <div class="col-md-6">
                            <div class="page-title-box">
                                <h1 class="page-title text-dark">Wallet Overview</h1>
                            </div>
                        </div>

                    </div>

                    <!-- Stats -->
                    <div class="row mb-4">

                        <div class="col-md-3">
                            <div class="card stats-card border-left-info">
                                <div class="card-body">
                                    <div class="text-xs font-weight-bold text-info text-uppercase mb-1">
                                        Total Wallet Balance
                                    </div>

                                    <div class="h5 mb-0 font-weight-bold text-gray-800">₦{{ number_format($total_amount_in_wallet, 2) }}</div>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="card stats-card border-left-warning">
                                <div class="card-body">
                                    <div class="text-xs font-weight-bold text-warning text-uppercase mb-1">
                                        Total Locked Funds
                                    </div>

                                    <div class="h5 mb-0 font-weight-bold text-gray-800">₦{{ number_format($total_money_locked_in_wallet, 2) }}</div>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="card stats-card border-left-danger">
                                <div class="card-body">
                                    <div class="text-xs font-weight-bold text-danger text-uppercase mb-1">
                                        Suspended Wallets
                                    </div>

                                    <div class="h5 mb-0 font-weight-bold text-gray-800">{{ $total_locked_amount }}</div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Wallet Overview Table -->
                    <div class="row mb-3 bg-white">
                        <div class="table-responsive">
                            <table id="sms-datatable" class="table table-hover dt-responsive nowrap w-100 table-centered mb-0">
                                <thead class="table-light">
                                <tr>
                                    <th class="fw-bold text-dark border-0 py-3">User</th>
                                    <th class="fw-bold text-dark border-0 py-3">Balance</th>
                                    <th class="fw-bold text-dark border-0 py-3">Locked Amount</th>
                                    <th class="fw-bold text-dark border-0 py-3">Available Balance</th>
                                    <th class="fw-bold text-dark border-0 py-3">Status</th>
                                    <th class="fw-bold text-dark border-0 py-3 text-end">Actions</th>
                                </tr>
                                </thead>
                                <tbody>
                                <!-- DataTables will populate this via AJAX -->
                                </tbody>
                            </table>
                        </div>
                    </div>




                </div>
            </div>
        </div>
    </div>

    <style>
        .stats-card {
            transition: transform 0.2s;
        }
        .stats-card:hover {
            transform: translateY(-2px);
        }
        .border-left-success {
            border-left: 4px solid #28a745 !important;
        }
        .border-left-info {
            border-left: 4px solid #17a2b8 !important;
        }
        .border-left-warning {
            border-left: 4px solid #ffc107 !important;
        }
        .border-left-danger {
            border-left: 4px solid #dc3545 !important;
        }
        .text-xs {
            font-size: 0.75rem;
        }
        .text-gray-800 {
            color: #5a5c69 !important;
        }
    </style>
    @push('scripts')
        <script src="https://cdn.datatables.net/1.13.6/js/jquery.dataTables.min.js"></script>
        <script src="https://cdn.datatables.net/1.13.6/js/dataTables.bootstrap5.min.js"></script>
        <script>
            $(document).ready(function() {
                $('#sms-datatable').DataTable({
                    processing: true,
                    serverSide: true,
                    ajax: '{{ route("wallets.data") }}',
                    columns: [
                        {
                            data: 'user_info',
                            name: 'user_info',
                            render: function(data, type, row) {
                                return `
                        <div>
                            <span class="fw-bold text-dark">${data.name}</span><br>
                            <small class="text-muted font-monospace">${data.email}</small>
                        </div>
                    `;
                            }
                        },
                        {
                            data: 'balance',
                            name: 'balance',
                            render: function(data, type, row) {
                                return '<span class="fw-bold text-dark">₦' + parseFloat(data).toLocaleString('en-US', {minimumFractionDigits: 2, maximumFractionDigits: 2}) + '</span>';
                            }
                        },
                        {
                            data: 'locked_amount',
                            name: 'locked_amount',
                            render: function(data, type, row) {
                                return '<span class="fw-bold text-dark">₦' + parseFloat(data).toLocaleString('en-US', {minimumFractionDigits: 2, maximumFractionDigits: 2}) + '</span>';
                            }
                        },
                        {
                            data: 'available_balance',
                            name: 'available_balance',
                            render: function(data, type, row) {
                                return '<span class="fw-bold text-dark">₦' + parseFloat(data).toLocaleString('en-US', {minimumFractionDigits: 2, maximumFractionDigits: 2}) + '</span>';
                            }
                        },
                        {
                            data: 'status',
                            name: 'status',
                            render: function(data, type, row) {
                                let badgeClass = 'success';
                                if (data === 'locked') badgeClass = 'warning';
                                else if (data === 'inactive') badgeClass = 'danger';

                                return `
                        <span class="badge px-3 py-2 fw-bold bg-${badgeClass}">
                            <i class="fas fa-wallet me-1"></i>
                            ${data.charAt(0).toUpperCase() + data.slice(1)}
                        </span>
                    `;
                            }
                        },
                        {
                            data: 'actions',
                            name: 'actions',
                            orderable: false,
                            searchable: false,
                            render: function(data, type, row) {
                                return `
                        <a href="${data}" class="btn btn-info btn-sm fw-bold px-3" title="View Transactions">
                            <i class="fas fa-list me-1"></i> View Transactions
                        </a>
                    `;
                            }
                        }
                    ],
                    order: [[1, 'desc']], // Sort by balance descending
                    pageLength: 25,
                    lengthMenu: [[10, 25, 50, 100], [10, 25, 50, 100]],
                    language: {
                        processing: '<i class="fas fa-spinner fa-spin fa-2x"></i>',
                        emptyTable: `
                <div class="text-muted py-5">
                    <i class="fas fa-wallet fa-3x mb-3 text-muted opacity-50"></i>
                    <h5 class="fw-bold text-muted">No Wallets Found</h5>
                    <p class="mb-0">There are no users with wallets yet.</p>
                </div>
            `
                    },
                    deferRender: true,
                    scrollCollapse: true
                });
            });
        </script>
    @endpush
@endsection
