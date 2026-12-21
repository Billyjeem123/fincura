@extends('dashboard.layout.sms')

@section('content')

    <div class="wrapper">
        <div class="content-page sms-page">
            <div class="content">
                <div class="container-fluid">

                    <!-- Page Title -->
                    <div class="row mb-2">
                        <div class="col-md-6">
                            <div class="page-title-box">
                                <h1 class="page-title text-dark">Admin Activity Logs</h1>
                                <p class="text-muted">Monitor and track  activities across the platform</p>
                            </div>
                        </div>

                    </div>

                    <div class="row mb-3">
                        <div class="col-12">
                            <div class="card">
                                <div class="card-header d-flex justify-content-between align-items-center">
                                    <h5 class="card-title mb-0">Recent Activity Logs</h5>
                                    <div class="d-flex align-items-center">
                                        <span class="text-muted me-2">Show:</span>
                                        <select class="form-select form-select-sm me-2" style="width: auto;">
                                            <option>25</option>
                                            <option>50</option>
                                            <option>100</option>
                                        </select>
                                        <span class="text-muted">entries</span>
                                    </div>
                                </div>
                                <div class="card-body p-0">
                                    <div class="table-responsive">
                                        <table id="sms-datatable" class="table table-hover dt-responsive nowrap w-100 table-centered mb-0">
                                            <thead class="table-light">
                                            <tr>
                                                <th>User ID</th>
                                                <th>Activity</th>
                                                <th>Description</th>
                                                <th>IP Address</th>
                                                <th>User Agent</th>
                                                <th>Date</th>
                                            </tr>
                                            </thead>
                                            <tbody>
                                            @forelse ($metrics as $log)
                                                <tr>
                                                    <td>{{ $log->user_id }}</td>

                                                    <td>
            <span class="badge bg-info">
                {{ $log->activity }}
            </span>
                                                    </td>

                                                    <td>{{ $log->description }}</td>

                                                    <td>{{ $log->ip_address ?? 'N/A' }}</td>

                                                    <td class="text-truncate" style="max-width: 200px;">
                                                        {{ $log->user_agent }}
                                                    </td>

                                                    <td>
                                                        {{ \Carbon\Carbon::parse($log->created_at)->format('M d, Y H:i') }}
                                                    </td>
                                                </tr>
                                            @empty
                                                <tr>
                                                    <td colspan="6" class="text-center text-muted">
                                                        No activity logs found
                                                    </td>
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


        </div>






@endsection
