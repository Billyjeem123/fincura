@extends('dashboard.layout.sms')

@section('content')
    <div class="wrapper">
        <div class="content-page sms-page">
            <div class="content">
                <div class="container-fluid">
                    <div class="row mb-3">
                        <div class="col-md-6">
                            <h1 class="page-title text-dark">Transaction Log Overview</h1>
                            <p class="text-muted">VTPass, Bank Transfers & Deposits Analysis</p>
                        </div>
                    </div>

                    <div class="row mb-4">
                        <div class="col-md-3">
                            <div class="card stats-card border-left-success shadow-sm">
                                <div class="card-body">
                                    <div class="text-xs font-weight-bold text-success text-uppercase mb-1">Total Charges (Earnings)</div>
                                    <div class="h5 mb-0 font-weight-bold text-gray-800">₦{{ number_format($stats['total_charges'], 2) }}</div>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="card stats-card border-left-primary shadow-sm">
                                <div class="card-body">
                                    <div class="text-xs font-weight-bold text-primary text-uppercase mb-1">Total Volume</div>
                                    <div class="h5 mb-0 font-weight-bold text-gray-800">₦{{ number_format($stats['total_volume'], 2) }}</div>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="card stats-card border-left-info shadow-sm">
                                <div class="card-body">
                                    <div class="text-xs font-weight-bold text-info text-uppercase mb-1">Log Entries</div>
                                    <div class="h5 mb-0 font-weight-bold text-gray-800">{{ $stats['total_count'] }}</div>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="card stats-card border-left-warning shadow-sm">
                                <div class="card-body">
                                    <div class="text-xs font-weight-bold text-warning text-uppercase mb-1">Successful</div>
                                    <div class="h5 mb-0 font-weight-bold text-gray-800">{{ $stats['successful_count'] }}</div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="row mb-4">
                        <div class="col-md-12">
                            <div class="card shadow-sm">
                                <div class="card-header bg-light">
                                    <h4 class="card-title mb-0">Charges & Volume Trend</h4>
                                </div>
                                <div class="card-body">
                                    <canvas id="logChart" height="100"></canvas>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="card border-0 shadow-sm mb-4">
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

                    <div class="card shadow-sm">
                        <div class="card-body">
                            <table id="log-datatable" class="table table-hover w-100">
                                <thead class="table-light">
                                <tr>
                                    <th>#</th>
                                    <th>Reference</th>
                                    <th>User</th>
                                    <th>Category</th>
                                    <th>Amount</th>
                                    <th>Charges</th>
                                    <th>Status</th>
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

    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <script>
        // Chart Logic
        const ctx = document.getElementById('logChart').getContext('2d');
        new Chart(ctx, {
            type: 'bar', // Change 'line' to 'bar'
            data: {
                labels: {!! json_encode($chartMonths) !!},
                datasets: [
                    {
                        label: 'Charges (₦)',
                        data: {!! json_encode($chartCharges) !!},
                        backgroundColor: 'rgba(40, 167, 69, 0.7)', // Solid green
                        borderColor: '#28a745',
                        borderWidth: 1
                    },
                    {
                        label: 'Total Volume (₦)',
                        data: {!! json_encode($chartVolume) !!},
                        backgroundColor: 'rgba(91, 115, 232, 0.7)', // Solid blue
                        borderColor: '#5b73e8',
                        borderWidth: 1
                    }
                ]
            },
            options: {
                responsive: true,
                scales: {
                    y: {
                        beginAtZero: true,
                        ticks: {
                            callback: function(value) {
                                return '₦' + value.toLocaleString();
                            }
                        }
                    }
                }
            }
        });
    </script>

    @push('scripts')
        <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
        <script src="https://cdn.datatables.net/1.13.6/js/jquery.dataTables.min.js"></script>
        <script src="https://cdn.datatables.net/1.13.6/js/dataTables.bootstrap5.min.js"></script>

        <script>
            $(document).ready(function() {
                var table = $('#log-datatable').DataTable({
                    processing: true,
                    serverSide: true,
                    ajax: {
                        url: '{{ route("transactions.data") }}',
                        data: function (d) {
                            d.start_date = $('#start_date').val();
                            d.end_date = $('#end_date').val();
                        }
                    },
                    columns: [
                        { data: 'DT_RowIndex', name: 'id', orderable: false, searchable: false },
                        { data: 'transaction_reference', name: 'transaction_reference' },
                        { data: 'user', name: 'user_id' },
                        { data: 'category', name: 'category' },
                        { data: 'amount', name: 'amount' },
                        { data: 'charges', name: 'charges' },
                        { data: 'status', name: 'status' },
                        { data: 'created_at', name: 'created_at' }
                    ],
                    order: [[7, 'desc']]
                });

                $('#filter-btn').click(function() { table.draw(); });
                $('#reset-btn').click(function() {
                    $('#start_date, #end_date').val('');
                    table.draw();
                });
            });
        </script>
    @endpush

    <style>
        .border-left-primary { border-left: 4px solid #5b73e8 !important; }
        .border-left-success { border-left: 4px solid #28a745 !important; }
        .border-left-info { border-left: 4px solid #17a2b8 !important; }
        .border-left-warning { border-left: 4px solid #ffc107 !important; }
    </style>
@endsection
