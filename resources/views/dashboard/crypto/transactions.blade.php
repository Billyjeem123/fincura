@extends('dashboard.layout.sms')

@section('content')
    <div class="wrapper">
        <div class="content-page sms-page">
            <div class="content">
                <div class="container-fluid">

                    <div class="row mb-3">
                        <div class="col-md-12">
                            <div class="page-title-box">
                                <h4 class="page-title text-dark">Crypto Sell Reports</h4>
                                <p class="text-muted">Manage and verify crypto-to-naira exchange requests.</p>
                            </div>
                        </div>
                    </div>

                    <div class="row mb-4">
                        <div class="col-md-3">
                            <div class="card stats-card border-left-info shadow-sm">
                                <div class="card-body">
                                    <div class="text-xs font-weight-bold text-info text-uppercase mb-1">Volume (USD)</div>
                                    <div class="h4 mb-0 font-weight-bold text-gray-800">${{ number_format($total_amount_usd, 2) }}</div>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="card stats-card border-left-success shadow-sm">
                                <div class="card-body">
                                    <div class="text-xs font-weight-bold text-success text-uppercase mb-1">Approved Payouts</div>
                                    <div class="h4 mb-0 font-weight-bold text-gray-800">₦{{ number_format($total_payout_ngn, 2) }}</div>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="card stats-card border-left-warning shadow-sm">
                                <div class="card-body">
                                    <div class="text-xs font-weight-bold text-warning text-uppercase mb-1">Pending Orders</div>
                                    <div class="h4 mb-0 font-weight-bold text-gray-800">{{ number_format($pending_count) }}</div>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="card stats-card border-left-danger shadow-sm">
                                <div class="card-body">
                                    <div class="text-xs font-weight-bold text-danger text-uppercase mb-1">Declined</div>
                                    <div class="h4 mb-0 font-weight-bold text-gray-800">{{ number_format($declined_count) }}</div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="card shadow-sm">
                        <div class="card-body">
                            <table id="crypto-datatable" class="table table-hover dt-responsive nowrap w-100 table-centered">
                                <thead class="table-light">
                                <tr>
                                    <th>Trx ID</th>
                                    <th>User</th>
                                    <th>Asset / Network</th>
                                    <th>USD Amount</th>
                                    <th>Expected Payout</th>
                                    <th>Status</th>
                                    <th>Date</th>
                                    <th>Actions</th>
                                </tr>
                                </thead>
                                <tbody></tbody>
                            </table>
                        </div>
                    </div>

                    <div class="modal fade" id="cryptoDetailModal" tabindex="-1" aria-hidden="true">
                        <div class="modal-dialog modal-lg modal-dialog-centered">
                            <div class="modal-content border-0 shadow">

                                <!-- Modal Header -->
                                <div class="modal-header bg-light py-3">
                                    <h5 class="modal-title fw-bold text-dark">
                                        <i class="uil-bitcoin-circle text-primary me-1"></i> Crypto Verification Details
                                    </h5>
                                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                                </div>

                                <!-- Modal Body -->
                                <div class="modal-body p-4">
                                    <div class="row g-4">

                                        <!-- Left Column: User, Settlement & Order Details -->
                                        <div class="col-lg-6 border-end-lg">

                                            <!-- User Info Section -->
                                            <div class="mb-3">
                                                <h6 class="text-uppercase text-muted fs-7 fw-bold tracking-wider mb-2">User Profile</h6>
                                                <div class="d-flex align-items-center">
                                                    <div class="avatar-sm bg-soft-primary rounded-circle d-flex align-items-center justify-content-center me-2">
                                                        <i class="uil-user text-primary fs-4"></i>
                                                    </div>
                                                    <div>
                                                        <div class="fw-bold text-dark" id="txn-user">---</div>
                                                        <small class="text-muted" id="txn-email">---</small>
                                                    </div>
                                                </div>
                                            </div>

                                            <hr class="my-3 text-muted opacity-25">

                                            <!-- Payout Settlement Details & Admin Caveat -->
                                            <!-- Payout Preference -->
                                            <div class="mb-3">
                                                <div class="d-flex align-items-center justify-content-between mb-2">
                                                    <h6 class="text-uppercase text-muted fs-7 fw-bold tracking-wider mb-0">Payout Preference</h6>
                                                    <span id="txn-destination-badge"></span>
                                                </div>

                                                <!-- External Bank Details Container -->
                                                <div id="bank-details-container" class="d-none">
                                                    <div class="alert alert-warning border-warning d-flex align-items-start gap-2 p-2 mb-2 rounded-3">
                                                        <i class="uil-exclamation-triangle fs-4 text-warning leading-none"></i>
                                                        <div>
                                                            <strong class="d-block text-dark fs-7">External Transfer Required!</strong>
                                                            <small class="text-dark">Please complete the bank transfer manually to the account below <strong>before approving</strong> this transaction.</small>
                                                        </div>
                                                    </div>

                                                    <div class="card border border-primary-subtle bg-soft-primary p-3 rounded-3">
                                                        <div class="d-flex justify-content-between align-items-center mb-1">
                                                            <small class="text-muted fw-semibold">Bank Name</small>
                                                            <small class="fw-bold text-dark"><span id="txn-bank-name"></span> (<span id="txn-bank-code"></span>)</small>
                                                        </div>
                                                        <div class="d-flex justify-content-between align-items-center mb-1">
                                                            <small class="text-muted fw-semibold">Account Number</small>
                                                            <div class="d-flex align-items-center gap-1">
                                                                <span id="txn-account-number" class="fw-bold text-primary fs-6"></span>
                                                                <button type="button" class="btn btn-xs btn-link text-muted p-0 ms-1" onclick="copyText('#txn-account-number')" title="Copy Account Number">
                                                                    <i class="uil-copy"></i>
                                                                </button>
                                                            </div>
                                                        </div>
                                                        <div class="d-flex justify-content-between align-items-center">
                                                            <small class="text-muted fw-semibold">Account Name</small>
                                                            <small class="fw-bold text-dark" id="txn-account-name">---</small>
                                                        </div>
                                                    </div>
                                                </div>

                                                <!-- In-App Settlement Info Box -->
                                                <div id="inapp-details-container" class="alert alert-info border-info d-flex align-items-center gap-2 p-2 mb-0 rounded-3 d-none">
                                                    <i class="uil-wallet fs-4 text-info"></i>
                                                    <small class="text-dark">Approving this order will <strong>automatically credit</strong> the user's in-app balance.</small>
                                                </div>
                                            </div>

                                            <hr class="my-3 text-muted opacity-25">

                                            <!-- Order Financial Details -->
                                            <div class="mb-2">
                                                <h6 class="text-uppercase text-muted fs-7 fw-bold tracking-wider mb-2">Order Breakdown</h6>

                                                <ul class="list-group list-group-flush border-0">
                                                    <li class="list-group-item d-flex justify-content-between align-items-center px-0 py-1 border-0">
                                                        <span class="text-muted">Asset / Network</span>
                                                        <span class="fw-semibold text-dark" id="txn-asset">---</span>
                                                    </li>
                                                    <li class="list-group-item d-flex justify-content-between align-items-center px-0 py-1 border-0">
                                                        <span class="text-muted">USD Value</span>
                                                        <span class="fw-semibold text-dark">$<span id="txn-usd">0.00</span></span>
                                                    </li>
                                                    <li class="list-group-item d-flex justify-content-between align-items-center px-0 py-1 border-0">
                                                        <span class="text-muted">Applied Rate</span>
                                                        <span class="fw-semibold text-dark">₦<span id="txn-rate">0.00</span> / $1</span>
                                                    </li>
                                                    <li class="list-group-item d-flex justify-content-between align-items-center px-0 py-2 border-0 bg-light rounded px-2 mt-1">
                                                        <span class="fw-bold text-dark">Total Expected Payout</span>
                                                        <span class="fw-bold text-success fs-5">₦<span id="txn-naira">0.00</span></span>
                                                    </li>
                                                </ul>
                                            </div>

                                            <!-- Txn Hash -->
                                            <div class="mt-3">
                                                <small class="text-muted d-block fw-semibold mb-1">Blockchain Hash</small>
                                                <div class="d-flex align-items-center bg-light p-2 rounded border">
                                                    <small class="text-primary text-truncate me-2" id="txn-hash" style="max-width: 240px;"></small>
                                                    <button type="button" class="btn btn-xs btn-outline-secondary ms-auto" onclick="copyText('#txn-hash')" title="Copy Hash">
                                                        <i class="uil-copy"></i>
                                                    </button>
                                                </div>
                                            </div>

                                            <!-- Rejection Container -->
                                            <div id="rejection-container" class="alert alert-soft-danger border-danger mt-3 mb-0" style="display: none;">
                                                <strong class="d-block text-danger"><i class="uil-exclamation-triangle me-1"></i> Rejection Reason:</strong>
                                                <small id="txn-rejection" class="text-danger"></small>
                                            </div>

                                        </div>

                                        <!-- Right Column: Proof of Payment Preview -->
                                        <div class="col-lg-6">
                                            <h6 class="text-uppercase text-muted fs-7 fw-bold tracking-wider mb-2">Proof of Payment</h6>
                                            <div id="proof-container" class="d-flex align-items-center justify-content-center bg-dark rounded-3 overflow-hidden shadow-inner" style="min-height: 320px; max-height: 380px;">
                                                <span class="text-muted">No proof image uploaded</span>
                                            </div>

                                            <div class="mt-3 text-center">
                                                <a id="proof-download" href="#" target="_blank" class="btn btn-sm btn-outline-primary rounded-pill px-3" style="display: none;">
                                                    <i class="uil-external-link-alt me-1"></i> Open Full Image
                                                </a>
                                            </div>
                                        </div>

                                    </div>
                                </div>

                                <!-- Modal Footer -->
                                <div class="modal-footer bg-light py-2">
                                    <button type="button" class="btn btn-secondary btn-sm px-3" data-bs-dismiss="modal">Close</button>
                                    <div id="action-buttons" class="d-inline-flex gap-1"></div>
                                </div>

                            </div>
                        </div>
                    </div>

                    <div class="modal fade" id="rejectModal" tabindex="-1">
                        <div class="modal-dialog">
                            <form id="rejectForm" method="POST">
                                @csrf
                                <div class="modal-content">
                                    <div class="modal-header">
                                        <h5 class="modal-title">Reject Transaction</h5>
                                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                                    </div>

                                    <div class="modal-body">
                                        <label>Reason</label>
                                        <textarea name="reason" class="form-control" required></textarea>
                                    </div>

                                    <div class="modal-footer">
                                        <button type="submit" class="btn btn-danger">Reject</button>
                                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                                    </div>
                                </div>
                            </form>
                        </div>
                    </div>

                </div>
            </div>
        </div>
    </div>

    <style>
        .stats-card { border-radius: 8px; border: none; border-left: 4px solid; }
        .border-left-success { border-left-color: #0acf97 !important; }
        .border-left-info { border-left-color: #39afd1 !important; }
        .border-left-warning { border-left-color: #ffbc00 !important; }
        .border-left-danger { border-left-color: #fa5c7c !important; }
        .font-10 { font-size: 10px; }
    </style>
@endsection

@push('scripts')
    <!-- DataTables JS -->
    <script src="https://cdn.datatables.net/1.13.6/js/jquery.dataTables.min.js"></script>
    <script src="https://cdn.datatables.net/1.13.6/js/dataTables.bootstrap5.min.js"></script>

    <script>
        $(document).ready(function () {
            var table = $('#crypto-datatable').DataTable({
                processing: true,
                serverSide: true,
                ajax: "{{ route('all.crypto.data') }}",
                order: [[6, 'desc']], // Orders by Created At
                columns: [
                    { data: 'id', name: 'id' }, // Maps to the formatted ID
                    { data: 'user_info', name: 'user_info' }, // Already contains HTML from Controller
                    { data: 'asset', name: 'asset' },         // Already contains HTML from Controller
                    { data: 'amount_usd', name: 'amount_usd' },
                    { data: 'amount_naira', name: 'expected_naira' },
                    { data: 'status_formatted', name: 'status' },
                    { data: 'created_at', name: 'created_at' },
                    { data: 'actions', orderable: false, searchable: false },
                ]
            });

            // Populate Modal
            $('#crypto-datatable tbody').on('click', '.view-transaction', function () {
                const btn = $(this);

                $('#txn-user').text(btn.data('user'));
                $('#txn-email').text(btn.data('email'));
                $('#txn-asset').text(btn.data('asset'));
                $('#txn-usd').text(btn.data('usd'));
                $('#txn-rate').text(btn.data('rate'));
                $('#txn-naira').text(btn.data('naira'));

                const destination = btn.data('destination');

                if (destination === 'external_bank') {
                    $('#txn-destination-badge').html('<span class="badge bg-primary"><i class="uil-bank me-1"></i>External Bank</span>');

                    // Fill bank values
                    $('#txn-bank-name').text(btn.data('bank-name') || 'N/A');
                    $('#txn-bank-code').text(btn.data('bank-code') || 'N/A');
                    $('#txn-account-number').text(btn.data('account-number') || 'N/A');
                    $('#txn-account-name').text(btn.data('account-name') || 'N/A');

                    // Toggle containers cleanly
                    $('#bank-details-container').removeClass('d-none');
                    $('#inapp-details-container').addClass('d-none');
                } else {
                    $('#txn-destination-badge').html('<span class="badge bg-info"><i class="uil-wallet me-1"></i>In-App Wallet</span>');

                    // Toggle containers cleanly
                    $('#bank-details-container').addClass('d-none');
                    $('#inapp-details-container').removeClass('d-none');
                }

                const reason = btn.data('rejection');
                if (reason && reason !== 'null') {
                    $('#txn-rejection').text(reason);
                    $('#rejection-container').show();
                } else {
                    $('#rejection-container').hide();
                }

                $('#txn-hash').text(btn.data('hash') || 'No hash provided');

                const proofUrl = btn.data('proof');
                if(proofUrl) {
                    $('#proof-container').html(`<img src="${proofUrl}" class="img-fluid rounded" style="max-height: 350px; cursor: pointer;" onclick="window.open('${proofUrl}', '_blank')">`);
                    $('#proof-download').attr('href', proofUrl).show();
                } else {
                    $('#proof-container').html('<p class="text-muted">No proof uploaded</p>');
                    $('#proof-download').hide();
                }

                $('#cryptoDetailModal').modal('show');
            });
        });
    </script>




<script>

    let rejectUrlTemplate = "{{ route('crypto.transactions.reject', ':id') }}";
    $(document).on('click', '.open-reject-modal', function () {

        let txnId = $(this).data('id');

        let actionUrl = rejectUrlTemplate.replace(':id', txnId);

        $('#rejectForm').attr('action', actionUrl);

        let modal = new bootstrap.Modal(document.getElementById('rejectModal'));
        modal.show();
    });

    function copyText(selector) {
        const text = $(selector).text().trim();
        if (!text || text === '---') return;

        navigator.clipboard.writeText(text).then(() => {
            // Optional toast or alert trigger
            alert('Copied to clipboard: ' + text);
        });
    }
</script>
@endpush
