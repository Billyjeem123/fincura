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
                                <h1 class="page-title text-dark">Transaction Settings</h1>
                                <p class="text-muted">Configure payment gateways, fees, and transaction rules</p>
                            </div>
                        </div>
                        <div class="col-md-6 py-2 text-end">
                            <a href="{{ route('configure-payment') }}" class="btn btn-sm btn-info mb-2">
                                <i class="uil-wallet"></i> Configure Gateways
                            </a>
                            <a href="{{ route('admin.home') }}" class="btn btn-sm btn-secondary mb-2">
                                <i class="uil-dashboard"></i> Dashboard
                            </a>
                        </div>
                    </div>

                    @php
                        $preferredProvider = strtolower((string) \App\Models\Settings::get('preferred_provider', 'paystack'));
                        $isAutoSweepEnabled = filter_var(\App\Models\Settings::get('should_sweep', 0), FILTER_VALIDATE_BOOLEAN);
                    @endphp

                        <!-- Payment Gateway Status Cards -->
                    <div class="row mb-4">
                        <!-- Paystack Card -->
                        <div class="col-md-3 mb-3 mb-md-0">
                            <div class="card border-0 shadow-sm h-100">
                                <div class="card-body">
                                    <div class="d-flex justify-content-between align-items-center">
                                        <div>
                                            <h5 class="card-title text-primary mb-1">Paystack Gateway</h5>
                                            <p class="text-muted mb-0 small">Online payments & transfers</p>
                                        </div>
                                        <div class="form-check form-switch">
                                            <input class="form-check-input" type="checkbox" id="paystackStatus" {{ $preferredProvider === 'paystack' ? 'checked' : '' }} disabled>
                                            <label class="form-check-label" for="paystackStatus">
                                                <span class="badge {{ $preferredProvider === 'paystack' ? 'bg-success' : 'bg-secondary' }}">
                                                    {{ $preferredProvider === 'paystack' ? 'Active' : 'Inactive' }}
                                                </span>
                                            </label>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Nomba Card -->
                        <div class="col-md-3 mb-3 mb-md-0">
                            <div class="card border-0 shadow-sm h-100">
                                <div class="card-body">
                                    <div class="d-flex justify-content-between align-items-center">
                                        <div>
                                            <h5 class="card-title text-info mb-1">Nomba Gateway</h5>
                                            <p class="text-muted mb-0 small">Virtual accounts & transfers</p>
                                        </div>
                                        <div class="form-check form-switch">
                                            <input class="form-check-input" type="checkbox" id="nombaStatus" {{ $preferredProvider === 'nomba' ? 'checked' : '' }} disabled>
                                            <label class="form-check-label" for="nombaStatus">
                                                <span class="badge {{ $preferredProvider === 'nomba' ? 'bg-success' : 'bg-secondary' }}">
                                                    {{ $preferredProvider === 'nomba' ? 'Active' : 'Inactive' }}
                                                </span>
                                            </label>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- SafeHaven Card -->
                        <div class="col-md-3 mb-3 mb-md-0">
                            <div class="card border-0 shadow-sm h-100">
                                <div class="card-body">
                                    <div class="d-flex justify-content-between align-items-center">
                                        <div>
                                            <h5 class="card-title text-warning mb-1">SafeHaven Gateway</h5>
                                            <p class="text-muted mb-0 small">Virtual accounts & auto-sweep</p>
                                        </div>
                                        <div class="form-check form-switch">
                                            <input class="form-check-input" type="checkbox" id="safehavenStatus" {{ $preferredProvider === 'safehaven' ? 'checked' : '' }} disabled>
                                            <label class="form-check-label" for="safehavenStatus">
                                                <span class="badge {{ $preferredProvider === 'safehaven' ? 'bg-success' : 'bg-secondary' }}">
                                                    {{ $preferredProvider === 'safehaven' ? 'Active' : 'Inactive' }}
                                                </span>
                                            </label>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- 9PSB Card -->
                        <div class="col-md-3">
                            <div class="card border-0 shadow-sm h-100">
                                <div class="card-body">
                                    <div class="d-flex justify-content-between align-items-center">
                                        <div>
                                            <h5 class="card-title text-success mb-1">9PSB Gateway</h5>
                                            <p class="text-muted mb-0 small">Virtual accounts & transfers</p>
                                        </div>
                                        <div class="form-check form-switch">
                                            <input class="form-check-input" type="checkbox" id="ninePsbStatus" {{ $preferredProvider === '9psb' ? 'checked' : '' }} disabled>
                                            <label class="form-check-label" for="ninePsbStatus">
                                                <span class="badge {{ $preferredProvider === '9psb' ? 'bg-success' : 'bg-secondary' }}">
                                                    {{ $preferredProvider === '9psb' ? 'Active' : 'Inactive' }}
                                                </span>
                                            </label>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Transaction Fee Configuration -->
                    <div class="row">
                        <div class="col-lg-6 mb-4">
                            <div class="card border-0 shadow-sm h-100">
                                <div class="card-header bg-light border-0">
                                    <div class="d-flex justify-content-between align-items-center">
                                        <div>
                                            <h4 class="card-title mb-1">
                                                <i class="uil-exchange text-primary me-2"></i>Transfer Fees
                                            </h4>
                                            <p class="text-muted mb-0">Configure fees for money transfers</p>
                                        </div>
                                    </div>
                                </div>
                                <div class="card-body">
                                    <form action="{{ route('save.transfer.fee') }}" method="POST">
                                        @csrf
                                        <div class="alert alert-info border-0 bg-light-info">
                                            <i class="uil-info-circle me-2"></i>
                                            <strong>Note:</strong> Fee takes effect when transaction amount is within the specified range.
                                        </div>

                                        <div id="transferRanges">
                                            <div class="fee-range-item border rounded p-3 mb-3 bg-light">
                                                <div class="d-flex justify-content-between align-items-center mb-3">
                                                    <h6 class="mb-0">Range 1</h6>
                                                    <button type="button" class="btn btn-sm btn-outline-danger">
                                                        <i class="uil-times"></i>
                                                    </button>
                                                </div>

                                                <div class="row">
                                                    <div class="col-md-6 mb-3">
                                                        <label class="form-label">Minimum Amount (₦)</label>
                                                        <input type="number" class="form-control" name="transfer_min[]" placeholder="0" min="0" step="0.01">
                                                    </div>
                                                    <div class="col-md-6 mb-3">
                                                        <label class="form-label">Maximum Amount (₦)</label>
                                                        <input type="number" class="form-control" name="transfer_max[]" placeholder="10000" min="0" step="0.01">
                                                    </div>
                                                </div>

                                                <div class="row">
                                                    <div class="col-md-6 mb-3">
                                                        <label class="form-label">Amount Fee (₦)</label>
                                                        <input type="number" class="form-control" name="transfer_percent[]" placeholder="50 (₦)" min="0" step="0.01">
                                                    </div>

                                                    <div class="col-md-6 mb-3">
                                                        <label class="form-label">Provider</label>
                                                        <input type="text" class="form-control" id="currentProvider" name="provider" value="{{ \App\Models\Settings::get('preferred_provider') }}" readonly>
                                                    </div>

                                                    <input type="hidden" value="transfer" name="type">
                                                </div>
                                            </div>
                                        </div>

                                        <div class="d-grid">
                                            <button type="submit" class="btn btn-success">
                                                <i class="uil-save"></i> Save Transfer Settings
                                            </button>
                                        </div>
                                    </form>
                                </div>
                            </div>
                        </div>

                        <div class="col-lg-6 mb-4">
                            <div class="card border-0 shadow-sm h-100">
                                <div class="card-header bg-light border-0">
                                    <div class="d-flex justify-content-between align-items-center">
                                        <div>
                                            <h4 class="card-title mb-1">
                                                <i class="uil-credit-card text-success me-2"></i>Deposit Fees
                                            </h4>
                                            <p class="text-muted mb-0">Configure fees for wallet deposits</p>
                                        </div>
                                    </div>
                                </div>
                                <div class="card-body">
                                    <form action="{{ route('save.deposit.fee') }}" method="POST">
                                        @csrf
                                        <div class="alert alert-warning border-0 bg-light-warning">
                                            <i class="uil-info-circle me-2"></i>
                                            <strong>Note:</strong> Fee and addon takes effect when transaction amount is within range. Fee is calculated in percentage.
                                        </div>

                                        <div id="depositRanges">
                                            <div class="fee-range-item border rounded p-3 mb-3 bg-light">
                                                <div class="d-flex justify-content-between align-items-center mb-3">
                                                    <h6 class="mb-0">Range 1</h6>
                                                    <button type="button" class="btn btn-sm btn-outline-danger" onclick="removeRange(this)">
                                                        <i class="uil-times"></i>
                                                    </button>
                                                </div>

                                                <div class="row">
                                                    <div class="col-md-12 mb-3">
                                                        <label class="form-label">Amount Range (₦)</label>
                                                        <div class="input-group">
                                                            <input type="number" class="form-control" name="deposit_min[]" placeholder="Min" min="0" step="0.01">
                                                            <span class="input-group-text">to</span>
                                                            <input type="number" class="form-control" name="deposit_max[]" placeholder="Max" min="0" step="0.01">
                                                        </div>
                                                    </div>
                                                </div>

                                                <div class="row">
                                                    <div class="col-md-6 mb-3">
                                                        <label class="form-label">Platform Fee (₦)</label>
                                                        <input type="number" class="form-control" name="deposit_platform_fee[]" placeholder="0.5" min="0" max="100" step="0.01">
                                                        <div class="form-text">Additional platform charge</div>
                                                    </div>

                                                    <div class="col-md-6 mb-3">
                                                        <label class="form-label">Provider</label>
                                                        <input type="text" class="form-control" name="provider" value="{{ \App\Models\Settings::get('preferred_provider') }}" readonly>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>

                                        <div class="d-grid">
                                            <button type="submit" class="btn btn-success">
                                                <i class="uil-save"></i> Save Deposit Settings
                                            </button>
                                        </div>
                                    </form>
                                </div>
                            </div>
                        </div>
                    </div>

                    @if($preferredProvider === 'safehaven')
                        <!-- SafeHaven Settlement & Fund Routing Rules -->
                        <div class="row mb-4">
                            <div class="col-12">
                                <div class="card border-0 shadow-sm">
                                    <div class="card-header bg-light border-0">
                                        <h4 class="card-title mb-1">
                                            <i class="uil-refresh text-warning me-2"></i>SafeHaven Settlement & Fund Routing
                                        </h4>
                                        <p class="text-muted mb-0">Decide whether user deposits automatically pool into one central SafeHaven account or remain inside individual user virtual sub-accounts.</p>
                                    </div>
                                    <div class="card-body">
                                        <form action="{{ route('save.safehaven.sweep') }}" method="POST">
                                            @csrf

                                            <!-- Side-by-Side Comparison Guide for Admins -->
                                            <div class="row g-3 mb-4">
                                                <div class="col-md-6">
                                                    <div class="border rounded p-3 h-100 {{ $isAutoSweepEnabled ? 'border-success bg-light' : 'bg-white' }}" id="guideCardEnabled">
                                                        <div class="d-flex align-items-center mb-2">
                                                            <span class="badge bg-success me-2">MODE 1: ON (1)</span>
                                                            <strong class="text-dark">Centralized Auto-Sweep (Master Pool)</strong>
                                                        </div>
                                                        <ul class="small text-muted mb-0 ps-3">
                                                            <li class="mb-1"><strong>Where money goes:</strong> Every user deposit is immediately swept by SafeHaven into your single <strong>Master Pool Account</strong>.</li>
                                                            <li class="mb-1"><strong>Platform sweep job:</strong> Skipped (<code>skipped_auto_sweep</code>) because SafeHaven handles pooling automatically.</li>
                                                            <li><strong>Admin wallet funding:</strong> Disabled on the platform while pooled settlement is active.</li>
                                                        </ul>
                                                    </div>
                                                </div>

                                                <div class="col-md-6">
                                                    <div class="border rounded p-3 h-100 {{ !$isAutoSweepEnabled ? 'border-warning bg-light' : 'bg-white' }}" id="guideCardDisabled">
                                                        <div class="d-flex align-items-center mb-2">
                                                            <span class="badge bg-secondary me-2">MODE 2: OFF (0)</span>
                                                            <strong class="text-dark">Virtual Sub-Account Mode (Manual Sweep)</strong>
                                                        </div>
                                                        <ul class="small text-muted mb-0 ps-3">
                                                            <li class="mb-1"><strong>Where money goes:</strong> Funds stay inside each user's individual SafeHaven virtual sub-account.</li>
                                                            <li class="mb-1"><strong>Platform sweep job:</strong> Active—service fees and margins are swept automatically to your <strong>Revenue Account</strong>.</li>
                                                            <li><strong>Inward transfer fees:</strong> Covered from your <strong>Fee Absorption Account</strong> so users receive 100% of their deposit.</li>
                                                        </ul>
                                                    </div>
                                                </div>
                                            </div>

                                            <!-- Main Operational Switch & Master Pool Input -->
                                            <div class="row align-items-center mb-4">
                                                <div class="col-md-5 mb-3 mb-md-0">
                                                    <div class="form-check form-switch custom-switch">
                                                        <input class="form-check-input" type="checkbox" role="switch" id="shouldSweepToggle" name="should_sweep" value="1" {{ $isAutoSweepEnabled ? 'checked' : '' }}>
                                                        <label class="form-check-label fw-bold text-dark" for="shouldSweepToggle">
                                                            Centralized Auto-Sweep
                                                            <span id="sweepStateBadge" class="badge ms-1 {{ $isAutoSweepEnabled ? 'bg-success' : 'bg-secondary' }}">
                                                                {{ $isAutoSweepEnabled ? 'ON (1)' : 'OFF (0)' }}
                                                            </span>
                                                        </label>
                                                        <div class="form-text text-muted small mt-1">
                                                            Switch <strong>ON</strong> to route all deposits into the Master Pool Account. Switch <strong>OFF</strong> to keep funds in user virtual sub-accounts.
                                                        </div>
                                                    </div>
                                                </div>

                                                <div class="col-md-7">
                                                    <!-- Master Pool View: Visible ONLY when Auto-Sweep is ON (1) -->
                                                    <div id="masterPoolContainer" class="{{ $isAutoSweepEnabled ? '' : 'd-none' }}">
                                                        <label class="form-label small fw-bold text-dark">
                                                            Master Pool Account Number <span class="text-danger">*</span>
                                                        </label>
                                                        <div class="input-group">
                                                            <span class="input-group-text bg-light border-end-0"><i class="uil-university text-primary"></i></span>
                                                            <input type="text"
                                                                   class="form-control bg-light"
                                                                   name="safehaven_sweep_account"
                                                                   id="masterPoolInput"
                                                                   placeholder="Enter 10-digit SafeHaven NUBAN (e.g., 1234567890)"
                                                                   maxlength="10"
                                                                   pattern="[0-9]{10}"
                                                                   value="{{ \App\Models\Settings::get('safehaven_sweep_account') }}"
                                                                   oninput="this.value = this.value.replace(/[^0-9]/g, '')"
                                                                {{ $isAutoSweepEnabled ? 'required' : '' }}>
                                                        </div>
                                                        <div class="form-text text-info small mt-1">
                                                            All inward customer deposits will settle directly into this central SafeHaven account.
                                                        </div>
                                                    </div>
                                                </div>
                                            </div>

                                            <!-- Sub-Account Revenue & Absorption Area: Visible ONLY when Auto-Sweep is OFF (0) -->
                                            <div id="independentRevenueSection" class="{{ $isAutoSweepEnabled ? 'd-none' : '' }}">
                                                <hr class="border-light my-4">

                                                <div class="row g-3">
                                                    <!-- SafeHaven Revenue Account -->
                                                    <div class="col-md-6">
                                                        <label class="form-label small fw-bold text-danger">
                                                            SafeHaven Revenue / Platform Charges Account <span class="text-danger">*</span>
                                                        </label>
                                                        <div class="input-group">
                                                            <span class="input-group-text bg-light border-end-0"><i class="uil-money-bill text-danger"></i></span>
                                                            <input type="text"
                                                                   class="form-control bg-light"
                                                                   name="safehaven_revenue_account"
                                                                   id="revenueAccountInput"
                                                                   placeholder="Enter 10-digit NUBAN (e.g., 0987654321)"
                                                                   maxlength="10"
                                                                   pattern="[0-9]{10}"
                                                                   value="{{ \App\Models\Settings::get('safehaven_revenue_account') }}"
                                                                   oninput="this.value = this.value.replace(/[^0-9]/g, '')"
                                                                {{ !$isAutoSweepEnabled ? 'required' : '' }}>
                                                        </div>
                                                        <div class="form-text text-muted small mt-1">
                                                            Destination account where platform service charges and transaction commissions are swept from user virtual wallets.
                                                        </div>
                                                    </div>

                                                    <!-- Fee Absorption Master Account -->
                                                    <div class="col-md-6">
                                                        <label class="form-label small fw-bold text-warning">
                                                            Fee Absorption / Master Funding Account <span class="text-danger">*</span>
                                                        </label>
                                                        <div class="input-group">
                                                            <span class="input-group-text bg-light border-end-0"><i class="uil-wallet text-warning"></i></span>
                                                            <input type="text"
                                                                   class="form-control"
                                                                   name="safehaven_fee_absorption_account"
                                                                   id="feeAbsorptionInput"
                                                                   placeholder="Enter 10-digit NUBAN (e.g., 1234567890)"
                                                                   maxlength="10"
                                                                   pattern="[0-9]{10}"
                                                                   value="{{ \App\Models\Settings::get('safehaven_fee_absorption_account') }}"
                                                                   oninput="this.value = this.value.replace(/[^0-9]/g, '')"
                                                                {{ !$isAutoSweepEnabled ? 'required' : '' }}>
                                                        </div>
                                                        <div class="form-text text-muted small mt-2">
                                                            Covers SafeHaven inward transfer charges so users receive 100% of the exact amount they sent.
                                                            <div class="bg-light p-2 rounded mt-1 border">
                                                                <span class="d-block fw-bold text-secondary mb-1" style="font-size: 11px;">SafeHaven Inward Fee Tiers:</span>
                                                                <ul class="list-unstyled mb-0 px-1" style="font-size: 11px;">
                                                                    <li>• ₦1 - ₦1,000 <span class="text-dark fw-bold">→ ₦5</span></li>
                                                                    <li>• ₦1,001 - ₦10,000 <span class="text-dark fw-bold">→ 0.5%</span></li>
                                                                    <li>• ₦10,000+ <span class="text-dark fw-bold">→ ₦50</span></li>
                                                                </ul>
                                                            </div>
                                                        </div>
                                                    </div>
                                                </div>
                                            </div>

                                            <hr class="border-light my-4">

                                            <div class="d-flex justify-content-end">
                                                <button type="submit" class="btn btn-warning px-4 text-white fw-bold">
                                                    <i class="uil-save me-1"></i> Save Settlement Settings
                                                </button>
                                            </div>
                                        </form>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <script>
                            document.addEventListener("DOMContentLoaded", function () {
                                const toggleSwitch = document.getElementById('shouldSweepToggle');
                                const stateBadge = document.getElementById('sweepStateBadge');
                                const masterContainer = document.getElementById('masterPoolContainer');
                                const revenueContainer = document.getElementById('independentRevenueSection');
                                const guideCardEnabled = document.getElementById('guideCardEnabled');
                                const guideCardDisabled = document.getElementById('guideCardDisabled');

                                const masterInput = document.getElementById('masterPoolInput');
                                const revenueInput = document.getElementById('revenueAccountInput');
                                const absorptionInput = document.getElementById('feeAbsorptionInput');

                                if (!toggleSwitch) return;

                                function syncSweepFormState(isEnabled) {
                                    if (isEnabled) {
                                        masterContainer.classList.remove('d-none');
                                        revenueContainer.classList.add('d-none');

                                        stateBadge.textContent = 'ON (1)';
                                        stateBadge.classList.replace('bg-secondary', 'bg-success');

                                        guideCardEnabled.classList.add('border-success', 'bg-light');
                                        guideCardEnabled.classList.remove('bg-white');
                                        guideCardDisabled.classList.remove('border-warning', 'bg-light');
                                        guideCardDisabled.classList.add('bg-white');

                                        masterInput.setAttribute('required', 'required');
                                        if (revenueInput) revenueInput.removeAttribute('required');
                                        if (absorptionInput) absorptionInput.removeAttribute('required');
                                    } else {
                                        masterContainer.classList.add('d-none');
                                        revenueContainer.classList.remove('d-none');

                                        stateBadge.textContent = 'OFF (0)';
                                        stateBadge.classList.replace('bg-success', 'bg-secondary');

                                        guideCardDisabled.classList.add('border-warning', 'bg-light');
                                        guideCardDisabled.classList.remove('bg-white');
                                        guideCardEnabled.classList.remove('border-success', 'bg-light');
                                        guideCardEnabled.classList.add('bg-white');

                                        masterInput.removeAttribute('required');
                                        if (revenueInput) revenueInput.setAttribute('required', 'required');
                                        if (absorptionInput) absorptionInput.setAttribute('required', 'required');
                                    }
                                }

                                toggleSwitch.addEventListener('change', function () {
                                    syncSweepFormState(this.checked);
                                });

                                syncSweepFormState(toggleSwitch.checked);
                            });
                        </script>
                    @endif

                    @if($preferredProvider === 'nomba')
                        <!-- Nomba Virtual Account Provisioning Rules -->
                        <div class="row mb-4">
                            <div class="col-12">
                                <div class="card border-0 shadow-sm">
                                    <div class="card-header bg-light border-0">
                                        <h4 class="card-title mb-1">
                                            <i class="uil-user-check text-success me-2"></i>Nomba Account Generation Settings
                                        </h4>
                                        <p class="text-muted mb-0">Manage automatic virtual account pipeline trigger timings for your users.</p>
                                    </div>
                                    <div class="card-body">
                                        <form action="{{ route('save.nomba.config') }}" method="POST">
                                            @csrf

                                            <div class="row mb-4">
                                                <div class="col-md-8 col-12">
                                                    <label class="form-label small fw-bold text-dark">Virtual Account Generation Trigger Pipeline</label>
                                                    <select class="form-select bg-light" name="nomba_account_trigger">
                                                        <option value="immediate" {{ \App\Models\Settings::get('nomba_account_trigger', 'immediate') === 'immediate' ? 'selected' : '' }}>
                                                            Immediately during Registration
                                                        </option>
                                                        <option value="tier_1" {{ \App\Models\Settings::get('nomba_account_trigger') === 'tier_1' ? 'selected' : '' }}>
                                                            During Tier 1 Verification / KYC Completion (Recommended)
                                                        </option>
                                                    </select>
                                                    <div class="form-text text-muted small mt-1">Specify at which state in the onboarding funnel the engine initiates the Nomba API request.</div>
                                                </div>
                                            </div>

                                            <hr class="border-light my-3">

                                            <div class="d-flex justify-content-end">
                                                <button type="submit" class="btn btn-success px-4 text-white fw-bold">
                                                    <i class="uil-save me-1"></i> Save Nomba Configurations
                                                </button>
                                            </div>
                                        </form>
                                    </div>
                                </div>
                            </div>
                        </div>
                    @endif

                    <!-- Transaction Fees Table -->
                    <div class="row mb-3 bg-white p-3 rounded shadow-sm">
                        <div class="col-12 mb-3">
                            <div class="d-flex justify-content-between align-items-center">
                                <h4 class="mb-0">Transaction Fees</h4>
                                <button type="button" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#addFeeModal">
                                    <i class="uil-plus"></i> Add New Fee
                                </button>
                            </div>
                        </div>

                        <div class="table-responsive">
                            <table id="sms-datatable" class="table table-bordered table-hover w-100 table-centered mb-0">
                                <thead>
                                <tr>
                                    <th>S/N</th>
                                    <th>Provider</th>
                                    <th>Type</th>
                                    <th>Min (₦)</th>
                                    <th>Max (₦)</th>
                                    <th>Fee (₦)</th>
                                    <th>Actions</th>
                                </tr>
                                </thead>
                                <tbody>
                                @forelse($fees as $index => $fee)
                                    <tr>
                                        <td><strong>{{ $fees->firstItem() + $index }}</strong></td>
                                        <td>{{ ucfirst($fee->provider) }}</td>
                                        <td>{{ ucfirst($fee->type) }}</td>
                                        <td>₦{{ number_format($fee->min, 2) }}</td>
                                        <td>₦{{ number_format($fee->max, 2) }}</td>
                                        <td>₦{{ number_format($fee->fee, 2) }}</td>
                                        <td>
                                            <button class="btn btn-sm btn-success edit-fee-btn"
                                                    data-id="{{ $fee->id }}"
                                                    data-provider="{{ $fee->provider }}"
                                                    data-type="{{ $fee->type }}"
                                                    data-min="{{ $fee->min }}"
                                                    data-max="{{ $fee->max }}"
                                                    data-fee="{{ $fee->fee }}"
                                                    data-bs-toggle="modal"
                                                    data-bs-target="#editFeeModal">
                                                Edit
                                            </button>

                                            <form action="{{ route('transaction-fee.destroy', $fee->id) }}" method="POST" style="display: inline;">
                                                @csrf
                                                @method('DELETE')
                                                <button type="submit" class="btn btn-sm btn-danger" onclick="return confirm('Are you sure you want to delete this fee?')">
                                                    Delete
                                                </button>
                                            </form>
                                        </td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="7" class="text-center py-4 text-muted">No transaction fees configured</td>
                                    </tr>
                                @endforelse
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <!-- Add Fee Modal -->
                    <div class="modal fade" id="addFeeModal" tabindex="-1" aria-labelledby="addFeeModalLabel" aria-hidden="true">
                        <div class="modal-dialog">
                            <form method="POST" action="{{ route('transaction-fee.store') }}">
                                @csrf
                                <div class="modal-content">
                                    <div class="modal-header">
                                        <h5 class="modal-title" id="addFeeModalLabel">Add New Transaction Fee</h5>
                                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                                    </div>

                                    <div class="modal-body">
                                        <div class="mb-3">
                                            <label for="add-provider" class="form-label">Provider</label>
                                            <select class="form-control" id="add-provider" name="provider" required>
                                                <option value="">Select Provider</option>
                                                <option value="paystack">Paystack</option>
                                                <option value="nomba">Nomba</option>
                                                <option value="safehaven">SafeHaven</option>
                                                <option value="9psb">9PSB</option>
                                                <option value="system">System</option>
                                            </select>
                                        </div>

                                        <div class="mb-3">
                                            <label for="add-type" class="form-label">Type</label>
                                            <select class="form-control" id="add-type" name="type" required>
                                                <option value="">Select Type</option>
                                                <option value="transfer">Transfer</option>
                                                <option value="deposit">Deposit</option>
                                                <option value="epin_permit">Epin Permit</option>
                                                <option value="physical_card">Physical Naira Card</option>
                                                <option value="virtual_card">Virtual Naira Card</option>
                                            </select>
                                        </div>

                                        <div class="mb-3">
                                            <label for="add-min" class="form-label">Minimum Amount (₦)</label>
                                            <input type="number" step="0.01" class="form-control" id="add-min" name="min" placeholder="0.00" required>
                                        </div>

                                        <div class="mb-3">
                                            <label for="add-max" class="form-label">Maximum Amount (₦)</label>
                                            <input type="number" step="0.01" class="form-control" id="add-max" name="max" placeholder="0.00" required>
                                        </div>

                                        <div class="mb-3">
                                            <label for="add-fee" class="form-label">Fee (₦)</label>
                                            <input type="number" step="0.01" class="form-control" id="add-fee" name="fee" placeholder="0.00" required>
                                        </div>
                                    </div>

                                    <div class="modal-footer">
                                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                                        <button type="submit" class="btn btn-primary">Add Fee</button>
                                    </div>
                                </div>
                            </form>
                        </div>
                    </div>

                    <!-- Edit Fee Modal -->
                    <div class="modal fade" id="editFeeModal" tabindex="-1" aria-labelledby="editFeeModalLabel" aria-hidden="true">
                        <div class="modal-dialog">
                            <form method="POST" action="{{ route('transaction-fee.update') }}">
                                @csrf
                                <input type="hidden" name="id" id="fee-id">

                                <div class="modal-content">
                                    <div class="modal-header">
                                        <h5 class="modal-title" id="editFeeModalLabel">Edit Transaction Fee</h5>
                                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                                    </div>

                                    <div class="modal-body">
                                        <div class="mb-3">
                                            <label for="provider" class="form-label">Provider</label>
                                            <input type="text" class="form-control" id="provider" name="provider" required>
                                        </div>

                                        <div class="mb-3">
                                            <label for="type" class="form-label">Type</label>
                                            <input type="text" class="form-control" id="type" name="type" required>
                                        </div>

                                        <div class="mb-3">
                                            <label for="min" class="form-label">Minimum (₦)</label>
                                            <input type="number" step="0.01" class="form-control" id="min" name="min" required>
                                        </div>

                                        <div class="mb-3">
                                            <label for="max" class="form-label">Maximum (₦)</label>
                                            <input type="number" step="0.01" class="form-control" id="max" name="max" required>
                                        </div>

                                        <div class="mb-3">
                                            <label for="fee" class="form-label">Fee (₦)</label>
                                            <input type="number" step="0.01" class="form-control" id="fee" name="fee" required>
                                        </div>
                                    </div>

                                    <div class="modal-footer">
                                        <button type="submit" class="btn btn-success">Update Fee</button>
                                    </div>
                                </div>
                            </form>
                        </div>
                    </div>

                </div>
            </div>
        </div>
    </div>

    <script>
        document.addEventListener('DOMContentLoaded', function () {
            const editButtons = document.querySelectorAll('.edit-fee-btn');

            editButtons.forEach(button => {
                button.addEventListener('click', function () {
                    document.getElementById('fee-id').value = this.dataset.id;
                    document.getElementById('provider').value = this.dataset.provider;
                    document.getElementById('type').value = this.dataset.type;
                    document.getElementById('min').value = this.dataset.min;
                    document.getElementById('max').value = this.dataset.max;
                    document.getElementById('fee').value = this.dataset.fee;
                });
            });
        });
    </script>

@endsection
