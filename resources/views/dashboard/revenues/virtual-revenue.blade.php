@extends('dashboard.layout.sms')

@section('content')
    <div class="wrapper">
        <div class="content-page sms-page">
            <div class="content">
                <div class="container-fluid">

                    <div class="row mb-3">
                        <div class="col-md-6">
                            <h1 class="page-title text-dark">Virtual Card Revenue</h1>
                            <p class="text-muted">Funding & Withdrawal analysis across NGN/USD wallets</p>
                        </div>
                    </div>

                    <h5 class="text-uppercase fw-bold text-primary mb-3">NGN Operations</h5>
                    <div class="row mb-4">
                        <div class="col-md-4">
                            <div class="card stats-card border-left-success shadow-sm">
                                <div class="card-body">
                                    <div class="text-xs font-weight-bold text-success text-uppercase mb-1">NGN Earnings</div>
                                    <div class="h5 mb-0 font-weight-bold text-gray-800">₦{{ number_format($statsNgn['earnings'], 2) }}</div>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-4">
                            <div class="card stats-card border-left-primary shadow-sm">
                                <div class="card-body">
                                    <div class="text-xs font-weight-bold text-primary text-uppercase mb-1">NGN Volume</div>
                                    <div class="h5 mb-0 font-weight-bold text-gray-800">₦{{ number_format($statsNgn['volume'], 2) }}</div>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-4">
                            <div class="card stats-card border-left-info shadow-sm">
                                <div class="card-body">
                                    <div class="text-xs font-weight-bold text-info text-uppercase mb-1">Successful Txns (NGN)</div>
                                    <div class="h5 mb-0 font-weight-bold text-gray-800">{{ $statsNgn['count'] }}</div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <h5 class="text-uppercase fw-bold text-info mb-3">USD Operations</h5>
                    <div class="row mb-4">
                        <div class="col-md-4">
                            <div class="card stats-card border-left-success shadow-sm">
                                <div class="card-body">
                                    <div class="text-xs font-weight-bold text-success text-uppercase mb-1">USD Earnings</div>
                                    <div class="h5 mb-0 font-weight-bold text-gray-800">${{ number_format($statsUsd['earnings'], 2) }}</div>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-4">
                            <div class="card stats-card border-left-primary shadow-sm">
                                <div class="card-body">
                                    <div class="text-xs font-weight-bold text-primary text-uppercase mb-1">USD Volume</div>
                                    <div class="h5 mb-0 font-weight-bold text-gray-800">${{ number_format($statsUsd['volume'], 2) }}</div>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-4">
                            <div class="card stats-card border-left-info shadow-sm">
                                <div class="card-body">
                                    <div class="text-xs font-weight-bold text-info text-uppercase mb-1">Successful Txns (USD)</div>
                                    <div class="h5 mb-0 font-weight-bold text-gray-800">{{ $statsUsd['count'] }}</div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="row">
                        <div class="col-12">
                            <div class="card shadow-sm">
                                <div class="card-header bg-light d-flex justify-content-between align-items-center">
                                    <h4 class="card-title mb-0">Card Transaction Logs</h4>
                                    <select id="currency-filter" class="form-select form-select-sm w-auto">
                                        <option value="">All Currencies</option>
                                        <option value="NGN">NGN Only</option>
                                        <option value="USD">USD Only</option>
                                    </select>
                                </div>
                                <div class="card-body">
                                    <table id="card-datatable" class="table table-hover w-100">
                                        <thead class="table-light">
                                        <tr>
                                            <th>#</th>
                                            <th>Reference</th>
                                            <th>User</th>
                                            <th>Amount</th>
                                            <th>Charges</th>
                                            <th>Currency</th>
                                            <th>Category</th>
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
        </div>
    </div>

    @push('scripts')
        <script src="https://cdn.datatables.net/1.13.6/js/jquery.dataTables.min.js"></script>
        <script src="https://cdn.datatables.net/1.13.6/js/dataTables.bootstrap5.min.js"></script>
        <script>
            $(document).ready(function() {
                var table = $('#card-datatable').DataTable({
                    processing: true,
                    serverSide: true,
                    ajax: {
                        url: '{{ route("virtual-cards.data") }}',
                        data: function (d) {
                            d.currency = $('#currency-filter').val();
                        }
                    },
                    columns: [
                        { data: 'DT_RowIndex', name: 'id', orderable: false, searchable: false },
                        { data: 'transaction_reference', name: 'transaction_reference' },
                        { data: 'user', name: 'user_id' },
                        { data: 'amount', name: 'amount' },
                        { data: 'charges', name: 'charges' },
                        { data: 'currency', name: 'currency' },
                        { data: 'category', name: 'category' },
                        { data: 'status', name: 'status' },
                        { data: 'created_at', name: 'created_at' }
                    ]
                });

                $('#currency-filter').change(function() { table.draw(); });
            });
        </script>
    @endpush
@endsection
