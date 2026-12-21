@extends('dashboard.layout.sms')

@section('content')
    <div class="wrapper">
        <div class="content-page sms-page">
            <div class="content">
                <div class="container-fluid">

                    <!-- Page Header & Back Button -->
                    <div class="row mb-3">
                        <div class="col-md-6">
                            <div class="page-title-box">
                                <h1 class="page-title text-dark">Restricted User Profile & Logs</h1>
                            </div>
                        </div>
                        <div class="col-md-6 text-end">
                            <a href="{{ route('admin.restricted-users.index') }}" class="btn btn-secondary btn-sm mt-2">
                                <i class="uil-arrow-left"></i> Back to Restricted Users
                            </a>
                        </div>
                    </div>

                    <!-- Top Card: User Details & Wallet Balance -->
                    <div class="row mb-4">
                        <div class="col-xl-4 col-lg-5">
                            <div class="card text-center shadow-sm">
                                <div class="card-body">
                                    <h4 class="mb-1 text-dark">{{ $user->first_name }} {{ $user->last_name }}</h4>
                                    <p class="text-muted font-13">{{ $user->email }} | {{ $user->phone ?? 'N/A' }}</p>

                                    <div class="text-start mt-3">
                                        <p class="text-muted mb-2 font-13"><strong>Username:</strong> <span class="float-end">{{ $user->username ?? 'N/A' }}</span></p>
                                        <p class="text-muted mb-2 font-13"><strong>Account Status:</strong>
                                            <span class="float-end badge {{ $user->is_ban ? 'bg-danger' : 'bg-warning' }}">
                                                {{ $user->is_ban ? 'BANNED' : 'RESTRICTED' }}
                                            </span>
                                        </p>
                                        <p class="text-muted mb-2 font-13"><strong>Restricted Date:</strong> <span class="float-end">{{ $user->created_at->format('d M Y, H:i') }}</span></p>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="col-xl-8 col-lg-7">
                            <div class="card shadow-sm border-start border-danger border-4">
                                <div class="card-body">
                                    <h5 class="header-title text-uppercase font-14 text-muted mb-3">Frozen Wallet Balance</h5>
                                    <div class="widget-flat">
                                        <h3 class="text-danger mb-2">₦{{ number_format($user->restricted_wallet->amount ?? 0.00, 2) }}</h3>
                                        <p class="text-muted mb-0">This balance is securely isolated and frozen until the account is reviewed or migrated.</p>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Bottom Section: Paginated Restricted Transactions DataTables -->
                    <div class="row mb-3">
                        <div class="col-12">
                            <div class="card shadow-sm">
                                <div class="card-header bg-light">
                                    <h4 class="header-title text-dark mb-0">Restricted Transaction Logs</h4>
                                </div>
                                <div class="card-body">
                                    <div class="table-responsive">
                                        <table id="restricted-tx-datatable" class="table table-hover dt-responsive nowrap w-100 table-centered mb-0">
                                            <thead class="table-light">
                                            <tr>
                                                <th>#</th>
                                                <th>Reference</th>
                                                <th>Type</th>
                                                <th>Amount</th>
                                                <th>Description</th>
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
    </div>
@endsection

@push('scripts')
    <script src="https://cdn.datatables.net/1.13.6/js/jquery.dataTables.min.js"></script>
    <script src="https://cdn.datatables.net/1.13.6/js/dataTables.bootstrap5.min.js"></script>
    <script>
        $(document).ready(function() {
            $('#restricted-tx-datatable').DataTable({
                processing: true,
                serverSide: true,
                ajax: '{{ route("admin.restricted-users.transactions.data", $user->id) }}',
                columns: [
                    { data: 'DT_RowIndex', name: 'id', orderable: false, searchable: false },
                    { data: 'transaction_reference', name: 'transaction_reference' },
                    { data: 'type', name: 'type' },
                    { data: 'amount_formatted', name: 'amount' },
                    { data: 'description', name: 'description' },
                    { data: 'status_badge', name: 'status' },
                    { data: 'date', name: 'created_at' }
                ]
            });
        });
    </script>
@endpush
