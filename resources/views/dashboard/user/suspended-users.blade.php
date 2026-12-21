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
                                <h1 class="page-title text-dark">Suspended Users</h1>
                            </div>
                        </div>
                    </div>

                    <!-- Summary Card -->
                    <div class="row mb-4">
                        <div class="col-md-4">
                            <div class="card stats-card border-left-danger">
                                <div class="card-body">
                                    <div class="text-xs font-weight-bold text-danger text-uppercase mb-1">Total Suspended Users</div>
                                    <div class="h5 mb-0 font-weight-bold text-gray-800">{{ $count ?? 0 }}</div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Suspended Users Table -->
                    <div class="row mb-3 bg-white">
                        <div class="table-responsive">
                            <table id="sms-datatable" class="table table-hover dt-responsive nowrap w-100 table-centered mb-0">
                                <thead class="table-light">
                                <tr>
                                    <th class="fw-bold text-dark border-0 py-3">User ID</th>
                                    <th class="fw-bold text-dark border-0 py-3">Name</th>
                                    <th class="fw-bold text-dark border-0 py-3">Email</th>
                                    <th class="fw-bold text-dark border-0 py-3">Phone</th>
                                    <th class="fw-bold text-dark border-0 py-3">Status</th>
                                    <th class="fw-bold text-dark border-0 py-3">Registered</th>
                                    <th class="fw-bold text-dark border-0 py-3 text-end">Actions</th>
                                </tr>
                                </thead>
                                <tbody>
                                <!-- DataTables will populate this via AJAX -->
                                </tbody>
                            </table>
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
        <script src="https://cdn.datatables.net/1.13.6/js/jquery.dataTables.min.js"></script>
        <script src="https://cdn.datatables.net/1.13.6/js/dataTables.bootstrap5.min.js"></script>

        <script>
            $(document).ready(function() {
                console.log('DOM Ready');
                console.log('DataTable element exists:', $('#sms-datatable').length);
                console.log('Ajax URL:', '{{ route("users.data") }}');

                var table = $('#sms-datatable').DataTable({
                    processing: true,
                    serverSide: true,
                    ajax: {
                        url: '{{ route("inactive.users.data") }}',
                        type: 'GET',
                        error: function(xhr, error, code) {
                            console.error('AJAX Error:', error);
                            console.error('Status Code:', xhr.status);
                            console.error('Response:', xhr.responseText);
                            alert('AJAX Error: ' + error + '\nStatus: ' + xhr.status);
                        },
                        beforeSend: function() {
                            console.log('AJAX Request Started');
                        },
                        complete: function(response) {
                            console.log('AJAX Request Complete');
                            console.log('Response:', response);
                        }
                    },
                    columns: [
                        {
                            data: 'user_id',
                            name: 'id',
                            render: function(data, type, row) {
                                console.log('Rendering user_id:', data);
                                return '<span class="fw-bold text-primary font-monospace">' + data + '</span>';
                            }
                        },
                        {
                            data: 'name',
                            name: 'name',
                            render: function(data, type, row) {
                                return `
                        <div class="d-flex align-items-center">
                            <div class="bg-primary bg-opacity-10 rounded-circle d-flex align-items-center justify-content-center me-3" style="width: 40px; height: 40px;">
                                <i class="fas fa-user text-primary"></i>
                            </div>
                            <div>
                                <span class="fw-bold text-dark">${data.full_name}</span>
                                <br>
                                <small class="text-muted">ID: ${data.id}</small>
                            </div>
                        </div>
                    `;
                            }
                        },
                        {
                            data: 'email',
                            name: 'email',
                            render: function(data, type, row) {
                                return `
                        <span class="text-dark">${data}</span>
                        <br>
                        <small class="text-muted">
                            <i class="fas fa-envelope me-1"></i>
                            Email verified
                        </small>
                    `;
                            }
                        },
                        {
                            data: 'phone',
                            name: 'phone',
                            render: function(data, type, row) {
                                if (!data) {
                                    return '<span class="fw-medium text-dark font-monospace">N/A</span>';
                                }
                                return `
                        <span class="fw-medium text-dark font-monospace">${data}</span>
                        <br>
                        <small class="text-muted">
                            <i class="fas fa-phone me-1"></i>
                            Mobile
                        </small>
                    `;
                            }
                        },
                        {
                            data: 'status',
                            name: 'status',
                            render: function(data, type, row) {
                                if (data === 'banned') {
                                    return `
                            <span class="badge bg-danger px-3 py-2 fw-bold">
                                <i class="fas fa-ban me-1"></i>
                                Banned
                            </span>
                        `;
                                } else if (data === 'restricted') {
                                    return `
                            <span class="badge bg-warning text-dark px-3 py-2 fw-bold">
                                <i class="fas fa-exclamation-triangle me-1"></i>
                                Restricted
                            </span>
                        `;
                                }
                                return `
                        <span class="badge bg-success px-3 py-2 fw-bold">
                            <i class="fas fa-check-circle me-1"></i>
                            Active
                        </span>
                    `;
                            }
                        },
                        {
                            data: 'registered',
                            name: 'created_at',
                            render: function(data, type, row) {
                                return `
                        <span class="fw-bold text-dark">${data.formatted}</span>
                        <br>
                        <small class="text-muted">${data.human}</small>
                    `;
                            }
                        },
                        {
                            data: 'actions',
                            name: 'actions',
                            orderable: false,
                            searchable: false,
                            render: function(data, type, row) {
                                return `
                        <div class="btn-group" role="group">
                            <a href="${data}" class="btn btn-primary btn-sm fw-bold px-3">
                                <i class="fas fa-eye me-1"></i>
                                View Details
                            </a>
                        </div>
                    `;
                            }
                        }
                    ],
                    order: [[5, 'desc']],
                    pageLength: 25,
                    lengthMenu: [[10, 25, 50, 100], [10, 25, 50, 100]],
                    language: {
                        processing: '<i class="fas fa-spinner fa-spin fa-2x"></i>',
                        emptyTable: `
                <div class="text-muted py-5">
                    <i class="fas fa-users fa-3x mb-3 text-muted opacity-50"></i>
                    <h5 class="fw-bold text-muted">No Users Found</h5>
                    <p class="mb-0">There are no users registered yet.</p>
                </div>
            `
                    },
                    deferRender: true,
                    scrollCollapse: true
                });

                console.log('DataTable initialized:', table);
            });
        </script>
    @endpush

@endsection
