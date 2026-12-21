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
                                <h4 class="page-title text-dark">Revenue Sweep Analytics &amp; Reports</h4>
                                <p class="text-muted mb-0">Filter revenue transactions by timeframe and specific service category.</p>
                            </div>
                        </div>
                    </div>

                    <!-- Filter Form Card -->
                    <div class="card shadow-sm mb-4">
                        <div class="card-body">
                            <form method="GET" action="{{ route('revenue.sweeps.analytics') }}" class="row g-3 align-items-end">
                                <div class="col-md-2">
                                    <label class="form-label fw-semibold text-muted small">Timeframe</label>
                                    <select name="filter_type" id="filter_type" class="form-select form-select-sm" onchange="toggleDateInputs(this.value)">
                                        <option value="day" {{ $filterType === 'day' ? 'selected' : '' }}>Day</option>
                                        <option value="month" {{ $filterType === 'month' ? 'selected' : '' }}>Month</option>
                                        <option value="year" {{ $filterType === 'year' ? 'selected' : '' }}>Year</option>
                                        <option value="custom" {{ $filterType === 'custom' ? 'selected' : '' }}>Custom Range</option>
                                    </select>
                                </div>

                                <div class="col-md-2" id="input-day" style="display: {{ $filterType === 'day' ? 'block' : 'none' }}">
                                    <label class="form-label fw-semibold text-muted small">Select Date</label>
                                    <input type="date" name="date" value="{{ request('date', date('Y-m-d')) }}" class="form-control form-control-sm">
                                </div>

                                <div class="col-md-2" id="input-month" style="display: {{ $filterType === 'month' ? 'block' : 'none' }}">
                                    <label class="form-label fw-semibold text-muted small">Select Month</label>
                                    <input type="month" name="month" value="{{ request('month', date('Y-m')) }}" class="form-control form-control-sm">
                                </div>

                                <div class="col-md-2" id="input-year" style="display: {{ $filterType === 'year' ? 'block' : 'none' }}">
                                    <label class="form-label fw-semibold text-muted small">Select Year</label>
                                    <input type="number" name="year" value="{{ request('year', date('Y')) }}" class="form-control form-control-sm">
                                </div>

                                <div class="col-md-4" id="input-custom" style="display: {{ $filterType === 'custom' ? 'flex' : 'none' }}; gap: 8px;">
                                    <div class="w-50">
                                        <label class="form-label fw-semibold text-muted small">Start Date</label>
                                        <input type="date" name="start_date" value="{{ request('start_date') }}" class="form-control form-control-sm">
                                    </div>
                                    <div class="w-50">
                                        <label class="form-label fw-semibold text-muted small">End Date</label>
                                        <input type="date" name="end_date" value="{{ request('end_date') }}" class="form-control form-control-sm">
                                    </div>
                                </div>

                                <div class="col-md-3">
                                    <label class="form-label fw-semibold text-muted small">Filter Service</label>
                                    <select name="service" class="form-select form-select-sm">
                                        <option value="all">All Services</option>
                                        @foreach($sweepableServices as $service)
                                            <option value="{{ $service }}" {{ $selectedService === $service ? 'selected' : '' }}>
                                                {{ ucwords(str_replace('_', ' ', $service)) }}
                                            </option>
                                        @endforeach
                                    </select>
                                </div>

                                <div class="col-md-1">
                                    <button type="submit" class="btn btn-primary btn-sm w-100 shadow-sm">Filter</button>
                                </div>
                            </form>
                        </div>
                    </div>

                    <!-- Summary KPI Cards -->
                    <div class="row mb-4">
                        <div class="col-md-3">
                            <div class="card stats-card border-left-success shadow-sm">
                                <div class="card-body">
                                    <div class="text-xs font-weight-bold text-success text-uppercase mb-1">Total Filtered Volume</div>
                                    <div class="h4 mb-0 font-weight-bold text-gray-800">₦{{ number_format((float) $summary->total_swept_volume, 2) }}</div>
                                    <small class="text-muted">{{ number_format($summary->total_count) }} transactions</small>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="card stats-card border-left-info shadow-sm">
                                <div class="card-body">
                                    <div class="text-xs font-weight-bold text-info text-uppercase mb-1">Completed Sweeps</div>
                                    <div class="h4 mb-0 font-weight-bold text-gray-800">{{ number_format($summary->completed_count) }}</div>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="card stats-card border-left-warning shadow-sm">
                                <div class="card-body">
                                    <div class="text-xs font-weight-bold text-warning text-uppercase mb-1">Needs Review</div>
                                    <div class="h4 mb-0 font-weight-bold text-gray-800">{{ number_format($summary->needs_review_count) }}</div>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="card stats-card border-left-danger shadow-sm">
                                <div class="card-body">
                                    <div class="text-xs font-weight-bold text-danger text-uppercase mb-1">Failed Sweeps</div>
                                    <div class="h4 mb-0 font-weight-bold text-gray-800">{{ number_format($summary->failed_count) }}</div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- DataTables Card -->
                    <div class="card shadow-sm">
                        <div class="card-body">
                            <h4 class="header-title mb-3">Filtered Revenue Transactions</h4>
                            <table id="analytics-datatable" class="table table-hover dt-responsive nowrap w-100 table-centered">
                                <thead class="table-light">
                                <tr>
                                    <th>TX ID</th>
                                    <th>User</th>
                                    <th>Service / Ref</th>
                                    <th>Sweep Total</th>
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
            $('#analytics-datatable').DataTable({
                processing: true,
                serverSide: true,
                ajax: {
                    url: "{{ route('revenue.sweeps.analytics.data') }}",
                    data: function (d) {
                        d.filter_type = $('#filter_type').val();
                        d.date = $('input[name="date"]').val();
                        d.month = $('input[name="month"]').val();
                        d.year = $('input[name="year"]').val();
                        d.start_date = $('input[name="start_date"]').val();
                        d.end_date = $('input[name="end_date"]').val();
                        d.service = $('select[name="service"]').val();
                    }
                },
                order: [[5, 'desc']],
                columns: [
                    { data: 'id', name: 'id' },
                    { data: 'user_info', name: 'user_info' },
                    { data: 'service_info', name: 'category' },
                    { data: 'amount_breakdown', name: 'amount' },
                    { data: 'sweep_status_badge', name: 'fee_sweep_status' },
                    { data: 'created_at', name: 'created_at' },
                ]
            });
        });

        function toggleDateInputs(val) {
            document.getElementById('input-day').style.display = val === 'day' ? 'block' : 'none';
            document.getElementById('input-month').style.display = val === 'month' ? 'block' : 'none';
            document.getElementById('input-year').style.display = val === 'year' ? 'block' : 'none';
            document.getElementById('input-custom').style.display = val === 'custom' ? 'flex' : 'none';
        }
    </script>
@endpush
