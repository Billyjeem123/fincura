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
                                <h1 class="page-title text-dark">KYC Management (Tier 3)</h1>
                            </div>
                        </div>
                    </div>

                    <!-- KYC Table -->
                    <div class="row mb-3 bg-white">
                        <div class="table-responsive p-3">
                            <table id="tier3-kyc-datatable" class="table table-hover dt-responsive nowrap w-100 table-centered mb-0">
                                <thead class="table-light">
                                <tr>
                                    <th>#</th>
                                    <th>Name</th>
                                    <th>Tier</th>
                                    <th>Verification Type</th>
                                    <th>Status</th>
                                    <th>Submitted</th>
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

    <!-- REUSABLE DYNAMIC MODAL -->
    <div class="modal fade" id="kycDetailModal" tabindex="-1" aria-hidden="true">
        <div class="modal-dialog modal-xl">
            <div class="modal-content shadow-lg" id="kycModalContainer"></div>
        </div>
    </div>
@endsection

@push('scripts')
    <script src="https://cdn.datatables.net/1.13.6/js/jquery.dataTables.min.js"></script>
    <script src="https://cdn.datatables.net/1.13.6/js/dataTables.bootstrap5.min.js"></script>
    <script>
        $(document).ready(function() {
            var table = $('#tier3-kyc-datatable').DataTable({
                processing: true,
                serverSide: true,
                ajax: '{{ route("admin.kyc.tier3.data") }}',
                columns: [
                    { data: 'DT_RowIndex', name: 'id', orderable: false, searchable: false },
                    { data: 'name', name: 'first_name' },
                    { data: 'tier', name: 'kyc.tier' },
                    { data: 'verification_type', name: 'kyc.document_type' },
                    { data: 'status', name: 'kyc.status' },
                    { data: 'submitted_at', name: 'kyc.created_at' },
                    { data: 'action', name: 'action', orderable: false, searchable: false }
                ]
            });

            $(document).on('click', '.view-kyc-btn', function() {
                var userId = $(this).data('id');
                var modal = $('#kycDetailModal');
                var container = $('#kycModalContainer');

                container.html(`
                    <div class="p-5 text-center">
                        <div class="spinner-border text-primary" role="status">
                            <span class="visually-hidden">Loading Tier 3 Details...</span>
                        </div>
                    </div>
                `);

                modal.modal('show');

                var url = '{{ route("admin.kyc.user.details", ":id") }}'.replace(':id', userId) + '?tier=3';
                $.get(url, function(html) {
                    container.html(html);
                });
            });
        });
    </script>
@endpush
