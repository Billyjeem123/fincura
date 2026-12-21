@extends('dashboard.layout.sms')

@section('content')
    <div class="wrapper">
        <div class="content-page sms-page">
            <div class="content">
                <div class="container-fluid">

                    <!-- Page Header -->
                    <div class="row mb-2">
                        <div class="col-md-6">
                            <div class="page-title-box">
                                <h1 class="page-title text-dark">Restricted & Banned Users</h1>
                            </div>
                        </div>
                    </div>

                    <!-- Datatable Table Card -->
                    <div class="row mb-3 bg-white shadow-sm rounded">
                        <div class="table-responsive p-3">
                            <table id="restricted-users-datatable" class="table table-hover dt-responsive nowrap w-100 table-centered mb-0">
                                <thead class="table-light">
                                <tr>
                                    <th>#</th>
                                    <th>Customer Details</th>
                                    <th>Wallet Balance</th>
                                    <th>Status</th>
                                    <th>Restricted Date</th>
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
    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <script>
        $(document).ready(function() {
            var table = $('#restricted-users-datatable').DataTable({
                processing: true,
                serverSide: true,
                ajax: '{{ route("admin.restricted-users.data") }}',
                columns: [
                    { data: 'DT_RowIndex', name: 'id', orderable: false, searchable: false },
                    { data: 'user_info', name: 'email' },
                    { data: 'balance', name: 'restricted_wallet.amount' },
                    { data: 'status_badge', name: 'is_ban' },
                    { data: 'date', name: 'created_at' },
                    { data: 'action', name: 'action', orderable: false, searchable: false }
                ]
            });

            // 1-Click Migration Trigger
            $(document).on('click', '.migrate-user-btn', function() {
                var userId = $(this).data('id');
                Swal.fire({
                    title: 'Migrate User?',
                    text: "This will move the user, their wallet balance, and transaction logs back to active live tables!",
                    icon: 'warning',
                    showCancelButton: true,
                    confirmButtonColor: '#28a745',
                    cancelButtonColor: '#d33',
                    confirmButtonText: 'Yes, Migrate!'
                }).then((result) => {
                    if (result.isConfirmed) {
                        var url = '{{ route("admin.restricted-users.migrate", ":id") }}'.replace(':id', userId);
                        $.ajax({
                            url: url,
                            type: 'POST',
                            data: {
                                _token: '{{ csrf_token() }}'
                            },
                            success: function(response) {
                                Swal.fire('Migrated!', response.message, 'success');
                                table.ajax.reload();
                            },
                            error: function(xhr) {
                                Swal.fire('Error!', xhr.responseJSON.message || 'Something went wrong.', 'error');
                            }
                        });
                    }
                });
            });
        });
    </script>
@endpush
