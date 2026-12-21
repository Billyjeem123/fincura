@extends('dashboard.layout.sms')

@section('content')
    <div class="wrapper">
        <div class="content-page sms-page">
            <div class="content">
                <div class="container-fluid">

                    <div class="row mb-3">
                        <div class="col-md-6">
                            <h1 class="page-title text-dark">Bill Payment Revenue Dashboard</h1>
                            <p class="text-muted">Monitor profit, platform charges, and transactions in real time</p>
                        </div>
                    </div>

                    {{-- ============================================================
                         Row 1: Earnings cards. "Profit" is the discount/commission
                         you get from the provider. "Platform Charges" is the extra
                         markup you add on top for the customer. "Total Earnings" is
                         the two combined — this is what actually belongs to you,
                         as opposed to "Total Revenue" which is gross money moved
                         through the platform (mostly the provider's, not yours).
                    ============================================================ --}}
                    <div class="row mb-4">
                        <div class="col-md-3">
                            <div class="card stats-card border-left-success shadow-sm">
                                <div class="card-body">
                                    <div class="text-xs font-weight-bold text-success text-uppercase mb-1">
                                        Profit <small class="text-muted normal-case">(provider discount)</small>
                                    </div>
                                    <div class="h5 mb-0 font-weight-bold text-gray-800">₦{{ number_format($stats['total_profit'], 2) }}</div>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="card stats-card border-left-info shadow-sm">
                                <div class="card-body">
                                    <div class="text-xs font-weight-bold text-info text-uppercase mb-1">
                                        Platform Charges <small class="text-muted normal-case">(your markup)</small>
                                    </div>
                                    <div class="h5 mb-0 font-weight-bold text-gray-800">₦{{ number_format($stats['total_platform_charges'], 2) }}</div>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="card stats-card border-left-primary shadow-sm">
                                <div class="card-body">
                                    <div class="text-xs font-weight-bold text-primary text-uppercase mb-1">
                                        Total Earnings <small class="text-muted normal-case">(profit + charges)</small>
                                    </div>
                                    <div class="h5 mb-0 font-weight-bold text-gray-800">₦{{ number_format($stats['total_profit'] + $stats['total_platform_charges'], 2) }}</div>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="card stats-card border-left-warning shadow-sm">
                                <div class="card-body">
                                    <div class="text-xs font-weight-bold text-warning text-uppercase mb-1">
                                        Gross Revenue <small class="text-muted normal-case">(volume moved)</small>
                                    </div>
                                    <div class="h5 mb-0 font-weight-bold text-gray-800">₦{{ number_format($stats['total_revenue'], 2) }}</div>
                                </div>
                            </div>
                        </div>
                    </div>

                    {{-- Row 2: transaction health --}}
                    <div class="row mb-4">
                        <div class="col-md-3">
                            <div class="card stats-card border-left-primary shadow-sm">
                                <div class="card-body">
                                    <div class="text-xs font-weight-bold text-primary text-uppercase mb-1">Transactions</div>
                                    <div class="h5 mb-0 font-weight-bold text-gray-800">{{ number_format($stats['total_transactions']) }}</div>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="card stats-card border-left-success shadow-sm">
                                <div class="card-body">
                                    <div class="text-xs font-weight-bold text-success text-uppercase mb-1">Successful</div>
                                    <div class="h5 mb-0 font-weight-bold text-gray-800">{{ number_format($stats['successful_transactions']) }}</div>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="card stats-card border-left-danger shadow-sm">
                                <div class="card-body">
                                    <div class="text-xs font-weight-bold text-danger text-uppercase mb-1">Failed / Other</div>
                                    <div class="h5 mb-0 font-weight-bold text-gray-800">{{ number_format($stats['failed_transactions']) }}</div>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="card stats-card border-left-info shadow-sm">
                                <div class="card-body">
                                    <div class="text-xs font-weight-bold text-info text-uppercase mb-1">Success Rate</div>
                                    <div class="h5 mb-0 font-weight-bold text-gray-800">{{ $stats['success_rate'] }}%</div>
                                </div>
                            </div>
                        </div>
                    </div>

                    {{-- Row 3: timeframe summary (real values from the controller, not hardcoded) --}}
                    <div class="row mb-4">
                        <div class="col-md-3">
                            <div class="card stats-card border-left-primary shadow-sm">
                                <div class="card-body">
                                    <div class="text-xs font-weight-bold text-primary text-uppercase mb-1">Today's Revenue</div>
                                    <div class="h5 mb-0 font-weight-bold text-gray-800">₦{{ number_format($stats['today_revenue'], 2) }}</div>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="card stats-card border-left-primary shadow-sm">
                                <div class="card-body">
                                    <div class="text-xs font-weight-bold text-primary text-uppercase mb-1">This Week</div>
                                    <div class="h5 mb-0 font-weight-bold text-gray-800">₦{{ number_format($stats['week_revenue'], 2) }}</div>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="card stats-card border-left-primary shadow-sm">
                                <div class="card-body">
                                    <div class="text-xs font-weight-bold text-primary text-uppercase mb-1">This Month</div>
                                    <div class="h5 mb-0 font-weight-bold text-gray-800">₦{{ number_format($stats['month_revenue'], 2) }}</div>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="card stats-card border-left-primary shadow-sm">
                                <div class="card-body">
                                    <div class="text-xs font-weight-bold text-primary text-uppercase mb-1">This Year</div>
                                    <div class="h5 mb-0 font-weight-bold text-gray-800">₦{{ number_format($stats['year_revenue'], 2) }}</div>
                                </div>
                            </div>
                        </div>
                    </div>

                    {{-- Chart: profit vs platform charges vs gross revenue --}}
                    <div class="row mb-4">
                        <div class="col-md-12">
                            <div class="card shadow-sm">
                                <div class="card-header bg-light">
                                    <h4 class="card-title mb-0">Monthly Profit, Platform Charges & Revenue Trend</h4>
                                </div>
                                <div class="card-body">
                                    <canvas id="revenueChart" height="120"></canvas>
                                </div>
                            </div>
                        </div>
                    </div>

                    {{-- Top-performing services, driven by real ranked data --}}
                    <div class="row mb-4">
                        <div class="col-md-12">
                            <div class="card shadow-sm">
                                <div class="card-header bg-light">
                                    <h4 class="card-title mb-0">Top-Performing Services Overview</h4>
                                </div>
                                <div class="card-body">
                                    <div class="row text-center">
                                        @foreach(array_slice($topPerforming, 0, 3, true) as $rank => $service)
                                            <div class="col-md-4 @if($rank < 3) border-end @endif">
                                                <span class="badge {{ $rank == 1 ? 'bg-success' : ($rank == 2 ? 'bg-primary' : 'bg-secondary') }} mb-1">
                                                    {{ $rank }}{{ $rank == 1 ? 'st' : ($rank == 2 ? 'nd' : 'rd') }} Place
                                                </span>
                                                <h5 class="fw-bold mb-1">{{ $service['name'] }}</h5>
                                                <p class="text-muted mb-0">
                                                    Revenue: ₦{{ number_format($service['revenue'], 2) }}<br>
                                                    <small>Profit ₦{{ number_format($service['profit'], 2) }} · Charges ₦{{ number_format($service['charges'], 2) }} · {{ $service['count'] }} txns</small>
                                                </p>
                                            </div>
                                        @endforeach
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    {{-- Revenue by service + Provider performance, both now
                         show profit and platform_charges side by side --}}
                    <div class="row mb-4">
                        <div class="col-md-6 mb-4 mb-md-0">
                            <div class="card shadow-sm h-100">
                                <div class="card-header bg-light">
                                    <h4 class="card-title mb-0">Revenue by Service</h4>
                                </div>
                                <div class="card-body py-3">
                                    <div class="table-responsive">
                                        <table class="table table-hover align-middle mb-0">
                                            <thead class="table-light">
                                            <tr>
                                                <th>Service</th>
                                                <th>Revenue (₦)</th>
                                                <th>Profit (₦)</th>
                                                <th>Charges (₦)</th>
                                                <th>Txns</th>
                                            </tr>
                                            </thead>
                                            <tbody>
                                            @foreach($services as $key => $revenue)
                                                @if($revenue > 0 || $serviceCounts[$key] > 0)
                                                    <tr class="clickable-service" data-service="{{ $key }}" style="cursor: pointer;">
                                                        <td>
                                                            <strong>{{ $key === 'cable_tv' ? 'Cable TV' : ucfirst($key) }}</strong>
                                                        </td>
                                                        <td>{{ number_format($revenue, 2) }}</td>
                                                        <td>{{ number_format($serviceProfit[$key] ?? 0, 2) }}</td>
                                                        <td>{{ number_format($serviceCharges[$key] ?? 0, 2) }}</td>
                                                        <td>{{ number_format($serviceCounts[$key] ?? 0) }}</td>
                                                    </tr>
                                                @endif
                                            @endforeach
                                            </tbody>
                                        </table>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="col-md-6">
                            <div class="card shadow-sm h-100">
                                <div class="card-header bg-light">
                                    <h4 class="card-title mb-0">Provider Performance by Type</h4>
                                </div>
                                <div class="card-body py-3">
                                    <div class="table-responsive">
                                        <table class="table table-hover align-middle mb-0">
                                            <thead class="table-light">
                                            <tr>
                                                <th>Service Type</th>
                                                <th>Revenue (₦)</th>
                                                <th>Profit (₦)</th>
                                                <th>Charges (₦)</th>
                                            </tr>
                                            </thead>
                                            <tbody>
                                            @forelse($providers as $name => $data)
                                                <tr>
                                                    <td><strong>{{ $name }}</strong></td>
                                                    <td>{{ number_format($data['revenue'], 2) }}</td>
                                                    <td>{{ number_format($data['profit'], 2) }}</td>
                                                    <td>{{ number_format($data['charges'], 2) }}</td>
                                                </tr>
                                            @empty
                                                <tr>
                                                    <td colspan="4" class="text-center text-muted py-3">No active transaction metrics found.</td>
                                                </tr>
                                            @endforelse
                                            </tbody>
                                        </table>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    {{-- Daily breakdown, now includes profit + charges + total earned --}}
                    <div class="row mb-4">
                        <div class="col-md-12">
                            <div class="card shadow-sm">
                                <div class="card-header bg-light">
                                    <h4 class="card-title mb-0">Daily Aggregated Breakdown (Last 7 Days)</h4>
                                </div>
                                <div class="card-body py-3">
                                    <div class="table-responsive">
                                        <table class="table table-bordered table-hover align-middle mb-0">
                                            <thead class="table-light">
                                            <tr>
                                                <th>Date</th>
                                                <th>Airtime</th>
                                                <th>Data</th>
                                                <th>Electricity</th>
                                                <th>Cable TV</th>
                                                <th>Betting</th>
                                                <th>Profit (₦)</th>
                                                <th>Charges (₦)</th>
                                                <th>Total Earned (₦)</th>
                                            </tr>
                                            </thead>
                                            <tbody>
                                            @forelse($dailyBreakdown as $day)
                                                <tr>
                                                    <td><strong>{{ $day['date'] }}</strong></td>
                                                    <td>₦{{ number_format($day['airtime'], 2) }}</td>
                                                    <td>₦{{ number_format($day['data'], 2) }}</td>
                                                    <td>₦{{ number_format($day['electricity'], 2) }}</td>
                                                    <td>₦{{ number_format($day['cable_tv'], 2) }}</td>
                                                    <td>₦{{ number_format($day['betting'], 2) }}</td>
                                                    <td>₦{{ number_format($day['profit'], 2) }}</td>
                                                    <td>₦{{ number_format($day['charges'], 2) }}</td>
                                                    <td><span class="text-success fw-bold">₦{{ number_format($day['total'], 2) }}</span></td>
                                                </tr>
                                            @empty
                                                <tr>
                                                    <td colspan="9" class="text-center text-muted py-3">No live transactional logs recorded in the past 7 days.</td>
                                                </tr>
                                            @endforelse
                                            </tbody>
                                        </table>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>



                    {{-- Filters (unchanged) --}}
                    <div class="row mb-4">
                        <div class="col-md-12">
                            <div class="card border-0 shadow-sm">
                                <div class="card-body">
                                    <div class="row g-3 align-items-end">
                                        <div class="col-md-3">
                                            <label class="form-label fw-bold">Timeframe Filter</label>
                                            <select id="timeframe" class="form-control">
                                                <option value="">Select Timeframe</option>
                                                <option value="today">Today</option>
                                                <option value="yesterday">Yesterday</option>
                                                <option value="last_7_days">Last 7 Days</option>
                                                <option value="last_30_days">Last 30 Days</option>
                                                <option value="this_month">This Month</option>
                                                <option value="last_month">Last Month</option>
                                                <option value="this_year">This Year</option>
                                                <option value="custom">Custom Date Range</option>
                                            </select>
                                        </div>
                                        <div class="col-md-2">
                                            <label class="form-label fw-bold">Start Date</label>
                                            <input type="date" id="start_date" class="form-control">
                                        </div>
                                        <div class="col-md-2">
                                            <label class="form-label fw-bold">End Date</label>
                                            <input type="date" id="end_date" class="form-control">
                                        </div>
                                        <div class="col-md-2">
                                            <label class="form-label fw-bold">Service Category</label>
                                            <select id="service_category" class="form-control">
                                                <option value="">All Services</option>
                                                @foreach($services as $key => $revenue)
                                                    <option value="{{ $key }}">{{ ucfirst(str_replace('_', ' ', $key)) }}</option>
                                                @endforeach
                                            </select>
                                        </div>
                                        <div class="col-md-3">
                                            <label class="form-label fw-bold">Provider</label>
                                            <select id="provider" class="form-control">
                                                <option value="">All Providers</option>
                                                @foreach(array_keys($providers) as $providerName)
                                                    <option value="{{ $providerName }}">{{ $providerName }}</option>
                                                @endforeach
                                            </select>
                                        </div>
                                        <div class="col-md-3">
                                            <label class="form-label fw-bold">Payment Status</label>
                                            <select id="payment_status" class="form-control">
                                                <option value="">All</option>
                                                <option value="delivered">Delivered</option>
                                                <option value="successful">Successful</option>
                                                <option value="failed">Failed</option>
                                                <option value="pending">Pending</option>
                                            </select>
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


                    {{-- Ledger (server-side datatable, unchanged wiring —
                         make sure your revenue.data endpoint also returns
                         a `platform_charges` field, since we now show it) --}}
                    <div class="row mb-4">
                        <div class="col-12">
                            <div class="card shadow-sm">
                                <div class="card-header bg-light">
                                    <h4 class="card-title mb-0">Revenue Transactions Ledger</h4>
                                </div>
                                <div class="card-body py-3">
                                    <div class="table-responsive">
                                        <table id="revenue-datatable" class="table table-hover dt-responsive nowrap w-100">
                                            <thead class="table-light">
                                            <tr>
                                                <th>#</th>
                                                <th>Transaction ID</th>
                                                <th>Product</th>
                                                <th>Platform</th>
                                                <th>Amount</th>
                                                <th>Profit</th>
                                                <th>Platform Charges</th>
                                                <th>Status</th>
                                                <th>Channel</th>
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

                    {{-- Reconciliation --}}
                    <div class="row mb-2">
                        <div class="col-12">
                            <div class="card border-left-warning shadow-sm">
                                <div class="card-header bg-light">
                                    <h4 class="card-title text-dark mb-0"> Revenue Reconciliation</h4>
                                </div>
                                <div class="card-body py-3">
                                    <div class="table-responsive">
                                        <table class="table table-striped align-middle mb-0">
                                            <thead class="table-dark">
                                            <tr>
                                                <th style="width: 30%">Metric</th>
                                                <th style="width: 70%">What it means</th>
                                            </tr>
                                            </thead>
                                            <tbody>
                                            <tr>
                                                <td><span class="badge bg-success p-2">Revenue Earned</span></td>
                                                <td>
                                                    <strong>₦{{ number_format($reconciliation['earned'], 2) }}</strong> total earned (yours, not gross volume).
                                                    <div class="small text-muted mt-1">
                                                        • Profit (provider discount): ₦{{ number_format($reconciliation['provider_discounts'], 2) }} <br>
                                                        • Platform Charges (your markup): ₦{{ number_format($reconciliation['platform_charges'], 2) }}
                                                    </div>
                                                </td>
                                            </tr>
{{--                                            <tr>--}}
{{--                                                <td><span class="badge bg-primary p-2">Revenue Transferred</span></td>--}}
{{--                                                <td>₦{{ number_format($reconciliation['transferred'], 2) }} already settled out to the SafeHaven revenue vault.</td>--}}
{{--                                            </tr>--}}
{{--                                            <tr>--}}
{{--                                                <td><span class="badge bg-warning text-dark p-2">Pending Revenue</span></td>--}}
{{--                                                <td>₦{{ number_format($reconciliation['pending'], 2) }} earned but not yet settled/transferred.</td>--}}
{{--                                            </tr>--}}
                                            </tbody>
                                        </table>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                </div>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <script>
        const ctx = document.getElementById('revenueChart').getContext('2d');
        const revenueChart = new Chart(ctx, {
            type: 'bar',
            data: {
                labels: {!! json_encode($chartMonths) !!},
                datasets: [
                    {
                        label: 'Profit (₦)',
                        data: {!! json_encode($chartProfits) !!},
                        backgroundColor: 'rgba(40, 167, 69, 0.6)',
                        borderColor: 'rgba(40, 167, 69, 1)',
                        borderWidth: 1,
                    },
                    {
                        label: 'Platform Charges (₦)',
                        data: {!! json_encode($chartPlatformCharges) !!},
                        backgroundColor: 'rgba(23, 162, 184, 0.6)',
                        borderColor: 'rgba(23, 162, 184, 1)',
                        borderWidth: 1,
                    },
                    {
                        label: 'Gross Revenue (₦)',
                        data: {!! json_encode($chartRevenues) !!},
                        backgroundColor: 'rgba(91, 115, 232, 0.6)',
                        borderColor: 'rgba(91, 115, 232, 1)',
                        borderWidth: 1,
                    }
                ]
            },
            options: {
                responsive: true,
                scales: {
                    y: { beginAtZero: true, ticks: { callback: value => '₦' + value.toLocaleString() } },
                },
                plugins: {
                    legend: { position: 'top' },
                    tooltip: { mode: 'index', intersect: false },
                },
            },
        });
    </script>

    <style>
        .stats-card { transition: transform .2s; border-radius: 10px; }
        .stats-card:hover { transform: translateY(-3px); }
        .border-left-primary { border-left: 4px solid #5b73e8 !important; }
        .border-left-success { border-left: 4px solid #28a745 !important; }
        .border-left-info { border-left: 4px solid #17a2b8 !important; }
        .border-left-warning { border-left: 4px solid #ffc107 !important; }
        .border-left-danger { border-left: 4px solid #dc3545 !important; }
        .normal-case { text-transform: none; font-weight: normal; }
    </style>

    @push('scripts')
        <script src="https://cdn.datatables.net/1.13.6/js/jquery.dataTables.min.js"></script>
        <script src="https://cdn.datatables.net/1.13.6/js/dataTables.bootstrap5.min.js"></script>

        <script>
            $(document).ready(function() {
                var table = $('#revenue-datatable').DataTable({
                    processing: true,
                    serverSide: true,
                    ajax: {
                        url: '{{ route("revenue.data") }}',
                        data: function (d) {
                            d.start_date = $('#start_date').val();
                            d.end_date = $('#end_date').val();
                            d.timeframe = $('#timeframe').val();
                            d.service_category = $('#service_category').val();
                            d.provider = $('#provider').val();
                            d.payment_status = $('#payment_status').val();
                        }
                    },
                    columns: [
                        { data: 'DT_RowIndex', name: 'DT_RowIndex', orderable: false, searchable: false },
                        { data: 'transaction_id', name: 'transaction_id' },
                        { data: 'product_name', name: 'product_name' },
                        { data: 'platform', name: 'platform' },
                        { data: 'amount', name: 'amount' },
                        { data: 'profit', name: 'profit' },
                        { data: 'platform_charges', name: 'platform_charges' },
                        { data: 'status', name: 'status' },
                        { data: 'channel', name: 'channel', defaultContent: 'Web' },
                        {
                            data: 'transaction_date',
                            name: 'transaction_date',
                            render: function(data) { return data.display; }
                        }
                    ],
                    order: [[9, 'desc']],
                    pageLength: 25
                });

                $('.clickable-service').on('click', function() {
                    var serviceKey = $(this).data('service');
                    $('#service_category').val(serviceKey).change();
                    table.draw();
                    $('html, body').animate({ scrollTop: $("#revenue-datatable").offset().top - 100 }, 200);
                });

                $('#filter-btn').on('click', function(e) {
                    e.preventDefault();
                    table.draw();
                });

                $('#reset-btn').on('click', function(e) {
                    e.preventDefault();
                    $('#start_date').val('');
                    $('#end_date').val('');
                    $('#timeframe').val('');
                    $('#service_category').val('');
                    $('#provider').val('');
                    $('#payment_status').val('');
                    table.draw();
                });
            });
        </script>
    @endpush
@endsection
