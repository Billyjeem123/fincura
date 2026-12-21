@extends('dashboard.layout.sms')

@section('content')
    <div class="wrapper">
        <div class="content-page">
            <div class="content">
                <div class="container-fluid">

                    <div class="row mb-4">
                        <div class="col-12">
                            <h2 class="text-dark mb-0">Virtual Card Management</h2>
                            <p class="text-muted">Review and manage virtual card deletion requests</p>
                        </div>
                    </div>

                    <div class="row mt-4">
                        <div class="col-12">
                            <div class="card border-0 shadow-sm">
                                <div class="card-body">

                                    <div class="d-flex justify-content-between align-items-center mb-3">
                                        <h5 class="mb-0">Virtual Card Deletion Requests</h5>
                                        <span class="badge bg-danger">{{ $cards->where('status', 'pending')->count() }} Pending</span>
                                    </div>

                                    <table id="sms-datatable" class="table table-hover dt-responsive nowrap w-100 table-centered mb-0">
                                        <thead class="table-light">
                                        <tr>
                                            <th>User Name</th>
                                            <th>Status</th>
                                            <th>Virtual Card ID</th>
                                            <th>Request Date</th>
                                            <th class="text-end">Action</th>
                                        </tr>
                                        </thead>
                                        <tbody>
                                        @foreach($cards as $card)
                                            @foreach($card->virtual_cards as $vcard)
                                                <tr>
                                                    <td class="fw-medium">{{ $card->user->first_name }} {{ $card->user->last_name }}</td>
                                                    <td class="text-muted">{{ $card->status ?? 'N/A' }}</td>
                                                    <td><code>{{ $vcard->card_id }}</code></td>
                                                    <td>{{ \Carbon\Carbon::parse($card->requested_at)->format('M d, Y · H:i') }}</td>
                                                    <td class="text-end">
                                                        <button class="btn btn-sm btn-outline-primary me-1"
                                                                data-bs-toggle="modal"
                                                                data-bs-target="#viewCardModal"
                                                                data-card='@json($vcard)'
                                                                data-request='@json($card)'
                                                                data-user='@json($card->user)'>
                                                            View
                                                        </button>

                                                        <form action="{{ route('process.virtual.card', $card->id) }}" method="POST" style="display:inline;">
                                                            @csrf
                                                            @method('DELETE')
                                                            <button type="submit" class="btn btn-sm btn-outline-success">
                                                                Process
                                                            </button>
                                                        </form>

                                                    </td>
                                                </tr>
                                            @endforeach
                                        @endforeach
                                        </tbody>
                                    </table>

                                    <p class="text-muted small mt-3 mb-0">
                                        <i class="fa fa-info-circle me-1"></i>
                                        Deleting a virtual card is irreversible and requires admin approval.
                                    </p>

                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="modal fade" id="viewCardModal" tabindex="-1" aria-hidden="true">
                        <div class="modal-dialog modal-lg modal-dialog-centered">
                            <div class="modal-content border-0 shadow">
                                <div class="modal-header">
                                    <h5 class="modal-title">Virtual Card Details</h5>
                                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                                </div>
                                <div class="modal-body">
                                    <div class="row g-3">
                                        <div class="col-md-6">
                                            <label class="text-muted small">Card ID</label>
                                            <div class="fw-medium" id="modal-card-id"></div>
                                        </div>
                                        <div class="col-md-6">
                                            <label class="text-muted small">Provider</label>
                                            <div class="fw-medium" id="modal-card-provider"></div>
                                        </div>
                                        <div class="col-md-6">
                                            <label class="text-muted small">Card Holder Name</label>
                                            <div class="fw-medium" id="modal-card-holder"></div>
                                        </div>
                                        <div class="col-md-6">
                                            <label class="text-muted small">Card Type</label>
                                            <div class="fw-medium" id="modal-card-type"></div>
                                        </div>
                                        <div class="col-md-6">
                                            <label class="text-muted small">Reference</label>
                                            <div class="fw-medium" id="modal-card-reference"></div>
                                        </div>
                                        <div class="col-md-6">
                                            <label class="text-muted small">Status</label>
                                            <div><span class="badge" id="modal-card-status"></span></div>
                                        </div>
                                        <div class="col-12 mt-2">
                                            <label class="text-muted small">Deletion Reason</label>
                                            <p class="p-2 bg-light rounded" id="modal-card-reason"></p>
                                        </div>
                                    </div>
                                </div>

                            </div>
                        </div>
                    </div>

                </div>
            </div>
        </div>
    </div>

    @push('scripts')
        <script src="https://cdn.datatables.net/1.13.6/js/jquery.dataTables.min.js"></script>
        <script src="https://cdn.datatables.net/1.13.6/js/dataTables.bootstrap5.min.js"></script>

        <script>
            $(document).ready(function() {
                // Initialize DataTable
                if (!$.fn.DataTable.isDataTable('#sms-datatable')) {
                    $('#sms-datatable').DataTable({
                        pageLength: 10,
                        ordering: true,
                        responsive: true,
                        lengthChange: false
                    });
                }

                // Modal Population
                $('#viewCardModal').on('show.bs.modal', function(event) {
                    let button = $(event.relatedTarget);

                    // Automatically parses JSON from data attributes
                    let card = button.data('card');
                    let request = button.data('request');
                    let user = button.data('user');

                    // Set text values with fallbacks
                    $('#modal-card-id').text(card.card_id || 'N/A');
                    $('#modal-card-provider').text((card.brand || 'N/A').toUpperCase());
                    $('#modal-card-holder').text((user.first_name || '') + ' ' + (user.last_name || ''));
                    $('#modal-card-type').text((card.type || 'N/A').toUpperCase());
                    $('#modal-card-reference').text(card.reference || 'N/A');
                    $('#modal-card-reason').text(request.reason || 'No reason provided');

                    // Status Badge Logic
                    let status = request.status || 'pending';
                    $('#modal-card-status')
                        .text(status.toUpperCase())
                        .removeClass('bg-warning bg-success bg-danger')
                        .addClass(status === 'pending' ? 'bg-warning' : 'bg-success');

                    // Update the delete button inside the modal to use the Request ID
                    $('#modal-delete-btn').attr('onclick', `confirmDeletion('${request.id}')`);
                });
            });

            function confirmDeletion(requestId) {
                if (confirm('Are you sure you want to process this deletion request?')) {
                    // Logic for AJAX call
                    console.log('Deleting request ID:', requestId);

                    $.ajax({
                        url: `/dashboard/card/virtual-card-deletion-request/${requestId}`,
                        type: 'DELETE',
                        data: {
                            _token: '{{ csrf_token() }}'
                        },
                        success: function(response) {
                            alert('Request deleted successfully');
                            location.reload();
                        },
                        error: function(xhr) {
                            alert('Error: ' + xhr.responseText);
                        }
                    });
                }
            }
        </script>
    @endpush
@endsection
