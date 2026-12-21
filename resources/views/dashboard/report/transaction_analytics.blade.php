@extends('dashboard.layout.report')

@section('content')
    <div class="wrapper">
        <div class="content-page report-page">
            <div class="content">
                <div class="container-fluid pt-3">

                    <!-- Header & Period Filter -->
                    <div class="row mb-3 align-items-center">
                        <div class="col-md-6">
                            <h3 class="page-title text-dark fw-bold m-0">Transaction Logs Analytics</h3>
                            <p class="text-muted mb-0">Real-time performance metrics, volume trends, provider health, and revenue generated.</p>
                        </div>
                        <div class="col-md-6 text-md-end">
                            <form method="GET" action="{{ route('transactions.analytics') }}" class="d-inline-block">
                                <select name="range" class="form-select border-1 shadow-sm" onchange="this.form.submit()">
                                    <option value="7_days" {{ $range == '7_days' ? 'selected' : '' }}>Last 7 Days</option>
                                    <option value="30_days" {{ $range == '30_days' ? 'selected' : '' }}>Last 30 Days</option>
                                    <option value="6_months" {{ $range == '6_months' ? 'selected' : '' }}>Last 6 Months</option>
                                    <option value="1_year" {{ $range == '1_year' ? 'selected' : '' }}>Last 1 Year</option>
                                </select>
                            </form>
                        </div>
                    </div>

                    <!-- KPI Metric Cards -->
                    <div class="row">
                        <div class="col-md-3 mb-3">
                            <div class="card card-body border-0 shadow-sm">
                                <small class="text-muted text-uppercase fw-semibold">Total Processed Volume</small>
                                <h2 class="fw-bold text-success my-1">₦{{ number_format($totalVolume, 2) }}</h2>
                                <span class="text-muted small"><i class="uil-check-circle text-success"></i> Successful transactions</span>
                            </div>
                        </div>
                        <div class="col-md-3 mb-3">
                            <div class="card card-body border-0 shadow-sm">
                                <small class="text-muted text-uppercase fw-semibold">Total Service Charges / Revenue</small>
                                <h2 class="fw-bold text-primary my-1">₦{{ number_format($totalCharges, 2) }}</h2>
                                <span class="text-muted small"><i class="uil-coins text-primary"></i> Gross fee income</span>
                            </div>
                        </div>
                        <div class="col-md-3 mb-3">
                            <div class="card card-body border-0 shadow-sm">
                                <small class="text-muted text-uppercase fw-semibold">Success Rate</small>
                                <h2 class="fw-bold text-dark my-1">{{ $successRate }}%</h2>
                                <span class="text-muted small">{{ number_format($totalCount) }} total requests</span>
                            </div>
                        </div>
                        <div class="col-md-3 mb-3">
                            <div class="card card-body border-0 shadow-sm">
                                <small class="text-muted text-uppercase fw-semibold">Average Ticket Size</small>
                                <h2 class="fw-bold text-info my-1">₦{{ number_format($avgAmount, 2) }}</h2>
                                <span class="text-muted small">Per transaction</span>
                            </div>
                        </div>
                    </div>

                    <!-- Trend Line Chart -->
                    <div class="row mb-4">
                        <div class="col-12">
                            <div class="card border-0 shadow-sm">
                                <div class="card-body">
                                    <h4 class="header-title mb-3">Volume & Revenue Trajectory</h4>
                                    <div style="height: 350px;">
                                        <canvas id="transactionTrendChart"></canvas>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Breakdown Sections -->
                    <div class="row">
                        <!-- Provider Share Chart -->
                        <div class="col-md-5 mb-4">
                            <div class="card border-0 shadow-sm h-100">
                                <div class="card-body">
                                    <h4 class="header-title mb-3">Volume by Gateway Provider</h4>
                                    <div style="height: 280px;">
                                        <canvas id="providerBreakdownChart"></canvas>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Category / Service Table -->
                        <div class="col-md-7 mb-4">
                            <div class="card border-0 shadow-sm h-100">
                                <div class="card-body">
                                    <h4 class="header-title mb-3">Service & Category Performance</h4>
                                    <div class="table-responsive">
                                        <table class="table table-hover table-centered mb-0">
                                            <thead class="table-light">
                                            <tr>
                                                <th>Category / Service</th>
                                                <th>Total Volume</th>
                                                <th>Fee Charges Earned</th>
                                                <th>Requests</th>
                                            </tr>
                                            </thead>
                                            <tbody>
                                            @forelse($categoryBreakdown as $cat)
                                                <tr>
                                                    <td class="fw-semibold text-capitalize">{{ str_replace('_', ' ', $cat->category_name) }}</td>
                                                    <td>₦{{ number_format($cat->volume, 2) }}</td>
                                                    <td class="text-success fw-semibold">₦{{ number_format($cat->charges_earned, 2) }}</td>
                                                    <td>{{ number_format($cat->count) }}</td>
                                                </tr>
                                            @empty
                                                <tr>
                                                    <td colspan="4" class="text-center text-muted py-3">No logs available for this period.</td>
                                                </tr>
                                            @endforelse
                                            </tbody>
                                        </table>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                </div>
            </div>

            <footer class="footer">
                <div class="container-fluid">
                    <div class="row">
                        <div class="col-md-6">
                            <script>document.write(new Date().getFullYear())</script> © Fincura
                        </div>
                    </div>
                </div>
            </footer>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <script>
        document.addEventListener('DOMContentLoaded', function() {
            const trendData = @json($trends);
            const providerData = @json($providerBreakdown);

            // 1. Dual Axis Line Chart: Volume & Revenue
            const trendCtx = document.getElementById('transactionTrendChart').getContext('2d');
            new Chart(trendCtx, {
                type: 'line',
                data: {
                    labels: trendData.map(item => item.date),
                    datasets: [
                        {
                            label: 'Volume (₦)',
                            data: trendData.map(item => item.total_volume),
                            borderColor: '#10b981',
                            backgroundColor: 'rgba(16, 185, 129, 0.08)',
                            fill: true,
                            tension: 0.3,
                            yAxisID: 'y'
                        },
                        {
                            label: 'Fee Revenue (₦)',
                            data: trendData.map(item => item.total_revenue),
                            borderColor: '#6366f1',
                            borderDash: [4, 4],
                            fill: false,
                            tension: 0.3,
                            yAxisID: 'y1'
                        }
                    ]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    interaction: { mode: 'index', intersect: false },
                    scales: {
                        y: {
                            type: 'linear',
                            display: true,
                            position: 'left',
                            title: { display: true, text: 'Volume (₦)' }
                        },
                        y1: {
                            type: 'linear',
                            display: true,
                            position: 'right',
                            grid: { drawOnChartArea: false },
                            title: { display: true, text: 'Charges Revenue (₦)' }
                        }
                    }
                }
            });

            // 2. Provider Distribution Doughnut Chart
            const providerCtx = document.getElementById('providerBreakdownChart').getContext('2d');
            new Chart(providerCtx, {
                type: 'doughnut',
                data: {
                    labels: providerData.map(item => item.provider_name.toUpperCase()),
                    datasets: [{
                        data: providerData.map(item => item.total_amount),
                        backgroundColor: ['#3b82f6', '#10b981', '#f59e0b', '#ef4444', '#8b5cf6', '#ec4899', '#64748b']
                    }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: {
                        legend: { position: 'bottom' }
                    }
                }
            });
        });
    </script>
@endsection
