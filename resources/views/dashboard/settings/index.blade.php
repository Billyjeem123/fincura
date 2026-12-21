@extends('dashboard.layout.sms')

@section('content')

    <div class="wrapper">

        <div class="content-page">
            <div class="content">

                <!-- Start Content-->
                <div class="container-fluid">

                    <div class="row">
                        <div class="col-12">
                            <div class="page-title-box">
                                <h1 class="page-title text-dark">Settings</h1>
                            </div>
                        </div>
                    </div>


                    <div class="row mb-3">
                        <div class="col-md-8 bg-white p-3 mb-3">
                            <h3 class="text-center text-dark mb-3">Update Details</h3>

                            <!-- Profile Update Form -->
                            <form class="row" action="{{ route('admin.profile.update') }}" method="POST">
                                @csrf

                                <div class="mb-3 col-md-6">
                                    <label for="fullName" class="form-label">Full Name</label>
                                    <input class="form-control py-2 ps-3 text-dark @error('fullName') is-invalid @enderror"
                                           id="fullName" type="text" name="fullName"
                                           value="{{ old('fullName', $admin->first_name ?? '') }}"
                                           placeholder="John Doe">
                                    @error('fullName')
                                    <div class="invalid-feedback">{{ $message }}</div>
                                    @enderror
                                </div>

                                <div class="mb-3 col-md-6">
                                    <label for="email" class="form-label">Email</label>
                                    <input class="form-control py-2 ps-3 text-dark @error('email') is-invalid @enderror"
                                           id="email" type="email" name="email"
                                           value="{{ old('email', $admin->email ?? '') }}"
                                           placeholder="example@gmail.com">
                                    @error('email')
                                    <div class="invalid-feedback">{{ $message }}</div>
                                    @enderror
                                </div>

                                <div class="mb-3 col-md-6">
                                    <label for="companyName" class="form-label">Software Name</label>
                                    <input class="form-control py-2 ps-3 text-dark @error('companyName') is-invalid @enderror"
                                           id="companyName" type="text" name="companyName"
                                           value="{{ old('companyName', $admin->company_name ??  config('app.name'))  }}"
                                           placeholder="ABC">
                                    @error('companyName')
                                    <div class="invalid-feedback">{{ $message }}</div>
                                    @enderror
                                </div>

                                <div class="mb-3 col-md-6">
                                    <label for="phoneNo" class="form-label">Phone Number</label>
                                    <input class="form-control py-2 ps-3 text-dark @error('phoneNo') is-invalid @enderror"
                                           id="phoneNo" type="tel" name="phoneNo"
                                           value="{{ old('phoneNo', $admin->phone ?? '') }}"
                                           placeholder="+234 000 00 000">
                                    @error('phoneNo')
                                    <div class="invalid-feedback">{{ $message }}</div>
                                    @enderror
                                </div>

                                <div class="mb-3 col-md-12 text-center">
                                    <button type="submit" class="btn btn-primary px-4">Save Fields</button>
                                </div>
                            </form><!--Form end-->
                        </div><!--end col-->

                        <div class="col-md-4">
                            <div class="card">
                                <h3 class="card-header text-center text-dark">Change Password</h3>
                                <div class="card-body">

                                    <!-- Password Change Form -->
                                    <form action="{{ route('admin.profile.change-password') }}" method="POST">
                                        @csrf

                                        <div class="mb-3">
                                            <label for="newPass" class="form-label">New Password</label>
                                            <input class="form-control py-2 ps-3 text-dark @error('newPass') is-invalid @enderror"
                                                   id="newPass" type="password" name="newPass"
                                                   placeholder="..........">
                                            @error('newPass')
                                            <div class="invalid-feedback">{{ $message }}</div>
                                            @enderror
                                        </div>

                                        <div class="mb-3">
                                            <label for="confirmPass" class="form-label">Confirm Password</label>
                                            <input class="form-control py-2 ps-3 text-dark @error('confirmPass') is-invalid @enderror"
                                                   id="confirmPass" type="password" name="confirmPass"
                                                   placeholder="..........">
                                            @error('confirmPass')
                                            <div class="invalid-feedback">{{ $message }}</div>
                                            @enderror
                                        </div>

                                        <div class="mb-3 text-center">
                                            <button type="submit" class="btn btn-primary px-4 w-100 py-2">Save Password</button>
                                        </div>
                                    </form>
                                </div>
                            </div>
                        </div><!--end col-->


                        <!-- New Section: Admin Alert & Notification Email Settings -->
                        <div class="col-md-12 mb-3">
                            <div class="card">
                                <h3 class="card-header text-center text-dark">Alert & Notification Email</h3>
                                <div class="card-body">
                                    <form action="{{ route('admin.settings.alert-email') }}" method="POST">
                                        @csrf
                                        <div class="mb-3">
                                            <label for="admin_alert_email" class="form-label">Alert Email Address</label>
                                            <p class="text-muted small">Specify the email address where system complaints, low-balance warnings, security security alerts, or updates will be sent.</p>
                                            <input class="form-control py-2 ps-3 text-dark @error('admin_alert_email') is-invalid @enderror"
                                                   id="admin_alert_email" type="email" name="admin_alert_email"
                                                   value="{{ old('admin_alert_email', \App\Models\Settings::get('admin_alert_email', config('mail.admin_address', ''))) }}"
                                                   placeholder="alerts@yourdomain.com">
                                            @error('admin_alert_email')
                                            <div class="invalid-feedback">{{ $message }}</div>
                                            @enderror
                                        </div>

                                        <div class="text-center">
                                            <button type="submit" class="btn btn-primary px-4 py-2">Save Alert Email</button>
                                        </div>
                                    </form>
                                </div>
                            </div>
                        </div><!--end col-->


                        <div class="col-md-12">
                            <div class="card">
                                <h3 class="card-header text-center text-dark">Two Factor Authentication</h3>

                                <div class="card-body">

                                    <form action="{{ route('admin.settings.2fa') }}" method="POST">
                                        @csrf

                                        <div class="mb-3">
                                            <label class="form-label">Enable Two Factor Authentication</label>

                                            <select name="confirm_2_factor"
                                                    class="form-control @error('confirm_2_factor') is-invalid @enderror">

                                                <option value="1"
                                                    {{ \App\Models\Settings::get('confirm_2_factor', 1) == 1 ? 'selected' : '' }}>
                                                    Activate 2FA
                                                </option>

                                                <option value="0"
                                                    {{ \App\Models\Settings::get('confirm_2_factor', 1) == 0 ? 'selected' : '' }}>
                                                    Deactivate 2FA
                                                </option>

                                            </select>

                                            @error('confirm_2_factor')
                                            <div class="invalid-feedback">{{ $message }}</div>
                                            @enderror
                                        </div>

                                        <div class="text-center">
                                            <button type="submit" class="btn btn-primary w-100 py-2">
                                                Save Settings
                                            </button>
                                        </div>

                                    </form>

                                </div>
                            </div>
                        </div>





                        <div class="col-md-12">
                            <div class="row">

                                {{-- Left Column: General Payment Provider --}}
                                <div class="col-md-6 mb-4">
                                    <div class="card h-100 border-0 shadow-sm">
                                        <div class="card-header bg-white border-bottom py-3">
                                            <h5 class="card-title text-center text-dark font-weight-bold mb-0">
                                                <i class="fas fa-wallet text-primary me-2"></i>Payment Provider
                                            </h5>
                                        </div>
                                        <div class="card-body d-flex flex-column justify-content-between">
                                            <div>
                                                {{-- Show current default payment provider --}}
                                                <div class="alert alert-info text-center py-2 mb-4">
                                                    <small class="d-block text-muted">Active Payment Provider</small>
                                                    <strong class="text-uppercase h6 mb-0">
                                                        {{ \App\Models\Settings::get('preferred_provider', 'Not Set') }}
                                                    </strong>
                                                </div>

                                                <!-- Payment Provider Selection Form -->
                                                <form action="{{ route('user.save-provider') }}" method="POST" id="payment-provider-form">
                                                    @csrf
                                                    <input type="hidden" name="setting_type" value="payment">

                                                    <div class="mb-3">
                                                        <label for="preferred_provider" class="form-label font-weight-bold">Choose Payment Provider</label>
                                                        <select name="preferred_provider" id="preferred_provider" class="form-select form-control">
                                                            <option value="paystack" {{ \App\Models\Settings::get('preferred_provider') === 'paystack' ? 'selected' : '' }}>Paystack</option>
                                                            <option value="nomba" {{ \App\Models\Settings::get('preferred_provider') === 'nomba' ? 'selected' : '' }}>Nomba</option>
                                                            <option value="9psb" {{ \App\Models\Settings::get('preferred_provider') === '9psb' ? 'selected' : '' }}>9PSB</option>
                                                            <option value="safehaven" {{ \App\Models\Settings::get('preferred_provider') === 'safehaven' ? 'selected' : '' }}>Safehaven</option>
                                                            <option value="korapay" {{ \App\Models\Settings::get('preferred_provider') === 'korapay' ? 'selected' : '' }}>Korapay</option>
                                                        </select>
                                                    </div>
                                                </form>
                                            </div>

                                            <button type="submit" form="payment-provider-form" class="btn btn-primary w-100 mt-3">
                                                Save Payment Provider
                                            </button>
                                        </div>
                                    </div>
                                </div>

                                {{-- Right Column: Betting Provider --}}
                                <div class="col-md-6 mb-4">
                                    <div class="card h-100 border-0 shadow-sm">
                                        <div class="card-header bg-white border-bottom py-3">
                                            <h5 class="card-title text-center text-dark font-weight-bold mb-0">
                                                <i class="fas fa-gamepad text-success me-2"></i>Betting Provider
                                            </h5>
                                        </div>
                                        <div class="card-body d-flex flex-column justify-content-between">
                                            <div>
                                                {{-- Show current default betting provider --}}
                                                <div class="alert alert-success text-center py-2 mb-4">
                                                    <small class="d-block text-muted">Active Betting Provider</small>
                                                    <strong class="text-uppercase h6 mb-0">
                                                        {{ \App\Models\Settings::get('preferred_betting_provider', 'ncwallet') }}
                                                    </strong>
                                                </div>

                                                <!-- Betting Provider Selection Form -->
                                                <form action="{{ route('user.save-provider') }}" method="POST" id="betting-provider-form">
                                                    @csrf
                                                    <input type="hidden" name="setting_type" value="betting">

                                                    <div class="mb-3">
                                                        <label for="preferred_betting_provider" class="form-label font-weight-bold">Choose Betting Provider</label>
                                                        <select name="preferred_betting_provider" id="preferred_betting_provider" class="form-select form-control">
                                                            <option value="ncwallet" {{ \App\Models\Settings::get('preferred_betting_provider', 'ncwallet') === 'ncwallet' ? 'selected' : '' }}>NC Wallet</option>
                                                            <option value="redbiller" {{ \App\Models\Settings::get('preferred_betting_provider') === 'redbiller' ? 'selected' : '' }}>Redbiller</option>
                                                            <option value="9psb" {{ \App\Models\Settings::get('preferred_betting_provider') === '9psb' ? 'selected' : '' }}>9PSB</option>
                                                        </select>
                                                    </div>
                                                </form>
                                            </div>

                                            <button type="submit" form="betting-provider-form" class="btn btn-success w-100 mt-3">
                                                Save Betting Provider
                                            </button>
                                        </div>
                                    </div>
                                </div>

                                {{-- New Device Security Policy Card --}}
                                <div class="col-md-12 mb-4">
                                    @php
                                        $ndPolicyEnabled = filter_var(\App\Models\Settings::get('new_device_policy_enabled', false), FILTER_VALIDATE_BOOLEAN);
                                        $ndLimit = \App\Models\Settings::get('new_device_limit', 10000);
                                    @endphp
                                    <div class="card border-0 shadow-sm">
                                        <div class="card-header bg-white border-bottom py-3 d-flex justify-content-between align-items-center">
                                            <h5 class="card-title text-dark font-weight-bold mb-0">
                                                <i class="fas fa-shield-alt text-primary me-2"></i>New Device Security Policy (24-Hour Limit)
                                            </h5>
                                            <span class="badge {{ $ndPolicyEnabled ? 'bg-success' : 'bg-secondary' }}">
                                                {{ $ndPolicyEnabled ? 'ACTIVE' : 'DISABLED' }}
                                            </span>
                                        </div>
                                        <div class="card-body">
                                            <form action="{{ route('admin.settings.new-device-policy') }}" method="POST">
                                                @csrf
                                                <div class="row align-items-end g-3">
                                                    <div class="col-md-5">
                                                        <div class="form-check form-switch">
                                                            <input type="hidden" name="new_device_policy_enabled" value="0">
                                                            <input class="form-check-input" type="checkbox" role="switch"
                                                                   id="new_device_policy_enabled" name="new_device_policy_enabled" value="1"
                                                                   {{ $ndPolicyEnabled ? 'checked' : '' }}>
                                                            <label class="form-check-label fw-semibold" for="new_device_policy_enabled">
                                                                Activate New Device Restriction Policy
                                                            </label>
                                                        </div>
                                                        <small class="text-muted d-block mt-1">
                                                            When enabled, logins from unrecognized devices trigger email verification and cap cumulative NGN spending for 24 hours.
                                                        </small>
                                                    </div>
                                                    <div class="col-md-4">
                                                        <label for="new_device_limit" class="form-label fw-semibold">24-Hour Transaction Limit (₦)</label>
                                                        <input type="number" step="0.01" min="100" name="new_device_limit" id="new_device_limit"
                                                               class="form-control" value="{{ old('new_device_limit', $ndLimit) }}" required>
                                                    </div>
                                                    <div class="col-md-3">
                                                        <button type="submit" class="btn btn-primary w-100">
                                                            Save Device Policy
                                                        </button>
                                                    </div>
                                                </div>
                                            </form>
                                        </div>
                                    </div>
                                </div>

                            </div>
                        </div><!--end col-->

                    </div> <!-- end row -->
                </div>
                <!-- container -->

            </div>


        </div>

    </div>


@endsection
