@extends('dashboard.layout.sms')

@section('content')
    <div class="wrapper">
        <div class="content-page sms-page">
            <div class="content">
                <div class="container-fluid">

                    <!-- Header -->
                    <div class="row mb-3">
                        <div class="col-md-12">
                            <h1 class="page-title text-dark">FX Conversions & Trading Analytics</h1>
                        </div>
                    </div>

                    <!-- KPI Metric Cards -->
                    <div class="row mb-4">
                        <div class="col-md-3">
                            <div class="card border-0 shadow-sm">
                                <div class="card-body">
                                    <small class="text-muted fw-bold d-block">USDT SOLD → NGN PAID</small>
                                    <h4 class="text-success fw-bold my-1">₦{{ number_format($stats['total_ngn_payout'], 2) }}</h4>
                                    <small class="text-muted">Total: ${{ number_format($stats['total_usdt_sold'], 2) }} USDT</small>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="card border-0 shadow-sm">
                                <div class="card-body">
                                    <small class="text-muted fw-bold d-block">NGN DEBITED → USDT CREDITED</small>
                                    <h4 class="text-primary fw-bold my-1">₦{{ number_format($stats['total_ngn_bought'], 2) }}</h4>
                                    <small class="text-muted">Total: ${{ number_format($stats['total_usdt_credited'], 2) }} USDT</small>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="card border-0 shadow-sm">
                                <div class="card-body">
                                    <small class="text-muted fw-bold d-block">ESTIMATED FX MARKUP REVENUE</small>
                                    <h4 class="text-warning fw-bold my-1">₦{{ number_format($stats['total_fx_revenue'], 2) }}</h4>
                                    <small class="text-muted">Earned via Spread</small>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="card border-0 shadow-sm">
                                <div class="card-body">
                                    <small class="text-muted fw-bold d-block">TOTAL CONVERSIONS</small>
                                    <h4 class="text-dark fw-bold my-1">{{ number_format($stats['total_count']) }}</h4>
                                    <small class="text-muted">Completed Transactions</small>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- DataTable -->
                    <div class="row mb-3 bg-white shadow-sm rounded">
                        <div class="table-responsive p-3">
                            <table id="conversions-datatable" class="table table-hover dt-responsive nowrap w-100 table-centered mb-0">
                                <thead class="table-light">
                                <tr>
                                    <th>#</th>
                                    <th>Customer</th>
                                    <th>Direction</th>
                                    <th>Debited Amount</th>
                                    <th>Credited Amount</th>
                                    <th>NGN Wallet Balance</th>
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
@endsection

@push('scripts')
    <script src="https://cdn.datatables.net/1.13.6/js/jquery.dataTables.min.js"></script>
    <script src="https://cdn.datatables.net/1.13.6/js/dataTables.bootstrap5.min.js"></script>
    <script>
        $(document).ready(function() {
            $('#conversions-datatable').DataTable({
                processing: true,
                serverSide: true,
                ajax: '{{ route("admin.conversions.data") }}',
                columns: [
                    { data: 'DT_RowIndex', name: 'id', orderable: false, searchable: false },
                    { data: 'customer', name: 'users.first_name' },
                    { data: 'direction', name: 'type' },
                    { data: 'amount_debited', name: 'amount' },
                    { data: 'amount_credited', name: 'description' },
                    { data: 'wallet_impact', name: 'amount_after' },
                    { data: 'status', name: 'status' },
                    { data: 'date', name: 'created_at' }
                ]
            });
        });
    </script>
@endpush
