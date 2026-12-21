@extends('dashboard.layout.sms')

@section('content')
    <div class="wrapper">
        <div class="content-page sms-page">
            <div class="content">
                <div class="container-fluid">

                    <div class="row mb-3">
                        <div class="col-md-8">
                            <h1 class="page-title text-dark">Deleted Users</h1>
                            <p class="text-muted mb-0">Soft-deleted accounts are logged out, blocked from signing in, and preserve all financial &amp; audit history.</p>
                        </div>
                    </div>

                    @if(session('success'))
                        <div class="alert alert-success alert-dismissible fade show">{{ session('success') }}</div>
                    @endif
                    @if(session('error'))
                        <div class="alert alert-danger alert-dismissible fade show">{{ session('error') }}</div>
                    @endif

                    <!-- Summary KPI Card -->
                    <div class="row mb-3">
                        <div class="col-md-4">
                            <div class="card border-start border-4 border-danger shadow-sm">
                                <div class="card-body">
                                    <small class="text-muted text-uppercase fw-semibold">Total Soft-Deleted Users</small>
                                    <h3 class="mt-1 mb-0 fw-bold text-danger">{{ number_format($deletedCount ?? 0) }}</h3>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Deleted Users Table -->
                    <div class="row mb-3 bg-white shadow-sm rounded">
                        <div class="table-responsive p-3">
                            <table id="deleted-users-datatable" class="table table-hover dt-responsive nowrap w-100 table-centered mb-0">
                                <thead class="table-light">
                                <tr>
                                    <th>#</th>
                                    <th>User</th>
                                    <th>Contact</th>
                                    <th>Wallet Balance</th>
                                    <th>Deleted At</th>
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
@endsection

@push('scripts')
    <script src="https://cdn.datatables.net/1.13.6/js/jquery.dataTables.min.js"></script>
    <script src="https://cdn.datatables.net/1.13.6/js/dataTables.bootstrap5.min.js"></script>
    <script>
        $(document).ready(function () {
            $.fn.dataTable.ext.errMode = 'none';

            $('#deleted-users-datatable').DataTable({
                processing: true,
                serverSide: true,
                order: [[4, 'desc']],
                ajax: '{{ route("admin.users.deleted.data") }}',
                columns: [
                    { data: 'DT_RowIndex', name: 'id', orderable: false, searchable: false },
                    { data: 'name', name: 'first_name' },
                    { data: 'contact', name: 'email' },
                    { data: 'wallet_balance', name: 'wallet_balance', orderable: false, searchable: false },
                    { data: 'deleted_at_formatted', name: 'deleted_at' },
                    { data: 'action', name: 'action', orderable: false, searchable: false }
                ]
            });
        });
    </script>
@endpush
