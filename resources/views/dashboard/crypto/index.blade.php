@extends('dashboard.layout.sms')

@section('content')

    <div class="wrapper">
        <div class="content-page sms-page">
            <div class="content">
                <div class="container-fluid">

                    <div class="row mb-4">
                        <div class="col-md-6">
                            <div class="page-title-box">
                                <h1 class="page-title text-dark">Crypto Provider Management</h1>
                                <p class="text-muted">Configure your crypto payment gateways and exchange rates.</p>
                            </div>
                        </div>
                    </div>

                    <div class="row">
                        <div class="col-xl-4 col-lg-5">
                            <div class="card">
                                <div class="card-header bg-white border-bottom">
                                    <h5 class="card-title mb-0">Add New Crypto Provider</h5>
                                </div>
                                <div class="card-body">
                                    <form action="{{ route('crypto.providers.store') }}" method="POST" enctype="multipart/form-data">
                                        @csrf
                                        <div class="row">
                                            <div class="col-md-6">
                                                <div class="mb-3">
                                                    <label class="form-label">Provider Name (e.g. Bitcoin, USDT)</label>
                                                    <input type="text" name="name" class="form-control" placeholder="Enter name" required>
                                                </div>
                                            </div>
                                            <div class="col-md-6">
                                                <div class="mb-3">
                                                    <label class="form-label">Rate (Naira per $1)</label>
                                                    <div class="input-group">
                                                        <span class="input-group-text">₦</span>
                                                        <input type="number" step="0.01" name="rate" class="form-control" placeholder="e.g. 1550" required>
                                                    </div>
                                                    <small class="text-muted">How much Naira the user gets for $1 worth of this crypto.</small>
                                                </div>
                                            </div>
                                        </div>

                                        <div class="mb-3">
                                            <label class="form-label">Wallet Address</label>
                                            <input type="text" name="wallet_address" class="form-control" placeholder="Enter your receiving address" required>
                                        </div>

                                        <div class="row">
                                            <div class="col-md-6">
                                                <div class="mb-3">
                                                    <label class="form-label">Provider Logo</label>
                                                    <input type="file" name="image" class="form-control" accept="image/*" required>
                                                </div>
                                            </div>
                                            <div class="col-md-6">
                                                <div class="mb-3">
                                                    <label class="form-label">Upload Wallet QR Code</label>
                                                    <input type="file" name="qr_code" class="form-control" accept="image/*" required>
                                                </div>
                                            </div>
                                        </div>

                                        <div class="row">
                                            <div class="col-md-6">
                                                <div class="mb-3">
                                                    <label class="form-label">Crypto Symbol</label>
                                                    <input type="text" name="symbol" class="form-control" placeholder="e.g. BTC, ETH, USDT" required>
                                                </div>
                                            </div>

                                            <div class="col-md-6">
                                                <div class="mb-3">
                                                    <label class="form-label">Network</label>
                                                    <input type="text" name="network" class="form-control" placeholder="e.g. ERC20, TRC20, BEP20" required>
                                                </div>
                                            </div>
                                        </div>


                                        <div class="mb-3">
                                            <label class="form-label">Minimum Amount</label>
                                            <input type="text" name="minimum_amount" class="form-control" placeholder="Enter your receiving address" required>
                                        </div>

                                        <button type="submit" class="btn btn-primary w-100">
                                            <i class="uil-plus-circle me-1"></i> Create Provider
                                        </button>
                                    </form>
                                </div>
                            </div>
                        </div>

                        <div class="col-xl-8 col-lg-7">
                            <div class="card shadow-sm border-0">
                                <div class="card-body">
                                    <h5 class="header-title mb-4">Crypto Exchange Settings</h5>
                                    <div class="table-responsive">
                                        <table id="crypto-datatable" class="table table-hover table-centered mb-0">
                                            <thead class="table-light">
                                            <tr>
                                                <th class="py-3">Digital Asset</th>
                                                <th class="py-3">Receiving Wallet</th>
                                                <th class="py-3">Exchange Rate ($1)</th>
                                                <th class="py-3 text-end">Action</th>
                                            </tr>
                                            </thead>
                                            <tbody>
                                            @foreach($providers as $provider)
                                                <tr>
                                                    <td>
                                                        <div class="d-flex align-items-center">
                                                            <img src="{{ asset('storage/' . $provider->image) }}" class="me-2 rounded-circle border" height="35" width="35" style="object-fit: cover;">
                                                            <div>
                                                                <span class="fw-bold d-block text-dark">{{ $provider->name }}</span>
                                                                <span class="badge badge-soft-primary font-10">{{ $provider->symbol ?? 'TOKEN' }}</span>
                                                            </div>
                                                        </div>
                                                    </td>
                                                    <td>
                                                        <code class="text-primary font-13">{{ Str::limit($provider->wallet_address, 15) }}</code>
                                                        <div class="mt-1">
                                                            <small class="text-muted text-uppercase fw-bold" style="font-size: 10px;">Network: {{ $provider->network ?? 'N/A' }}</small>
                                                        </div>
                                                    </td>
                                                    <td>
                                                        <div class="text-dark fw-bolder">₦{{ number_format($provider->rate, 2) }}</div>
                                                        <small class="text-muted">per $1.00 USD</small>
                                                    </td>
                                                    <td class="text-end">
                                                        <div class="d-flex justify-content-end gap-2">
                                                            <button type="button"
                                                                    class="btn btn-sm btn-soft-primary edit-provider-btn"
                                                                    data-id="{{ $provider->id }}"
                                                                    data-name="{{ $provider->name }}"
                                                                    data-symbol="{{ $provider->symbol }}"
                                                                    data-network="{{ $provider->network }}"
                                                                    data-rate="{{ $provider->rate }}"
                                                                    data-wallet="{{ $provider->wallet_address }}"
                                                                    data-minimum="{{ $provider->minimum_amount }}">
                                                                <i class="uil-edit-alt"></i>
                                                            </button>

                                                            <form action="{{ route('crypto.providers.destroy', $provider->id) }}"
                                                                  method="POST"
                                                                  onsubmit="return confirm('Warning: Deleting this provider will affect existing transaction history. Continue?');">
                                                                @csrf
                                                                @method('DELETE')
                                                                <button type="submit" class="btn btn-sm btn-soft-danger">
                                                                    <i class="uil-trash-alt"></i>
                                                                </button>
                                                            </form>
                                                        </div>
                                                    </td>
                                                </tr>
                                            @endforeach
                                            </tbody>
                                        </table>
                                    </div>
                                </div>
                            </div>
                        </div>



                        <div class="modal fade" id="editProviderModal" tabindex="-1" aria-hidden="true">
                            <div class="modal-dialog">
                                <div class="modal-content">
                                    <div class="modal-header">
                                        <h5 class="modal-title">Edit Crypto Provider</h5>
                                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                                    </div>
                                    <form id="editProviderForm" method="POST" enctype="multipart/form-data">
                                        @csrf
                                        @method('PUT')
                                        <div class="modal-body">
                                            <div class="row g-2">
                                                <div class="col-md-6 mb-2">
                                                    <label class="form-label">Asset Name</label>
                                                    <input type="text" name="name" id="edit_name" class="form-control" required>
                                                </div>
                                                <div class="col-md-6 mb-2">
                                                    <label class="form-label">Symbol (e.g. BTC)</label>
                                                    <input type="text" name="symbol" id="edit_symbol" class="form-control" required>
                                                </div>
                                            </div>
                                            <div class="mb-2">
                                                <label class="form-label">Network (e.g. TRC-20)</label>
                                                <input type="text" name="network" id="edit_network" class="form-control" required>
                                            </div>
                                            <div class="mb-2">
                                                <label class="form-label">Receiving Wallet Address</label>
                                                <input type="text" name="wallet_address" id="edit_wallet" class="form-control" required>
                                            </div>
                                            <div class="mb-2">
                                                <label class="form-label">Exchange Rate (₦ per $1)</label>
                                                <input type="number" step="0.01" name="rate" id="edit_rate" class="form-control" required>
                                            </div>
                                            <div class="mb-2">
                                                <label class="form-label">Update Logo (Optional)</label>
                                                <input type="file" name="image" class="form-control">
                                            </div>


                                            <div class="mb-2">
                                                <label class="form-label">Minimum Amount</label>
                                                <input type="text" name="minimum_amount" id="minimum_amount" class="form-control" required>
                                            </div>
                                        </div>
                                        <div class="modal-footer">
                                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                                            <button type="submit" class="btn btn-primary">Update Provider</button>
                                        </div>
                                    </form>
                                </div>
                            </div>
                        </div>
                    </div>

                </div>
            </div>
        </div>
    </div>

    <style>
        .card { border: none; box-shadow: 0 0.125rem 0.25rem rgba(0, 0, 0, 0.075); }
        .form-label { font-weight: 600; font-size: 0.85rem; color: #343a40; }
        .table-centered td { vertical-align: middle !important; }
        .page-title { font-weight: 700; }
    </style>


    @push('scripts')
        <script>
            $(document).ready(function() {
                $('.edit-provider-btn').on('click', function() {
                    const id = $(this).data('id');
                    const name = $(this).data('name');
                    const symbol = $(this).data('symbol');
                    const network = $(this).data('network');
                    const rate = $(this).data('rate');
                    const wallet = $(this).data('wallet');
                    const minimum = $(this).data('minimum');

                    // Set the form action dynamically
                    $('#editProviderForm').attr('action', `/admin/crypto/providers/${id}`);

                    // Populate fields
                    $('#edit_name').val(name);
                    $('#edit_symbol').val(symbol);
                    $('#edit_network').val(network);
                    $('#edit_wallet').val(wallet);
                    $('#edit_rate').val(rate);
                    $('#minimum_amount').val(minimum);

                    $('#editProviderModal').modal('show');
                });
            });
        </script>
    @endpush

@endsection
