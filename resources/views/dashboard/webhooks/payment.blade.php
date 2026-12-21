@extends('dashboard.layout.sms')

@section('content')
    <div class="wrapper">
        <div class="content-page sms-page">
            <div class="content">
                <div class="container-fluid">

                    <!-- Header -->
                    <div class="row mb-3 align-items-center pt-3">
                        <div class="col-md-6">
                            <h1 class="page-title text-dark">{{ $page_title }}</h1>
                        </div>

                    </div>

                    <!-- Statistics / Filter Navigation Tabs -->
                    <div class="row mb-3">
                        <div class="col-12">
                            <ul class="nav nav-pills bg-white p-2 rounded shadow-sm border">
                                <li class="nav-item">
                                    <a class="nav-link {{ $active_tab === 'all' ? 'active bg-primary' : 'text-dark' }}"
                                       href="{{ route('payment.index', ['status' => 'all']) }}">
                                        <i class="uil-list-ul me-1"></i> All Events ({{ $stats['total'] }})
                                    </a>
                                </li>
                                <li class="nav-item">
                                    <a class="nav-link {{ $active_tab === 'processed' ? 'active bg-success text-white fw-bold' : 'text-dark' }}"
                                       href="{{ route('payment.index', ['status' => 'processed']) }}">
                                        <i class="uil-check-circle me-1"></i> Processed ({{ $stats['processed'] }})
                                    </a>
                                </li>
                                <li class="nav-item">
                                    <a class="nav-link {{ $active_tab === 'received' ? 'active bg-info text-white' : 'text-dark' }}"
                                       href="{{ route('payment.index', ['status' => 'received']) }}">
                                        <i class="uil-inbox me-1"></i> Received ({{ $stats['received'] }})
                                    </a>
                                </li>
                                <li class="nav-item">
                                    <a class="nav-link {{ $active_tab === 'needs_review' ? 'active bg-warning text-dark' : 'text-dark' }}"
                                       href="{{ route('payment.index', ['status' => 'needs_review']) }}">
                                        <i class="uil-exclamation-triangle me-1"></i> Needs Review ({{ $stats['needs_review'] }})
                                    </a>
                                </li>
                                <li class="nav-item">
                                    <a class="nav-link {{ $active_tab === 'failed' ? 'active bg-danger text-white' : 'text-dark' }}"
                                       href="{{ route('payment.index', ['status' => 'failed']) }}">
                                        <i class="uil-times-circle me-1"></i> Failed ({{ $stats['failed'] }})
                                    </a>
                                </li>
                                <li class="nav-item">
                                    <a class="nav-link {{ $active_tab === 'dead' ? 'active bg-dark text-white' : 'text-dark' }}"
                                       href="{{ route('payment.index', ['status' => 'dead']) }}">
                                        <i class="uil-skull me-1"></i> Dead ({{ $stats['dead'] }})
                                    </a>
                                </li>
                            </ul>
                        </div>
                    </div>

                    <!-- DataTable Card -->
                    <div class="card border-0 shadow-sm">
                        <div class="card-body">
                            <div class="table-responsive">
                                <table id="payment-webhooks-datatable" class="table table-hover dt-responsive nowrap w-100">
                                    <thead>
                                    <tr>
                                        <th>Provider</th>
                                        <th>Reference</th>
                                        <th>Event Type</th>
                                        <th>Status</th>
                                        <th>Attempts</th>
                                        <th>Last Error</th>
                                        <th>Received At</th>
                                        <th>Actions</th>
                                    </tr>
                                    </thead>
                                    <tbody></tbody>
                                </table>
                            </div>
                        </div>
                    </div>

                    <!-- Payload Inspection & Log Modal -->
                    <div class="modal fade" id="payloadInspectModal" tabindex="-1" aria-hidden="true">
                        <div class="modal-dialog modal-xl">
                            <div class="modal-content">
                                <div class="modal-header bg-light">
                                    <h4 class="modal-title text-dark" id="modal-title">Payment Webhook Inspector</h4>
                                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                                </div>
                                <div class="modal-body">
                                    <!-- Meta Header Details -->
                                    <div class="p-3 bg-light rounded border mb-3">
                                        <div class="row">
                                            <div class="col-md-4">
                                                <p class="mb-1"><strong>Provider:</strong> <span id="modal-provider" class="text-uppercase fw-bold">-</span></p>
                                                <p class="mb-1"><strong>Event Key:</strong> <span id="modal-event-key" class="font-monospace">-</span></p>
                                                <p class="mb-0"><strong>Reference:</strong> <span id="modal-ref" class="font-monospace text-primary">-</span></p>
                                            </div>
                                            <div class="col-md-4">
                                                <p class="mb-1"><strong>Status:</strong> <span id="modal-status" class="fw-bold">-</span></p>
                                                <p class="mb-1"><strong>Attempts:</strong> <span id="modal-attempts">-</span></p>
                                                <p class="mb-0"><strong>Request ID:</strong> <span id="modal-request-id" class="font-monospace">-</span></p>
                                            </div>
                                            <div class="col-md-4">
                                                <p class="mb-1"><strong>Created At:</strong> <span id="modal-created">-</span></p>
                                                <p class="mb-1"><strong>Last Attempt:</strong> <span id="modal-last-attempt">-</span></p>
                                                <p class="mb-0"><strong>Processed At:</strong> <span id="modal-processed">-</span></p>
                                            </div>
                                        </div>
                                    </div>

                                    <!-- Last Error Stack Trace Container -->
                                    <div id="modal-error-wrapper" class="mb-3 d-none">
                                        <h6 class="fw-bold text-danger"><i class="uil-bug me-1"></i> Last Execution Error</h6>
                                        <pre id="modal-error-content" class="p-3 bg-dark text-danger rounded font-monospace fs-12 mb-0" style="max-height: 150px; overflow-y: auto; white-space: pre-wrap;"></pre>
                                    </div>

                                    <!-- JSON Tree View -->
                                    <h6 class="fw-bold text-dark mb-2"><i class="uil-brackets-curly text-primary me-1"></i> Payload Data Tree (`payload`)</h6>
                                    <pre id="modal-json-tree" class="p-3 bg-dark text-success rounded font-monospace fs-13 mb-0" style="max-height: 400px; overflow-y: auto;"></pre>
                                </div>
                                <div class="modal-footer">
                                    <button type="button" class="btn btn-warning replay-trigger-btn me-auto" id="modal-replay-btn">
                                        <i class="uil-sync me-1"></i> Trigger Replay Event
                                    </button>
                                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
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
        $(document).ready(function () {
            const activeTab = "{{ $active_tab }}";
            const replayUrlTemplate = "{{ route('payment.replay', ':id') }}";

            var table = $('#payment-webhooks-datatable').DataTable({
                processing: true,
                serverSide: false,
                ajax: {
                    url: "{{ route('payment.data') }}",
                    data: { status: activeTab }
                },
                columns: [
                    { data: 'provider', name: 'provider' },
                    { data: 'reference', name: 'reference' },
                    { data: 'event_type', name: 'event_type' },
                    { data: 'status', name: 'status' },
                    { data: 'attempts', name: 'attempts' },
                    { data: 'error', name: 'error' },
                    { data: 'created_at', name: 'created_at' },
                    {
                        data: null,
                        orderable: false,
                        searchable: false,
                        render: function (data, type, row) {
                            const payload = JSON.stringify(row.raw_payload).replace(/'/g, "&apos;");
                            return `
                                <button type="button" class="btn btn-sm btn-outline-primary view-payload-btn" data-payload='${payload}'>
                                    <i class="uil-eye me-1"></i> Inspect
                                </button>`;
                        }
                    },
                ],
                pageLength: 25,
                scrollX: true,
                order: [[6, 'desc']]
            });

            // Inspect Payload Click Handler
            $('#payment-webhooks-datatable tbody').on('click', '.view-payload-btn', function() {
                const raw = $(this).data('payload');

                $('#modal-provider').html(raw.provider);
                $('#modal-event-key').text(raw.event_key);
                $('#modal-ref').text(raw.reference || 'N/A');
                $('#modal-status').html(raw.status.toUpperCase());
                $('#modal-attempts').text(raw.attempts);
                $('#modal-request-id').text(raw.request_id || 'N/A');
                $('#modal-created').text(raw.created_at || 'N/A');
                $('#modal-last-attempt').text(raw.last_attempt_at || 'N/A');
                $('#modal-processed').text(raw.processed_at || 'N/A');

                if (raw.last_error) {
                    $('#modal-error-content').text(raw.last_error);
                    $('#modal-error-wrapper').removeClass('d-none');
                } else {
                    $('#modal-error-wrapper').addClass('d-none');
                }

                $('#modal-json-tree').text(JSON.stringify(raw.payload, null, 4));
                $('#modal-replay-btn').data('id', raw.id);

                $('#payloadInspectModal').modal('show');
            });

            // Replay Event Handler
            $('#modal-replay-btn').on('click', function() {
                const id = $(this).data('id');
                if (!id) return;

                if (!confirm("Are you sure you want to replay this webhook event execution?")) {
                    return;
                }

                const $btn = $(this);
                $btn.prop('disabled', true).html('<i class="uil-sync spin me-1"></i> Replaying...');

                const replayUrl = replayUrlTemplate.replace(':id', id);

                $.ajax({
                    url: replayUrl,
                    type: "POST",
                    data: {
                        _token: "{{ csrf_token() }}"
                    },
                    success: function(res) {
                        alert(res.message || "Event replay completed.");
                        $('#payloadInspectModal').modal('hide');
                        table.ajax.reload(null, false);
                    },
                    error: function(err) {
                        alert(err.responseJSON?.message || "Replay failed.");
                    },
                    complete: function() {
                        $btn.prop('disabled', false).html('<i class="uil-sync me-1"></i> Trigger Replay Event');
                    }
                });
            });
        });
    </script>
@endpush
