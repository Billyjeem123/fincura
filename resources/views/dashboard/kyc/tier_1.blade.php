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
                                <h1 class="page-title text-dark">KYC Management (Tier 1)</h1>
                            </div>
                        </div>
                    </div>

                    <div class="row mb-3 bg-white">
                        <div class="table-responsive p-3">
                            <table id="tier1-kyc-datatable" class="table table-hover dt-responsive nowrap w-100 table-centered mb-0">
                                <thead class="table-light">
                                <tr>
                                    <th>#</th>
                                    <th>Name</th>
                                    <th>KYC Tier</th>
                                    <th>BVN Status</th>
                                    <th>Action</th>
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

    <!-- SINGLE REUSABLE DYNAMIC MODAL -->
    <div class="modal fade" id="kycDetailModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-xl">
            <div class="modal-content shadow-lg" id="kycModalContainer">
                <div class="p-5 text-center">
                    <div class="spinner-border text-primary" role="status">
                        <span class="visually-hidden">Loading KYC Details...</span>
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
            // 1. Initialize Server-Side DataTables
            var table = $('#tier1-kyc-datatable').DataTable({
                processing: true,
                serverSide: true,
                ajax: '{{ route("admin.kyc.tier1.data") }}',
                columns: [
                    { data: 'DT_RowIndex', name: 'id', orderable: false, searchable: false },
                    { data: 'name', name: 'first_name' },
                    { data: 'account_level', name: 'account_level' },
                    { data: 'bvn_status', name: 'kyc.bv_is_available', orderable: false },
                    { data: 'action', name: 'action', orderable: false, searchable: false }
                ]
            });

            // 2. Dynamic Modal AJAX Handler
            $(document).on('click', '.view-kyc-btn', function() {
                var userId = $(this).data('id');
                var modal = $('#kycDetailModal');
                var container = $('#kycModalContainer');

                // Show spinner placeholder before fetching data
                container.html(`
                    <div class="p-5 text-center">
                        <div class="spinner-border text-primary" role="status">
                            <span class="visually-hidden">Loading...</span>
                        </div>
                    </div>
                `);

                modal.modal('show');

                // Fetch rendered modal content via AJAX
                var url = '{{ route("admin.kyc.user.details", ":id") }}'.replace(':id', userId);
                $.get(url, function(html) {
                    container.html(html);
                }).fail(function() {
                    container.html(`
                        <div class="modal-header bg-danger text-white">
                            <h5 class="modal-title">Error</h5>
                            <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
                        </div>
                        <div class="modal-body text-center py-4">
                            <p class="text-danger mb-0">Failed to load user KYC record. Please try again.</p>
                        </div>
                    `);
                });
            });
        });
    </script>
@endpush
