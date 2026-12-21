@extends('dashboard.layout.sms')

@section('content')
    <div class="wrapper">
        <div class="content-page sms-page">
            <div class="content">
                <div class="container-fluid">

                    <!-- Header -->
                    <div class="row align-items-center mb-3">
                        <div class="col-md-8">
                            <div class="page-title-box">
                                <h1 class="page-title text-dark mb-1">User Wallet Transactions</h1>
                                <p class="text-muted mb-0">
                                    Ledger records for <strong>{{ trim(($user->first_name ?? '') . ' ' . ($user->last_name ?? '')) ?: ($user->name ?? 'User #' . $user_id) }}</strong>
                                    @if(!empty($user->email))
                                        ({{ $user->email }})
                                    @endif
                                </p>
                            </div>
                        </div>
                        <div class="col-md-4 text-md-end mt-2 mt-md-0">
                            <a href="{{ url()->previous() }}" class="btn btn-outline-secondary btn-sm">
                                <i class="fas fa-arrow-left me-1"></i> Back
                            </a>
                        </div>
                    </div>

                    <!-- Spending / Volume by Category (from transaction_logs) -->
                    @if($categoryBreakdown->isNotEmpty())
                        <div class="card shadow-sm border-0 mb-4">
                            <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
                                <h6 class="mb-0 fw-bold text-dark text-uppercase">
                                    <i class="fas fa-layer-group text-primary me-2"></i>Activity by Category
                                </h6>
                                <button type="button" class="btn btn-xs btn-outline-secondary" id="resetCategoryFilter" style="display:none;">
                                    Show All Categories
                                </button>
                            </div>
                            <div class="card-body">
                                <div class="row g-3">
                                    @foreach($categoryBreakdown as $cat)
                                        @php
                                            $label = ucwords(str_replace('_', ' ', $cat->category_name));
                                        @endphp
                                        <div class="col-xl-3 col-md-4 col-sm-6">
                                            <div class="border rounded p-3 h-100 category-filter-card"
                                                 data-category="{{ strtolower($cat->category_name) }}"
                                                 style="cursor: pointer; transition: all 0.2s;">
                                                <div class="d-flex justify-content-between align-items-center mb-1">
                                                    <span class="fw-bold text-dark text-truncate" title="{{ $label }}">{{ $label }}</span>
                                                    <span class="badge bg-primary-subtle text-primary">{{ number_format($cat->tx_count) }} txns</span>
                                                </div>
                                                <div class="h5 mb-1 fw-bold text-dark font-monospace">
                                                    ₦{{ number_format((float) $cat->total_amount, 2) }}
                                                </div>
                                                <small class="text-muted font-monospace">
                                                    Charges: ₦{{ number_format((float) $cat->total_charges, 2) }}
                                                </small>
                                            </div>
                                        </div>
                                    @endforeach
                                </div>
                            </div>
                        </div>
                    @endif

                    <!-- User Transaction Logs Table -->
                    <div class="card shadow-sm border-0">
                        <div class="card-header bg-white py-3 d-flex flex-wrap justify-content-between align-items-center gap-2">
                            <h5 class="mb-0 fw-bold text-dark">Transaction Logs</h5>
                            <div class="d-flex gap-2">
                                <select id="categorySelectFilter" class="form-select form-select-sm" style="width: 180px;">
                                    <option value="">All Categories</option>
                                    @foreach($categoryBreakdown as $cat)
                                        <option value="{{ strtolower($cat->category_name) }}">
                                            {{ ucwords(str_replace('_', ' ', $cat->category_name)) }}
                                        </option>
                                    @endforeach
                                </select>
                                <input type="text" id="searchTransactions" class="form-control form-control-sm" style="width: 240px;" placeholder="Search ref, provider, hash...">
                            </div>
                        </div>

                        <div class="card-body p-0">
                            <div class="table-responsive">
                                <table id="user-transactions-table" class="table table-hover align-middle mb-0">
                                    <thead class="table-light">
                                    <tr>
                                        <th>ID &amp; Reference</th>
                                        <th>Category &amp; Service</th>
                                        <th>Provider / Channel</th>
                                        <th>Type</th>
                                        <th class="text-end bg-light">Amount Before</th>
                                        <th class="text-end">Amount &amp; Charges</th>
                                        <th class="text-end bg-light">Amount After</th>
                                        <th>Status</th>
                                        <th>Date</th>
                                        <th class="text-end">Action</th>
                                    </tr>
                                    </thead>
                                    <tbody>
                                    @forelse($transactions as $txn)
                                        @php
                                            $rawCat = strtolower($txn->category ?: ($txn->service_type ?: 'uncategorized'));
                                            $isCredit = in_array(strtolower((string) $txn->type), ['credit', 'deposit', 'inflow', 'refund'], true);
                                            $statusLower = strtolower((string) $txn->status);
                                            $statusBadge = in_array($statusLower, ['successful', 'success', 'completed'], true)
                                                ? 'bg-success'
                                                : ($statusLower === 'pending' ? 'bg-warning text-dark' : 'bg-danger');
                                            $symbol = strtoupper((string) $txn->currency) === 'NGN' ? '₦' : ($txn->currency . ' ');
                                        @endphp
                                        <tr data-category="{{ $rawCat }}">
                                            <td>
                                                <div class="fw-bold text-dark">#{{ $txn->id }}</div>
                                                <small class="text-muted font-monospace d-block">{{ $txn->transaction_reference }}</small>
                                                @if($txn->vtpass_transaction_id)
                                                    <small class="text-info font-monospace d-block">VT: {{ $txn->vtpass_transaction_id }}</small>
                                                @endif
                                            </td>
                                            <td>
                                                <div class="fw-semibold text-dark">
                                                    {{ ucwords(str_replace('_', ' ', $txn->category ?? 'Uncategorized')) }}
                                                </div>
                                                @if($txn->service_type)
                                                    <small class="text-muted d-block">{{ ucwords(str_replace('_', ' ', $txn->service_type)) }}</small>
                                                @endif
                                                @if($txn->description)
                                                    <small class="text-muted d-block text-truncate" style="max-width: 200px;" title="{{ $txn->description }}">
                                                        {{ $txn->description }}
                                                    </small>
                                                @endif
                                            </td>
                                            <td>
                                                <span class="fw-semibold text-dark">{{ strtoupper($txn->provider ?? 'N/A') }}</span>
                                                <small class="text-muted d-block">{{ ucfirst($txn->channel ?? 'N/A') }}</small>
                                                @if($txn->network)
                                                    <span class="badge bg-light text-dark border">{{ strtoupper($txn->network) }}</span>
                                                @endif
                                            </td>
                                            <td>
                                                    <span class="badge {{ $isCredit ? 'bg-success-subtle text-success border border-success-subtle' : 'bg-danger-subtle text-danger border border-danger-subtle' }}">
                                                        {{ strtoupper($txn->type ?? 'N/A') }}
                                                    </span>
                                            </td>

                                            <!-- AMOUNT BEFORE -->
                                            <td class="text-end font-monospace bg-light">
                                                    <span class="fw-semibold text-secondary">
                                                        {{ $symbol }}{{ number_format((float) $txn->amount_before, 2) }}
                                                    </span>
                                            </td>

                                            <!-- AMOUNT & CHARGES -->
                                            <td class="text-end font-monospace">
                                                <div class="fw-bold {{ $isCredit ? 'text-success' : 'text-danger' }}">
                                                    {{ $isCredit ? '+' : '-' }}{{ $symbol }}{{ number_format((float) $txn->amount, 2) }}
                                                </div>
                                                <small class="text-muted d-block">
                                                    Fee: {{ $symbol }}{{ number_format((float) $txn->charges, 2) }}
                                                </small>
                                            </td>

                                            <!-- AMOUNT AFTER -->
                                            <td class="text-end font-monospace bg-light">
                                                    <span class="fw-bold text-dark">
                                                        {{ $symbol }}{{ number_format((float) $txn->amount_after, 2) }}
                                                    </span>
                                            </td>

                                            <td>
                                                    <span class="badge {{ $statusBadge }}">
                                                        {{ ucfirst($txn->status ?? 'pending') }}
                                                    </span>
                                            </td>
                                            <td>
                                                <div class="small fw-semibold">{{ optional($txn->created_at)->format('M d, Y') }}</div>
                                                <small class="text-muted">{{ optional($txn->created_at)->format('h:i:s A') }}</small>
                                            </td>
                                            <td class="text-end">
                                                <button type="button"
                                                        class="btn btn-sm btn-outline-primary view-transaction"
                                                        data-id="{{ $txn->id }}"
                                                        data-wallet-id="{{ $txn->wallet_id ?? 'N/A' }}"
                                                        data-reference="{{ $txn->transaction_reference }}"
                                                        data-idempotency="{{ $txn->idempotency_key ?? 'N/A' }}"
                                                        data-vtpass-id="{{ $txn->vtpass_transaction_id ?? 'N/A' }}"
                                                        data-provider="{{ $txn->provider ?? 'N/A' }}"
                                                        data-channel="{{ $txn->channel ?? 'N/A' }}"
                                                        data-category="{{ ucwords(str_replace('_', ' ', $txn->category ?? 'N/A')) }}"
                                                        data-service="{{ $txn->service_type ?? 'N/A' }}"
                                                        data-type="{{ strtoupper($txn->type ?? 'N/A') }}"
                                                        data-currency="{{ $txn->currency ?? 'NGN' }}"
                                                        data-amount="{{ number_format((float) $txn->amount, 2) }}"
                                                        data-charges="{{ number_format((float) $txn->charges, 2) }}"
                                                        data-before="{{ number_format((float) $txn->amount_before, 2) }}"
                                                        data-after="{{ number_format((float) $txn->amount_after, 2) }}"
                                                        data-status="{{ $txn->status }}"
                                                        data-txhash="{{ $txn->tx_hash ?? 'N/A' }}"
                                                        data-network="{{ $txn->network ?? 'N/A' }}"
                                                        data-description="{{ $txn->description ?? 'N/A' }}"
                                                        data-created="{{ optional($txn->created_at)->format('M d, Y h:i:s A') }}"
                                                        data-updated="{{ optional($txn->updated_at)->format('M d, Y h:i:s A') }}"
                                                        data-payload='@json(\App\Models\TransactionLog::stripSensitiveData($txn->payload))'
                                                        data-response='@json($txn->provider_response)'
                                                        data-webhook='@json($txn->vtpass_webhook_data)'>
                                                    Inspect
                                                </button>
                                            </td>
                                        </tr>
                                    @empty
                                        <tr>
                                            <td colspan="10" class="text-center py-5 text-muted">
                                                <i class="fas fa-receipt fa-2x mb-2 d-block opacity-50"></i>
                                                No transaction records found for this user.
                                            </td>
                                        </tr>
                                    @endforelse
                                    </tbody>
                                </table>
                            </div>
                        </div>

                        @if($transactions->hasPages())
                            <div class="card-footer bg-white d-flex flex-wrap justify-content-between align-items-center gap-2">
                                <small class="text-muted">
                                    Showing {{ $transactions->firstItem() }} to {{ $transactions->lastItem() }} of {{ $transactions->total() }} transactions
                                </small>
                                {{ $transactions->links() }}
                            </div>
                        @endif
                    </div>

                    <!-- Full Transaction Inspection Modal -->
                    <div class="modal fade" id="transactionDetailModal" tabindex="-1" aria-hidden="true">
                        <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
                            <div class="modal-content">
                                <div class="modal-header">
                                    <h5 class="modal-title fw-bold text-dark">Transaction Log Details</h5>
                                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                                </div>
                                <div class="modal-body">
                                    <!-- Before / Amount / After Ledger Bar -->
                                    <div class="row g-2 mb-3 p-3 bg-light rounded border text-center font-monospace">
                                        <div class="col-4">
                                            <small class="text-muted d-block text-uppercase">Amount Before</small>
                                            <span class="fs-5 fw-bold text-secondary" id="txn-before"></span>
                                        </div>
                                        <div class="col-4 border-start border-end">
                                            <small class="text-muted d-block text-uppercase">Amount</small>
                                            <span class="fs-5 fw-bold text-primary" id="txn-amount"></span>
                                            <small class="text-muted d-block" id="txn-charges"></small>
                                        </div>
                                        <div class="col-4">
                                            <small class="text-muted d-block text-uppercase">Amount After</small>
                                            <span class="fs-5 fw-bold text-dark" id="txn-after"></span>
                                        </div>
                                    </div>

                                    <div class="row small">
                                        <div class="col-md-6">
                                            <p class="mb-2"><strong>Log ID:</strong> <span id="txn-id"></span> (Wallet #<span id="txn-wallet-id"></span>)</p>
                                            <p class="mb-2"><strong>Reference:</strong> <span class="font-monospace" id="txn-ref"></span></p>
                                            <p class="mb-2"><strong>Idempotency Key:</strong> <span class="font-monospace" id="txn-idempotency"></span></p>
                                            <p class="mb-2"><strong>VTpass Txn ID:</strong> <span class="font-monospace" id="txn-vtpass"></span></p>
                                            <p class="mb-2"><strong>Provider / Channel:</strong> <span id="txn-provider"></span> / <span id="txn-channel"></span></p>
                                        </div>
                                        <div class="col-md-6">
                                            <p class="mb-2"><strong>Category:</strong> <span id="txn-category"></span></p>
                                            <p class="mb-2"><strong>Service Type:</strong> <span id="txn-service"></span></p>
                                            <p class="mb-2"><strong>Type / Status:</strong> <span id="txn-type"></span> &bull; <span class="badge" id="txn-status-badge"></span></p>
                                            <p class="mb-2"><strong>Tx Hash:</strong> <span class="font-monospace text-break" id="txn-hash"></span></p>
                                            <p class="mb-2"><strong>Network:</strong> <span id="txn-network"></span></p>
                                        </div>
                                    </div>

                                    <hr>
                                    <p class="mb-1 small"><strong>Description:</strong> <span id="txn-description"></span></p>
                                    <p class="mb-1 small"><strong>Created At:</strong> <span id="txn-created"></span></p>
                                    <p class="mb-3 small"><strong>Updated At:</strong> <span id="txn-updated"></span></p>

                                    <h6 class="fw-bold small text-uppercase text-muted">Request Payload</h6>
                                    <pre class="bg-light p-2 rounded border mb-3 small" style="max-height: 160px; overflow-y: auto; white-space: pre-wrap;"><code id="txn-payload"></code></pre>

                                    <h6 class="fw-bold small text-uppercase text-muted">Provider Response</h6>
                                    <pre class="bg-light p-2 rounded border mb-3 small" style="max-height: 180px; overflow-y: auto; white-space: pre-wrap;"><code id="txn-response"></code></pre>

                                    <h6 class="fw-bold small text-uppercase text-muted">VTpass Webhook Data</h6>
                                    <pre class="bg-light p-2 rounded border mb-0 small" style="max-height: 160px; overflow-y: auto; white-space: pre-wrap;"><code id="txn-webhook"></code></pre>
                                </div>
                                <div class="modal-footer">
                                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                                </div>
                            </div>
                        </div>
                    </div>

                </div>
            </div>
        </div>
    </div>

    <style>
        .category-filter-card:hover,
        .category-filter-card.active-category {
            border-color: #0d6efd !important;
            background-color: #f0f6ff;
        }
    </style>

    <script>
        document.addEventListener('DOMContentLoaded', function () {
            const searchInput = document.getElementById('searchTransactions');
            const categorySelect = document.getElementById('categorySelectFilter');
            const categoryCards = document.querySelectorAll('.category-filter-card');
            const resetBtn = document.getElementById('resetCategoryFilter');
            const rows = document.querySelectorAll('#user-transactions-table tbody tr[data-category]');

            function applyFilters() {
                const term = (searchInput?.value || '').toLowerCase();
                const selectedCat = (categorySelect?.value || '').toLowerCase();

                rows.forEach(row => {
                    const matchesText = row.textContent.toLowerCase().includes(term);
                    const matchesCat = !selectedCat || row.dataset.category === selectedCat;
                    row.style.display = (matchesText && matchesCat) ? '' : 'none';
                });

                categoryCards.forEach(card => {
                    card.classList.toggle('active-category', selectedCat && card.dataset.category === selectedCat);
                });

                if (resetBtn) {
                    resetBtn.style.display = selectedCat ? 'inline-block' : 'none';
                }
            }

            searchInput?.addEventListener('keyup', applyFilters);
            categorySelect?.addEventListener('change', applyFilters);

            categoryCards.forEach(card => {
                card.addEventListener('click', function () {
                    const cat = this.dataset.category;
                    if (categorySelect) {
                        categorySelect.value = (categorySelect.value === cat) ? '' : cat;
                    }
                    applyFilters();
                });
            });

            resetBtn?.addEventListener('click', function () {
                if (categorySelect) categorySelect.value = '';
                applyFilters();
            });

            function formatJson(raw) {
                if (!raw || raw === 'null') return 'N/A';
                try {
                    let parsed = JSON.parse(raw);
                    if (typeof parsed === 'string') parsed = JSON.parse(parsed);
                    return parsed ? JSON.stringify(parsed, null, 2) : 'N/A';
                } catch (e) {
                    return raw;
                }
            }

            document.querySelectorAll('.view-transaction').forEach(btn => {
                btn.addEventListener('click', function () {
                    const symbol = (this.dataset.currency || 'NGN') === 'NGN' ? '₦' : this.dataset.currency + ' ';

                    document.getElementById('txn-id').textContent = '#' + this.dataset.id;
                    document.getElementById('txn-wallet-id').textContent = this.dataset.walletId;
                    document.getElementById('txn-ref').textContent = this.dataset.reference;
                    document.getElementById('txn-idempotency').textContent = this.dataset.idempotency;
                    document.getElementById('txn-vtpass').textContent = this.dataset.vtpassId;
                    document.getElementById('txn-provider').textContent = this.dataset.provider;
                    document.getElementById('txn-channel').textContent = this.dataset.channel;
                    document.getElementById('txn-category').textContent = this.dataset.category;
                    document.getElementById('txn-service').textContent = this.dataset.service;
                    document.getElementById('txn-type').textContent = this.dataset.type;
                    document.getElementById('txn-before').textContent = symbol + this.dataset.before;
                    document.getElementById('txn-amount').textContent = symbol + this.dataset.amount;
                    document.getElementById('txn-charges').textContent = 'Charges: ' + symbol + this.dataset.charges;
                    document.getElementById('txn-after').textContent = symbol + this.dataset.after;
                    document.getElementById('txn-hash').textContent = this.dataset.txhash;
                    document.getElementById('txn-network').textContent = this.dataset.network;
                    document.getElementById('txn-description').textContent = this.dataset.description;
                    document.getElementById('txn-created').textContent = this.dataset.created;
                    document.getElementById('txn-updated').textContent = this.dataset.updated;

                    document.getElementById('txn-payload').textContent = formatJson(this.dataset.payload);
                    document.getElementById('txn-response').textContent = formatJson(this.dataset.response);
                    document.getElementById('txn-webhook').textContent = formatJson(this.dataset.webhook);

                    const status = (this.dataset.status || '').toLowerCase();
                    const badge = document.getElementById('txn-status-badge');
                    badge.textContent = status.charAt(0).toUpperCase() + status.slice(1);
                    badge.className = 'badge ' + (
                        ['successful', 'success', 'completed'].includes(status)
                            ? 'bg-success'
                            : (status === 'pending' ? 'bg-warning text-dark' : 'bg-danger')
                    );

                    new bootstrap.Modal(document.getElementById('transactionDetailModal')).show();
                });
            });
        });
    </script>
@endsection
