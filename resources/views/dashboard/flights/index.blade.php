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
                                <h1 class="page-title text-dark">Flight Bookings &amp; Financial Lifecycle</h1>
                            </div>
                        </div>
                    </div>

                    <!-- Operational Visibility KPI Cards -->
                    <div class="row mb-3 g-3">
                        <div class="col-md-3">
                            <div class="card border-0 shadow-sm h-100 flight-kpi-filter" data-filter="all" style="cursor:pointer;">
                                <div class="card-body">
                                    <small class="text-muted fw-semibold text-uppercase">Total Flights</small>
                                    <h3 class="mt-1 mb-0 fw-bold text-dark">{{ number_format($stats['total'] ?? 0) }}</h3>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="card border-start border-4 border-info shadow-sm h-100 flight-kpi-filter" data-filter="manual_ticketing" style="cursor:pointer;">
                                <div class="card-body">
                                    <small class="text-muted fw-semibold text-uppercase">Manual Ticketing Required</small>
                                    <h3 class="mt-1 mb-0 fw-bold text-info">{{ number_format($stats['manual_ticketing'] ?? 0) }}</h3>
                                    <small class="text-muted">Paid bookings awaiting e-ticket</small>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="card border-start border-4 border-warning shadow-sm h-100 flight-kpi-filter" data-filter="needs_reconciliation" style="cursor:pointer;">
                                <div class="card-body">
                                    <small class="text-muted fw-semibold text-uppercase">Needs Reconciliation</small>
                                    <h3 class="mt-1 mb-0 fw-bold text-warning">{{ number_format($stats['needs_reconciliation'] ?? 0) }}</h3>
                                    <small class="text-muted">Ambiguous / timed-out payments</small>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="card border-start border-4 border-danger shadow-sm h-100 flight-kpi-filter" data-filter="unswept" style="cursor:pointer;">
                                <div class="card-body">
                                    <small class="text-muted fw-semibold text-uppercase">Outstanding Sweeps</small>
                                    <h3 class="mt-1 mb-0 fw-bold text-danger">{{ number_format($stats['unswept'] ?? 0) }}</h3>
                                    <small class="text-muted">Pending, failed, or needs review</small>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Filter Tabs -->
                    <div class="row mb-3">
                        <div class="col-12">
                            <div class="btn-group flex-wrap" role="group" id="flight-filter-group">
                                <button type="button" class="btn btn-sm btn-primary flight-filter-btn active" data-filter="all">All</button>
                                <button type="button" class="btn btn-sm btn-outline-info flight-filter-btn" data-filter="manual_ticketing">Manual Ticketing</button>
                                <button type="button" class="btn btn-sm btn-outline-warning flight-filter-btn" data-filter="needs_reconciliation">Needs Reconciliation</button>
                                <button type="button" class="btn btn-sm btn-outline-danger flight-filter-btn" data-filter="unswept">Unswept Settlements</button>
                                <button type="button" class="btn btn-sm btn-outline-success flight-filter-btn" data-filter="confirmed">Confirmed</button>
                                <button type="button" class="btn btn-sm btn-outline-secondary flight-filter-btn" data-filter="refunded">Refunded</button>
                                <button type="button" class="btn btn-sm btn-outline-dark flight-filter-btn" data-filter="failed">Failed</button>
                            </div>
                        </div>
                    </div>

                    <!-- Flight Transactions Table -->
                    <div class="row mb-3 bg-white shadow-sm rounded">
                        <div class="table-responsive p-3">
                            <table id="flights-datatable" class="table table-hover dt-responsive nowrap w-100 table-centered mb-0">
                                <thead class="table-light">
                                <tr>
                                    <th>#</th>
                                    <th>Customer</th>
                                    <th>Booking &amp; PNR</th>
                                    <th>Amount</th>
                                    <th>Payment</th>
                                    <th>Ticketing</th>
                                    <th>Settlement</th>
                                    <th>Overall</th>
                                    <th>Date</th>
                                    <th class="text-end">Action</th>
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

    <!-- REUSABLE DYNAMIC MODAL -->
    <div class="modal fade" id="flightDetailModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-xl">
            <div class="modal-content shadow-lg" id="flightModalContainer"></div>
        </div>
    </div>
@endsection

