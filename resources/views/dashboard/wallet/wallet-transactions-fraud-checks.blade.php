@extends('dashboard.layout.sms')

@section('content')

    <div class="wrapper">
        <div class="content-page sms-page">
            <div class="content">
                <div class="container-fluid">


                    <!-- Fraud Check Summary -->
                    <div class="row mb-4">
                        <div class="col-12 mb-3">
                            <h4 class="h4 text-dark">
                                Fraud Check Summary
                                <span class="text-muted">({{ $date_scope }})</span>
                            </h4>
                            <p class="text-muted">An overview of fraud analysis activities performed {{ strtolower($date_scope) }}.</p>
                        </div>

                        <!-- Total Checks -->
                        <div class="col-sm-6 col-md-4 mb-3">
                            <div class="card border-start border-4 border-danger shadow-sm h-100">
                                <div class="card-body">
                                    <div class="d-flex justify-content-between align-items-center">
                                        <div>
                                            <h6 class="text-danger text-uppercase fw-bold">Total Checks Run</h6>
                                            <h3 class="text-dark">{{ number_format($total_checks) }}</h3>
                                            <p class="text-muted mb-0">Fraud checks performed</p>
                                        </div>
                                        <div>
                                            <i class="uil-shield-exclamation text-danger fs-1"></i>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Action Stats -->
                        @foreach($action_stats as $action => $count)
                            @php
                                $isNone = $action === 'none';
                                $title = $isNone ? 'Legit Transactions' : ucwords(str_replace('_', ' ', $action));
                                $description = $isNone
                                    ? 'Transactions that passed fraud check cleanly'
                                    : 'Times this action was flagged and triggered';
                                $color = $isNone ? 'success' : 'warning';
                            @endphp

                            <div class="col-sm-6 col-md-4 mb-3">
                                <div class="card border-start border-4 border-{{ $color }} shadow-sm h-100">
                                    <div class="card-body">
                                        <div class="d-flex justify-content-between align-items-center">
                                            <div>
                                                <h6 class="text-{{ $color }} text-uppercase fw-bold">{{ $title }}</h6>
                                                <h3 class="text-dark">{{ number_format($count) }}</h3>
                                                <p class="text-muted mb-0">{{ $description }}</p>
                                            </div>
                                            <div>
                                                <i class="uil-search text-{{ $color }} fs-1"></i>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        @endforeach
                    </div>


                    <!-- Enhanced Fraud Checks Table -->
                    <div class="row mb-4">
                        <div class="col-12">
                            <div class="card shadow-sm">
                                <div class="card-header bg-light d-flex justify-content-between align-items-center">
                                    <h5 class="text-dark mb-0">User Fraud Checks</h5>
                                </div>
                                <div class="card-body p-0">
                                    <div class="">
                                        <table id="sms-datatable" class="table table-hover dt-responsive nowrap w-100 table-centered mb-0">
                                            <thead class="table-light">
                                            <tr>
                                                <th class="fw-bold text-dark border-0 py-3">#</th>
                                                <th class="fw-bold text-dark border-0 py-3">User</th>
                                                <th class="fw-bold text-dark border-0 py-3">Status</th>
                                                <th class="fw-bold text-dark border-0 py-3">Score</th>
                                                <th class="fw-bold text-dark border-0 py-3">Action</th>
                                                <th class="fw-bold text-dark border-0 py-3 text-end">Actions</th>
                                            </tr>
                                            </thead>
                                            <tbody>

                                            </tbody>
                                        </table>

                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>




                </div>
            </div>

            <!-- Fraud Detail Modal -->
            <div class="modal fade" id="fraudDetailModal" tabindex="-1" role="dialog" aria-labelledby="fraudDetailModalLabel" aria-hidden="true">
                <div class="modal-dialog modal-lg">
                    <div class="modal-content">
                        <div class="modal-header">
                            <h4 class="modal-title text-dark">Fraud Check Details</h4>
                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-hidden="true"></button>
                        </div>
                        <div class="modal-body">
                            <div class="row">
                                <div class="col-md-6">
                                    <p><strong>User:</strong> <span id="fc-user"></span></p>
                                    <p><strong>Email:</strong> <span id="fc-email"></span></p>
                                    <p><strong>Status:</strong> <span id="fc-status"></span></p>
                                    <p><strong>Action Taken:</strong> <span id="fc-action"></span></p>
                                </div>
                                <div class="col-md-6">
                                    <p><strong>Score:</strong> <span id="fc-score"></span></p>
                                    <p><strong>Message:</strong> <span id="fc-message"></span></p>
                                </div>
                            </div>
                            <div class="row mt-3">
                                <div class="col-12">
                                    <h6>Risk Factors:</h6>
                                    <pre id="fc-factors" class="bg-light p-3 rounded"></pre>
                                    <h6>Check Details:</h6>
                                    <pre id="fc-details" class="bg-light p-3 rounded"></pre>
                                    <h6>Context:</h6>
                                    <pre id="fc-context" class="bg-light p-3 rounded"></pre>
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
        .log-viewer-container {
            background: #1a1a1a;
            border-radius: 8px;
            padding: 20px;
            max-height: 500px;
            overflow-y: auto;
        }
        .log-content {
            color: #00ff00;
            font-family: 'Courier New', monospace;
            font-size: 12px;
            line-height: 1.4;
            white-space: pre-wrap;
            word-wrap: break-word;
            margin: 0;
            background: transparent;
            border: none;
        }
        .log-content .error {
            color: #ff4444;
        }
        .log-content .warning {
            color: #ffaa00;
        }
        .log-content .info {
            color: #44aaff;
        }
        .log-content .success {
            color: #44ff44;
        }
    </style>






    @push('scripts')
        <!-- DataTables JS -->
        <script src="https://cdn.datatables.net/1.13.6/js/jquery.dataTables.min.js"></script>
        <script src="https://cdn.datatables.net/1.13.6/js/dataTables.bootstrap5.min.js"></script>


        <script>

            $(document).on('click', '.view-check', function () {

                $('#fc-user').text($(this).data('user'));
                $('#fc-email').text($(this).data('email'));
                $('#fc-status').text($(this).data('status'));
                $('#fc-action').text($(this).data('action'));
                $('#fc-score').text($(this).data('score'));
                $('#fc-message').text($(this).data('message'));

                $('#fc-factors').text(JSON.stringify($(this).data('factors') || {}, null, 4));
                $('#fc-details').text(JSON.stringify($(this).data('details') || {}, null, 4));
                $('#fc-context').text(JSON.stringify($(this).data('context') || {}, null, 4));

            });

        </script>

        <script>

        $(document).ready(function() {

            var table = $('#sms-datatable').DataTable({

                processing: true,
                serverSide: true,

                ajax: {
                    url: '{{ route("fraud.checks.data") }}',
                    type: 'GET'
                },

                columns: [

                    {
                        data: 'fraud_id',
                        name: 'id',
                        render: function(data){
                            return `<span class="fw-bold text-dark">${data}</span>`;
                        }
                    },

                    {
                        data: 'user',
                        name: 'user',
                        render: function(data){

                            return `
                    <div class="d-flex align-items-center">

                        <img src="https://ui-avatars.com/api/?name=${encodeURIComponent(data.name)}"
                             class="rounded-circle me-2"
                             width="36"
                             height="36">

                        <div>
                            <span class="fw-bold">${data.name}</span><br>
                            <small class="text-muted">${data.email}</small>
                        </div>

                    </div>
                    `;
                        }
                    },

                    {
                        data: 'status_badge',
                        name: 'status',
                        render: function(data){

                            if(data === 'passed'){
                                return `<span class="badge bg-success px-3 py-2">Passed</span>`;
                            }

                            if(data === 'failed'){
                                return `<span class="badge bg-danger px-3 py-2">Failed</span>`;
                            }

                            return `<span class="badge bg-warning px-3 py-2">Pending</span>`;
                        }
                    },

                    {
                        data: 'risk_score',
                        name: 'risk_score',
                        render: function(data){
                            return `<span class="fw-bold">${data}</span>`;
                        }
                    },

                    {
                        data: 'action_text',
                        name: 'action_taken'
                    },

                    {
                        data: 'actions',
                        orderable: false,
                        searchable: false,

                        render: function(data){

                            return `
                    <button class="btn btn-sm btn-info view-check"

                        data-bs-toggle="modal"
                        data-bs-target="#fraudDetailModal"

                        data-id="${data.id}"
                        data-score="${data.score}"
                        data-status="${data.status}"
                        data-action="${data.action}"
                        data-factors='${JSON.stringify(data.factors)}'
                        data-details='${JSON.stringify(data.details)}'
                        data-context='${JSON.stringify(data.context)}'
                        data-message="${data.message}"
                        data-user="${data.user}"
                        data-email="${data.email}">

                        <i class="uil-eye"></i> View

                    </button>`;
                        }
                    }

                ],

                order: [[0,'desc']],
                pageLength: 25

            });

        });

    </script>
    @endpush
@endsection
