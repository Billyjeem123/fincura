@extends('dashboard.layout.sms')

@section('content')
    <div class="wrapper">
        <div class="content-page">
            <div class="content">
                <div class="container-fluid">

                    <!-- Header -->
                    <div class="row mb-4">
                        <div class="col-12">
                            <h2 class="text-dark mb-1">Identity Verification (KYC)</h2>
                            <p class="text-muted">Configure your preferred verification methods for account level upgrades.</p>
                        </div>
                    </div>

                    <!-- KYC Tiers Overview Grid -->
                    <div class="row g-4 mb-4">
                        <!-- Tier 1 -->
                        <div class="col-md-4">
                            <div class="card shadow-sm border-0 h-100">
                                <div class="card-body p-4 d-flex flex-column">
                                    <div class="d-flex align-items-center mb-3">
                                        <div class="bg-light-primary text-primary p-2 rounded-3 me-3" style="background: rgba(13, 110, 253, 0.1);">
                                            <i class="ri-shield-user-line fs-3"></i>
                                        </div>
                                        <div>
                                            <h5 class="mb-0 fw-bold">Tier 1</h5>
                                            <small class="text-muted">Basic Verification</small>
                                        </div>
                                    </div>
                                    <p class="text-secondary small flex-grow-1">Identity verification is fully processed through your **Bank Verification Number (BVN)**.</p>
                                    <div class="mt-3">
                                        <span class="badge bg-success-subtle text-success px-3 py-2 rounded-pill w-100 text-center d-block">
                                            <i class="ri-checkbox-circle-line me-1"></i> Configured via BVN
                                        </span>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Tier 2 -->
                        <div class="col-md-4">
                            <div class="card shadow-sm border-0 h-100">
                                <div class="card-body p-4 d-flex flex-column">
                                    <div class="d-flex align-items-center mb-3">
                                        <div class="bg-light-success text-success p-2 rounded-3 me-3" style="background: rgba(25, 135, 84, 0.1);">
                                            <i class="ri-fingerprint-line fs-3"></i>
                                        </div>
                                        <div>
                                            <h5 class="mb-0 fw-bold">Tier 2</h5>
                                            <small class="text-muted">Identity Check</small>
                                        </div>
                                    </div>
                                    <p class="text-secondary small flex-grow-1">Identity verification is fully processed through your **National Identification Number (NIN)**.</p>
                                    <div class="mt-3">
                                        <span class="badge bg-success-subtle text-success px-3 py-2 rounded-pill w-100 text-center d-block">
                                            <i class="ri-checkbox-circle-line me-1"></i> Configured via NIN
                                        </span>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- Tier 3 -->
                        <div class="col-md-4">
                            <div class="card shadow-sm border-2 border-primary h-100" style="border-style: dashed !important;">
                                <div class="card-body p-4 d-flex flex-column">
                                    <div class="d-flex align-items-center mb-3">
                                        <div class="bg-primary text-white p-2 rounded-3 me-3">
                                            <i class="ri-vip-diamond-line fs-3"></i>
                                        </div>
                                        <div>
                                            <h5 class="mb-0 fw-bold">Tier 3</h5>
                                            <small class="text-primary fw-medium">Maximum Access</small>
                                        </div>
                                    </div>
                                    <p class="text-secondary small flex-grow-1">Highest level validation. Select which verification type to execute for this platform layer.</p>
                                    <div class="mt-3">
                                        @php
                                            $currentMode = \App\Models\Settings::get('tier_three_verification_mode');
                                        @endphp

                                        @if($currentMode)
                                            <span class="badge bg-success-subtle text-success px-3 py-2 rounded-pill w-100 text-center d-block text-capitalize">
                        <i class="ri-checkbox-circle-line me-1"></i> Active: {{ $currentMode == 'passport' ? 'International Passport' : 'Address Verification' }}
                    </span>
                                        @else
                                            <span class="badge bg-warning-subtle text-warning px-3 py-2 rounded-pill w-100 text-center d-block">
                        <i class="ri-settings-4-line me-1"></i> Selection Required
                    </span>
                                        @endif
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Tier 3 Mode Selection Form -->
                    <div class="row">
                        <div class="col-12">
                            <div class="card shadow-sm border-0">
                                <div class="card-body p-4">
                                    <h5 class="fw-bold mb-1 text-dark">Select Tier 3 Verification Mode</h5>
                                    <p class="text-muted small mb-4">Choose the primary verification pathway to launch for Tier 3 verification checks.</p>

                                    @php
                                        $savedMode = \App\Models\Settings::get('tier_three_verification_mode');
                                    @endphp

                                    <form action="{{ route('kyc_configuaration_settings') }}" method="POST">
                                        @csrf

                                        <div class="row g-3 mb-4">
                                            <!-- Option 1: International Passport -->
                                            <div class="col-md-6">
                                                <input type="radio"
                                                       class="btn-check"
                                                       name="tier_three_mode"
                                                       id="mode_passport"
                                                       value="passport"
                                                       {{ $savedMode === 'passport' || !$savedMode ? 'checked' : '' }}
                                                       autocomplete="off">
                                                <label class="btn btn-outline-primary w-100 p-4 text-start h-100 d-flex flex-column justify-content-between" for="mode_passport">
                                                    <div class="d-flex justify-content-between align-items-center mb-3">
                                                        <div class="p-2 rounded bg-light">
                                                            <i class="ri-global-line fs-2 text-primary"></i>
                                                        </div>
                                                        @if($savedMode === 'passport' || !$savedMode)
                                                            <i class="ri-checkbox-circle-fill checked-icon fs-4 text-primary"></i>
                                                        @else
                                                            <i class="ri-checkbox-blank-circle-line checked-icon fs-4 text-muted"></i>
                                                        @endif
                                                    </div>
                                                    <div>
                                                        <span class="d-block fw-bold fs-5 mb-1">International Passport</span>
                                                        <span class="small opacity-75 d-block">Launches official passport document identity validations via data check flows.</span>
                                                    </div>
                                                </label>
                                            </div>

                                            <!-- Option 2: Address Verification -->
                                            <div class="col-md-6">
                                                <input type="radio"
                                                       class="btn-check"
                                                       name="tier_three_mode"
                                                       id="mode_address"
                                                       value="address"
                                                       {{ $savedMode === 'address' ? 'checked' : '' }}
                                                       autocomplete="off">
                                                <label class="btn btn-outline-primary w-100 p-4 text-start h-100 d-flex flex-column justify-content-between" for="mode_address">
                                                    <div class="d-flex justify-content-between align-items-center mb-3">
                                                        <div class="p-2 rounded bg-light">
                                                            <i class="ri-map-pin-user-line fs-2 text-primary"></i>
                                                        </div>
                                                        @if($savedMode === 'address')
                                                            <i class="ri-checkbox-circle-fill checked-icon fs-4 text-primary"></i>
                                                        @else
                                                            <i class="ri-checkbox-blank-circle-line checked-icon fs-4 text-muted"></i>
                                                        @endif
                                                    </div>
                                                    <div>
                                                        <span class="d-block fw-bold fs-5 mb-1">Address Verification</span>
                                                        <span class="small opacity-75 d-block">Launches geographical radius check routines alongside utility document matches.</span>
                                                    </div>
                                                </label>
                                            </div>
                                        </div>

                                        <!-- Save / Update Button Alignment -->
                                        <div class="d-flex justify-content-end border-top pt-3">
                                            <button type="submit" class="btn btn-primary px-4 py-2">
                                                <i class="ri-save-3-line me-1"></i> Save Configuration
                                            </button>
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
@endsection