@push('scripts')
    <script src="https://cdn.datatables.net/1.13.6/js/jquery.dataTables.min.js"></script>
    <script src="https://cdn.datatables.net/1.13.6/js/dataTables.bootstrap5.min.js"></script>
    <script>
        $(document).ready(function() {
            $.fn.dataTable.ext.errMode = 'none';

            var activeFilter = 'all';

            var table = $('#flights-datatable').DataTable({
                processing: true,
                serverSide: true,
                order: [[8, 'desc']],
                ajax: {
                    url: '{{ route("admin.flights.data") }}',
                    data: function(d) {
                        d.filter = activeFilter;
                    }
                },
                columns: [
                    { data: 'DT_RowIndex', name: 'flight_transactions.id', orderable: false, searchable: false },
                    { data: 'customer', name: 'users.first_name' },
                    { data: 'booking_info', name: 'flight_transactions.reference' },
                    { data: 'amount', name: 'flight_transactions.amount' },
                    { data: 'payment_status', name: 'flight_bookings.provider_payment_status', orderable: false, searchable: false },
                    { data: 'ticketing_status', name: 'flight_bookings.ticketing_status', orderable: false, searchable: false },
                    { data: 'settlement_status', name: 'transaction_logs.fee_sweep_status', orderable: false, searchable: false },
                    { data: 'status', name: 'flight_transactions.status' },
                    { data: 'date', name: 'flight_transactions.created_at' },
                    { data: 'action', name: 'action', orderable: false, searchable: false }
                ]
            });

            function applyFilter(filter) {
                activeFilter = filter;
                $('.flight-filter-btn').removeClass('active btn-primary').each(function() {
                    if ($(this).data('filter') === filter) {
                        $(this).addClass('active');
                    }
                });
                table.ajax.reload();
            }

            $(document).on('click', '.flight-filter-btn, .flight-kpi-filter', function() {
                applyFilter($(this).data('filter'));
            });

            function loadFlightModal(flightId) {
                var modal = $('#flightDetailModal');
                var container = $('#flightModalContainer');

                container.html(`
                    <div class="p-5 text-center">
                        <div class="spinner-border text-primary" role="status">
                            <span class="visually-hidden">Loading Flight Details...</span>
                        </div>
                    </div>
                `);

                modal.modal('show');

                var url = '{{ route("admin.flights.details", ":id") }}'.replace(':id', flightId);
                $.get(url, function(html) {
                    container.html(html);
                }).fail(function() {
                    container.html('<div class="p-4 text-danger">Unable to load flight details.</div>');
                });
            }

            $(document).on('click', '.view-flight-btn', function() {
                loadFlightModal($(this).data('id'));
            });

            $(document).on('submit', '#admin-mark-ticketed-form', function(e) {
                e.preventDefault();
                var form = $(this);
                var flightId = form.data('flight-id');
                var btn = form.find('button[type="submit"]');
                var feedback = $('#admin-flight-action-feedback');
                btn.prop('disabled', true);
                feedback.html('');

                $.ajax({
                    url: '{{ route("admin.flights.mark-ticketed", ":id") }}'.replace(':id', flightId),
                    method: 'POST',
                    data: form.serialize(),
                    headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}' },
                    success: function(res) {
                        feedback.html('<div class="alert alert-success py-2 mb-0">' + (res.message || 'Updated') + '</div>');
                        table.ajax.reload(null, false);
                        setTimeout(function() { loadFlightModal(flightId); }, 700);
                    },
                    error: function(xhr) {
                        var msg = (xhr.responseJSON && xhr.responseJSON.message) ? xhr.responseJSON.message : 'Failed to update ticketing status.';
                        feedback.html('<div class="alert alert-danger py-2 mb-0">' + msg + '</div>');
                        btn.prop('disabled', false);
                    }
                });
            });

            $(document).on('submit', '#admin-verified-refund-form', function(e) {
                e.preventDefault();
                if (!confirm('Confirm that Wakanow has cancelled this booking and refunded our merchant wallet? This will credit the customer wallet.')) {
                    return;
                }
                var form = $(this);
                var flightId = form.data('flight-id');
                var btn = form.find('button[type="submit"]');
                var feedback = $('#admin-flight-action-feedback');
                btn.prop('disabled', true);
                feedback.html('');

                $.ajax({
                    url: '{{ route("admin.flights.verified-refund", ":id") }}'.replace(':id', flightId),
                    method: 'POST',
                    data: form.serialize(),
                    headers: { 'X-CSRF-TOKEN': '{{ csrf_token() }}' },
                    success: function(res) {
                        feedback.html('<div class="alert alert-success py-2 mb-0">' + (res.message || 'Refund processed') + '</div>');
                        table.ajax.reload(null, false);
                        setTimeout(function() { loadFlightModal(flightId); }, 700);
                    },
                    error: function(xhr) {
                        var msg = (xhr.responseJSON && xhr.responseJSON.message) ? xhr.responseJSON.message : 'Failed to process verified refund.';
                        feedback.html('<div class="alert alert-danger py-2 mb-0">' + msg + '</div>');
                        btn.prop('disabled', false);
                    }
                });
            });
        });
    </script>
@endpush
