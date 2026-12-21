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
                                <h1 class="page-title text-dark">Transaction Report</h1>
                            </div>
                        </div>

                    </div>

                    <!-- Stats -->
                    <div class="row mb-4">
                        <div class="col-md-3">
                            <div class="card stats-card border-left-success">
                                <div class="card-body">
                                    <div class="text-xs font-weight-bold text-success text-uppercase mb-1">Total Transactions</div>
                                    <div class="h5 mb-0 font-weight-bold text-gray-800">{{ number_format($total_transactions) }}</div>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="card stats-card border-left-info">
                                <div class="card-body">
                                    <div class="text-xs font-weight-bold text-info text-uppercase mb-1">Total Amount</div>
                                    <div class="h5 mb-0 font-weight-bold text-gray-800">₦{{ number_format($total_amount, 2) }}</div>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="card stats-card border-left-warning">
                                <div class="card-body">
                                    <div class="text-xs font-weight-bold text-warning text-uppercase mb-1">Pending</div>
                                    <div class="h5 mb-0 font-weight-bold text-gray-800">{{ number_format($pending_count) }}</div>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="card stats-card border-left-danger">
                                <div class="card-body">
                                    <div class="text-xs font-weight-bold text-danger text-uppercase mb-1">Failed</div>
                                    <div class="h5 mb-0 font-weight-bold text-gray-800">{{ number_format($failed_count) }}</div>
                                </div>
                            </div>
                        </div>
                    </div>



                    <div class="row mb-4">
                        <div class="col-md-12">
                            <div class="card border-0 shadow-sm">
                                <div class="card-body">
                                    <div class="row align-items-end">
                                        <div class="col-md-4">
                                            <label class="form-label fw-bold">Start Date</label>
                                            <input type="date" id="start_date" class="form-control">
                                        </div>
                                        <div class="col-md-4">
                                            <label class="form-label fw-bold">End Date</label>
                                            <input type="date" id="end_date" class="form-control">
                                        </div>
                                        <div class="col-md-4">
                                            <button id="filter-btn" class="btn btn-primary px-4">Filter</button>
                                            <button id="reset-btn" class="btn btn-light px-4">Reset</button>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>


                    <!-- Bank Transfer Transactions Table -->

                    <table id="sms-datatable" class="table table-hover dt-responsive nowrap w-100">
                        <thead>
                        <tr>
                            <th>Transaction ID</th>
                            <th>User</th>
                            <th>Provider</th>
                            <th>Category</th>
                            <th>Amount</th>
                            <th>Type</th>
                            <th>Status</th>
                            <th>Date</th>
                            <th>Actions</th>
                        </tr>
                        </thead>
                        <tbody></tbody>
                    </table>

                    <!-- Transaction Detail Modal -->
                <div class="modal fade" id="transactionDetailModal" tabindex="-1" role="dialog"
                     aria-labelledby="transactionDetailModalLabel" aria-hidden="true">
                    <div class="modal-dialog modal-lg">
                        <div class="modal-content">
                            <div class="modal-header">
                                <h4 class="modal-title text-dark">Transaction Details</h4>
                                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-hidden="true"></button>
                            </div>
                            <div class="modal-body">
                                <div class="row">
                                    <div class="col-md-6">
                                        <p><strong>Transaction ID:</strong> <span id="txn-id"></span></p>
                                        <p><strong>Transaction Reference:</strong> <span id="txn-ref"></span></p>
                                        <p><strong>User:</strong> <span id="txn-user"></span></p>
                                        <p><strong>Email:</strong> <span id="txn-email"></span></p>
                                        <p><strong>Provider:</strong> <span id="txn-provider"></span></p>
                                        <p><strong>Channel:</strong> <span id="txn-channel"></span></p>
                                    </div>
                                    <div class="col-md-6">
                                        <p><strong>Amount:</strong> ₦<span id="txn-amount"></span></p>
                                        <p><strong>Amount Before:</strong> ₦<span id="txn-before"></span></p>
                                        <p><strong>Amount After:</strong> ₦<span id="txn-after"></span></p>
                                        <p><strong>Currency:</strong> <span id="txn-currency"></span></p>
                                        <p><strong>Status:</strong> <span class="badge" id="txn-status-badge"></span></p>
                                        <p><strong>Service Type:</strong> <span id="txn-service"></span></p>
                                    </div>
                                </div>
                                <div class="row mt-3">
                                    <div class="col-12">
                                        <p><strong>Description:</strong> <span id="txn-description"></span></p>
                                        <p><strong>Date Created:</strong> <span id="txn-created"></span></p>
                                        <p><strong>Date Updated:</strong> <span id="txn-updated"></span></p>

                                        <!-- Provider response -->

                                    </div>
                                </div>
                                <div class="row mt-3">
                                    <div class="col-12">
                                        <h6><strong>Provider Response:</strong></h6>
                                        <div class="bg-light p-3 rounded">
                                                <pre class="bg-light p-3 rounded" style="white-space: pre-wrap;">
                                                    <code id="txn-response"></code>
                                                </pre>
                                        </div>
                                    </div>
                                </div>
                            </div>
                            <div class="modal-footer">
                                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                            </div>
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
            <!-- DataTables JS -->
            <script src="https://cdn.datatables.net/1.13.6/js/jquery.dataTables.min.js"></script>
            <script src="https://cdn.datatables.net/1.13.6/js/dataTables.bootstrap5.min.js"></script>

            <script>
                $(document).ready(function () {
                    // Initialize DataTable
                    var table = $('#sms-datatable').DataTable({
                        processing: true,
                        serverSide: true,
                        ajax: {
                            url: "{{ route('all.transactions.data') }}",
                            type: 'GET',
                            data: function (d) {
                                d.start_date = $('#start_date').val();
                                d.end_date = $('#end_date').val();
                            }
                        },
                        order: [[7, 'desc']], // Order by created_at
                        columns: [
                            { data: 'transaction_id', name: 'id' },
                            {
                                data: 'user',
                                render: function(data) {
                                    return `<strong>${data.name}</strong><br>
                            <small class="text-muted">${data.email}</small>`;
                                }
                            },
                            { data: 'provider', name: 'provider' },
                            { data: 'category', name: 'category' },
                            {
                                data: 'amount_formatted',
                                render: function(data) {
                                    return `<strong class="text-success">₦${data.amount}</strong>
                            <small class="d-block text-muted">Before: ₦${data.before}</small>
                            <small class="d-block text-muted">After: ₦${data.after}</small>`;
                                }
                            },
                            { data: 'type', name: 'type' },
                            { data: 'status', name: 'status' },
                            { data: 'created_at', name: 'created_at' },
                            { data: 'actions', orderable: false, searchable: false },
                        ],
                        pageLength: 25,
                        lengthMenu: [[10, 25, 50, 100], [10, 25, 50, 100]],
                        deferRender: true,
                        scrollX: true,
                        language: {
                            processing: '<i class="fas fa-spinner fa-spin fa-2x"></i>',
                            emptyTable: '<div class="text-muted py-5 text-center"><h5>No transactions found</h5></div>'
                        }
                    });


                    // Refresh table when "Filter" is clicked
                    $('#filter-btn').on('click', function(e) {
                        e.preventDefault();
                        console.log("Filter triggered");
                        table.draw(); // This works now because 'table' is in scope
                    });

                    // Reset inputs and refresh table when "Reset" is clicked
                    $('#reset-btn').on('click', function(e) {
                        e.preventDefault();
                        console.log("Reset triggered");
                        $('#start_date').val('');
                        $('#end_date').val('');
                        table.draw();
                    });

                    // Event delegation for dynamic rows - populate modal
                    $('#sms-datatable tbody').on('click', '.view-transaction', function () {
                        const button = $(this);

                        // Basic transaction info
                        $('#txn-id').text('#TXN' + button.data('id'));
                        $('#txn-ref').text(button.data('reference'));
                        $('#txn-user').text(button.data('user'));
                        $('#txn-email').text(button.data('email'));
                        $('#txn-provider').text(button.data('provider'));
                        $('#txn-channel').text(button.data('channel'));
                        $('#txn-amount').text(button.data('amount'));
                        $('#txn-before').text(button.data('before'));
                        $('#txn-after').text(button.data('after'));
                        $('#txn-currency').text(button.data('currency'));
                        $('#txn-service').text(button.data('service'));
                        $('#txn-description').text(button.data('description'));
                        $('#txn-created').text(button.data('created'));
                        $('#txn-updated').text(button.data('updated'));

                        // Status badge
                        const statusBadge = $('#txn-status-badge');
                        const status = (button.data('status') || '').toLowerCase();
                        statusBadge.text(status.charAt(0).toUpperCase() + status.slice(1));
                        statusBadge.removeClass('bg-success bg-warning bg-danger');
                        statusBadge.addClass(
                            status === 'completed' ? 'bg-success' :
                                status === 'pending' ? 'bg-warning' : 'bg-danger'
                        );

                        // Provider response (JSON formatted)
                        let response = button.attr('data-provider-response');
                        try {
                            let parsed = response;

                            if (typeof parsed === 'string' && parsed.trim() !== '') {
                                parsed = JSON.parse(parsed);
                                if (typeof parsed === 'string' && parsed.trim() !== '') {
                                    parsed = JSON.parse(parsed);
                                }
                            }

                            if (typeof parsed === 'object' && parsed !== null) {
                                $('#txn-response').text(JSON.stringify(parsed, null, 4));
                            } else {
                                $('#txn-response').text(parsed || 'N/A');
                            }
                        } catch (e) {
                            if (typeof response === 'object' && response !== null) {
                                $('#txn-response').text(JSON.stringify(response, null, 4));
                            } else {
                                $('#txn-response').text(response || 'N/A');
                            }
                        }


                        // Show modal
                        $('#transactionDetailModal').modal('show');
                    });
                });
            </script>
    @endpush



@endsection
