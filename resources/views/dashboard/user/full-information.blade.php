@extends('dashboard.layout.sms')
@section('content')

    @php
        $hasEditErrors = $errors->any();
        $walletAmount = $user->wallet->amount ?? 0;
        $lockedAmount = $user->wallet->locked_amount ?? 0;
        $walletStatus = $user->wallet->status ?? 'inactive';
        $accountLevelLabel = $user->account_level ? ucfirst(str_replace('_', ' ', $user->account_level)) : 'Unassigned';
        $tierSlug = $user->account_level ? str_replace('tier_', '', $user->account_level) : '0';
    @endphp

    <div class="wrapper">
        <div class="content-page sms-page">
            <div class="content">
                <div class="container-fluid">

                    {{-- Alerts --}}
                    @if(session('success'))
                        <div class="alert alert-success alert-dismissible fade show" role="alert">
                            <i class="fas fa-check-circle me-2"></i>{{ session('success') }}
                            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                        </div>
                    @endif

                    @if($errors->any())
                        <div class="alert alert-danger alert-dismissible fade show" role="alert">
                            <strong>Please fix the following errors:</strong>
                            <ul class="mb-0 mt-1">
                                @foreach($errors->all() as $error)
                                    <li>{{ $error }}</li>
                                @endforeach
                            </ul>
                            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                        </div>
                    @endif

                    <!-- Profile Header -->
                    <div class="row align-items-center profile-header g-3">
                        <div class="col-auto">
                            <img src="{{ $user->image ?: 'https://via.placeholder.com/80x80/667eea/ffffff?text=' . strtoupper(substr($user->first_name, 0, 1) . substr($user->last_name, 0, 1)) }}"
                                 alt="Profile" class="avatar-lg">
                        </div>
                        <div class="col">
                            <div class="d-flex flex-wrap align-items-center gap-2 mb-1">
                                <h3 class="mb-0 text-white">{{ $user->first_name }} {{ $user->last_name }}</h3>
                                <span class="badge bg-secondary">{{ '@' . $user->username }}</span>
                                <span class="badge bg-info text-dark">{{ ucfirst($user->role) }}</span>
                            </div>
                            <p class="mb-3 opacity-75 small">{{ $user->email }} &bull; {{ $user->phone }}</p>

                            <div class="row g-2">
                                <div class="col-6 col-md-3">
                                    <div class="stat-pill text-center">
                                        <h5 class="mb-0 text-white">₦{{ number_format($walletAmount, 2) }}</h5>
                                        <small class="opacity-75">Wallet Balance</small>
                                    </div>
                                </div>
                                <div class="col-6 col-md-3">
                                    <div class="stat-pill text-center">
                                        <h5 class="mb-0 text-white">{{ $user->virtual_cards ? '1' : '0' }}</h5>
                                        <small class="opacity-75">Virtual Cards</small>
                                    </div>
                                </div>
                                <div class="col-6 col-md-3">
                                    <div class="stat-pill text-center">
                                        <h5 class="mb-0 text-white">{{ $accountLevelLabel }}</h5>
                                        <small class="opacity-75">Account Level</small>
                                    </div>
                                </div>
                                <div class="col-6 col-md-3">
                                    <div class="stat-pill text-center">
                                        <h5 class="mb-0 {{ $user->is_ban ? 'text-danger' : ($user->is_account_restricted ? 'text-warning' : 'text-success') }}">
                                            {{ $user->is_ban ? 'Banned' : ($user->is_account_restricted ? 'Restricted' : ($user->is_active ? 'Active' : 'Inactive')) }}
                                        </h5>
                                        <small class="opacity-75">Status</small>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <div class="col-12 col-xl-auto d-flex flex-wrap gap-2">
                            <button type="button" class="btn btn-light btn-action"
                                    onclick="document.getElementById('edit-user-tab').click();">
                                <i class="fas fa-user-edit me-1"></i> Edit Details
                            </button>

                            {{-- Restrict/Unrestrict --}}
                            <form action="{{ route('admin.users.toggle-restrict', $user->id) }}" method="POST" class="d-inline">
                                @csrf
                                <button type="submit" class="btn btn-warning btn-action">
                                    <i class="fas fa-ban me-1"></i>
                                    {{ $user->is_account_restricted ? 'Unrestrict' : 'Restrict' }}
                                </button>
                            </form>

                            {{-- Ban/Unban --}}
                            <form action="{{ route('admin.users.toggle-ban', $user->id) }}" method="POST" class="d-inline">
                                @csrf
                                <button type="submit" class="btn btn-danger btn-action">
                                    <i class="fas fa-user-slash me-1"></i>
                                    {{ $user->is_ban ? 'Unban User' : 'Ban User' }}
                                </button>
                            </form>

                            {{-- Soft-Delete User --}}
                            <form action="{{ route('admin.users.soft-delete', $user->id) }}" method="POST" class="d-inline"
                                  onsubmit="return confirm('Soft-delete this user? They will be immediately logged out, blocked from signing in, and moved to Deleted Users (reversible).');">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="btn btn-outline-danger btn-action">
                                    <i class="fas fa-trash-alt me-1"></i> Delete User
                                </button>
                            </form>
                        </div>
                    </div>

                    <!-- Navigation Tabs -->
                    <ul class="nav nav-tabs mb-4" id="profileTabs" role="tablist">
                        <li class="nav-item" role="presentation">
                            <button class="nav-link {{ !$hasEditErrors ? 'active' : '' }}" id="profile-tab"
                                    data-bs-toggle="tab" data-bs-target="#profile" type="button" role="tab">
                                <i class="fas fa-user me-1"></i> Profile Info
                            </button>
                        </li>
                        <li class="nav-item" role="presentation">
                            <button class="nav-link {{ $hasEditErrors ? 'active' : '' }}" id="edit-user-tab"
                                    data-bs-toggle="tab" data-bs-target="#edit-user" type="button" role="tab">
                                <i class="fas fa-user-edit me-1"></i> Edit User
                            </button>
                        </li>
                        <li class="nav-item" role="presentation">
                            <button class="nav-link" id="kyc-tab" data-bs-toggle="tab" data-bs-target="#kyc"
                                    type="button" role="tab">
                                <i class="fas fa-id-card me-1"></i> KYC Details
                            </button>
                        </li>
                        <li class="nav-item" role="presentation">
                            <button class="nav-link" id="wallet-tab" data-bs-toggle="tab" data-bs-target="#wallet"
                                    type="button" role="tab">
                                <i class="fas fa-wallet me-1"></i> Wallet & Cards
                            </button>
                        </li>
                        <li class="nav-item" role="presentation">
                            <button class="nav-link" id="activity-tab" data-bs-toggle="tab" data-bs-target="#activity"
                                    type="button" role="tab">
                                <i class="fas fa-history me-1"></i> Activity Log
                            </button>
                        </li>
                        <li class="nav-item" role="presentation">
                            <button class="nav-link" id="security-tab" data-bs-toggle="tab" data-bs-target="#security"
                                    type="button" role="tab">
                                <i class="fas fa-shield-alt me-1"></i> Security
                            </button>
                        </li>
                    </ul>

                    <!-- Tab Content -->
                    <div class="tab-content" id="profileTabsContent">

                        <!-- 1. Profile Info Tab -->
                        <div class="tab-pane fade {{ !$hasEditErrors ? 'show active' : '' }}" id="profile" role="tabpanel">
                            <div class="row">
                                <div class="col-md-6">
                                    <div class="card">
                                        <div class="card-header d-flex justify-content-between align-items-center">
                                            <h5 class="mb-0">Personal Information</h5>
                                            <button type="button" class="btn btn-sm btn-outline-dark"
                                                    onclick="document.getElementById('edit-user-tab').click();">
                                                <i class="fas fa-edit me-1"></i> Edit
                                            </button>
                                        </div>
                                        <div class="card-body">
                                            <div class="row">
                                                <div class="col-md-6">
                                                    <div class="info-item">
                                                        <div class="info-label">First Name</div>
                                                        <div class="info-value">{{ $user->first_name }}</div>
                                                    </div>
                                                </div>
                                                <div class="col-md-6">
                                                    <div class="info-item">
                                                        <div class="info-label">Last Name</div>
                                                        <div class="info-value">{{ $user->last_name }}</div>
                                                    </div>
                                                </div>
                                                <div class="col-md-6">
                                                    <div class="info-item">
                                                        <div class="info-label">Email</div>
                                                        <div class="info-value">{{ $user->email }}</div>
                                                    </div>
                                                </div>
                                                <div class="col-md-6">
                                                    <div class="info-item">
                                                        <div class="info-label">Phone</div>
                                                        <div class="info-value">{{ $user->phone }}</div>
                                                    </div>
                                                </div>
                                                <div class="col-md-6">
                                                    <div class="info-item">
                                                        <div class="info-label">Username</div>
                                                        <div class="info-value">{{ $user->username }}</div>
                                                    </div>
                                                </div>
                                                <div class="col-md-6">
                                                    <div class="info-item">
                                                        <div class="info-label">Maiden Name</div>
                                                        <div class="info-value">{{ $user->maiden ?? 'N/A' }}</div>
                                                    </div>
                                                </div>
                                                <div class="col-md-4">
                                                    <div class="info-item">
                                                        <div class="info-label">Date of Birth</div>
                                                        <div class="info-value">{{ $user->dob ?? 'N/A' }}</div>
                                                    </div>
                                                </div>
                                                <div class="col-md-4">
                                                    <div class="info-item">
                                                        <div class="info-label">Gender</div>
                                                        <div class="info-value">{{ $user->gender ? ucfirst($user->gender) : 'N/A' }}</div>
                                                    </div>
                                                </div>
                                                <div class="col-md-4">
                                                    <div class="info-item">
                                                        <div class="info-label">Country</div>
                                                        <div class="info-value">{{ $user->country ?? 'N/A' }}</div>
                                                    </div>
                                                </div>
                                                <div class="col-md-6">
                                                    <div class="info-item">
                                                        <div class="info-label">Role</div>
                                                        <div class="info-value">
                                                            <span class="badge bg-primary">{{ ucfirst($user->role) }}</span>
                                                        </div>
                                                    </div>
                                                </div>
                                                <div class="col-md-6">
                                                    <div class="info-item">
                                                        <div class="info-label">Auth Provider</div>
                                                        <div class="info-value">{{ ucfirst($user->account_type) }}</div>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                    </div>

                                    <div class="card">
                                        <div class="card-header">
                                            <h5 class="mb-0">Device Information</h5>
                                        </div>
                                        <div class="card-body">
                                            <div class="device-info">
                                                <i class="fas fa-mobile-alt device-icon"></i>
                                                <div>
                                                    <div class="info-value">{{ strtoupper($user->device_type ?? 'Mobile Device') }}</div>
                                                    <div class="info-label">Primary Device</div>
                                                </div>
                                            </div>
                                            <div class="info-item mb-0 mt-3">
                                                <div class="info-label">Device Token</div>
                                                <div class="info-value">
                                                    <small class="text-muted">
                                                        {{ $user->device_token ? substr($user->device_token, 0, 40) . '...' : 'No token recorded' }}
                                                    </small>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </div>

                                <div class="col-md-6">
                                    <div class="card">
                                        <div class="card-header">
                                            <h5 class="mb-0">Account Status & Compliance</h5>
                                        </div>
                                        <div class="card-body">
                                            <div class="row">
                                                <div class="col-md-6">
                                                    <div class="info-item">
                                                        <div class="info-label">Account Level</div>
                                                        <div class="info-value">
                                                            <span class="tier-badge tier-{{ $tierSlug }}">{{ $accountLevelLabel }}</span>
                                                        </div>
                                                    </div>
                                                </div>
                                                <div class="col-md-6">
                                                    <div class="info-item">
                                                        <div class="info-label">KYC Status / Type</div>
                                                        <div class="info-value">
                                                            <span class="status-badge status-{{ $user->kyc_status }}">{{ ucfirst($user->kyc_status) }}</span>
                                                            <small class="text-muted ms-1">({{ strtoupper($user->kyc_type) }})</small>
                                                        </div>
                                                    </div>
                                                </div>
                                                <div class="col-md-6">
                                                    <div class="info-item">
                                                        <div class="info-label">Account Restricted</div>
                                                        <div class="info-value">
                                                            <span class="badge bg-{{ $user->is_account_restricted ? 'danger' : 'success' }}">
                                                                {{ $user->is_account_restricted ? 'Yes' : 'No' }}
                                                            </span>
                                                            @if($user->is_account_restricted && $user->reason_restriction)
                                                                <div class="small text-muted mt-1">{{ $user->reason_restriction }}</div>
                                                            @endif
                                                        </div>
                                                    </div>
                                                </div>
                                                <div class="col-md-6">
                                                    <div class="info-item">
                                                        <div class="info-label">Account Banned</div>
                                                        <div class="info-value">
                                                            <span class="badge bg-{{ $user->is_ban ? 'danger' : 'success' }}">
                                                                {{ $user->is_ban ? 'Yes' : 'No' }}
                                                            </span>
                                                        </div>
                                                    </div>
                                                </div>
                                                <div class="col-md-6">
                                                    <div class="info-item">
                                                        <div class="info-label">Email Verified</div>
                                                        <div class="info-value">
                                                            <span class="badge bg-{{ $user->email_verified_at ? 'success' : 'warning' }}">
                                                                {{ $user->email_verified_at ? 'Yes' : 'No' }}
                                                            </span>
                                                        </div>
                                                    </div>
                                                </div>
                                                <div class="col-md-6">
                                                    <div class="info-item">
                                                        <div class="info-label">Onboarding Completed</div>
                                                        <div class="info-value">
                                                            <span class="badge bg-{{ $user->has_completed_onboarding ? 'success' : 'secondary' }}">
                                                                {{ $user->has_completed_onboarding ? 'Completed' : 'Pending' }}
                                                            </span>
                                                        </div>
                                                    </div>
                                                </div>
                                                <div class="col-md-6">
                                                    <div class="info-item mb-0">
                                                        <div class="info-label">Referral Code</div>
                                                        <div class="info-value">{{ $user->referral_code ?? 'N/A' }}</div>
                                                    </div>
                                                </div>
                                                <div class="col-md-6">
                                                    <div class="info-item mb-0">
                                                        <div class="info-label">Referral Bonus</div>
                                                        <div class="info-value">₦{{ number_format((float) ($user->referral_bonus ?? 0), 2) }}</div>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                    </div>

                                    <!-- Quick Tier Management -->
                                    <div class="card">
                                        <div class="card-header">
                                            <h5 class="mb-0">Quick Tier Management</h5>
                                        </div>
                                        <div class="card-body">
                                            <form method="POST" action="{{ route('admin.user.update-tier', $user->id) }}">
                                                @csrf
                                                @method('PATCH')
                                                <div class="mb-3">
                                                    <label class="form-label">Change Tier</label>
                                                    <select name="account_level" class="form-select">
                                                        <option value="tier_1" {{ $user->account_level == 'tier_1' ? 'selected' : '' }}>Tier 1</option>
                                                        <option value="tier_2" {{ $user->account_level == 'tier_2' ? 'selected' : '' }}>Tier 2</option>
                                                        <option value="tier_3" {{ $user->account_level == 'tier_3' ? 'selected' : '' }}>Tier 3</option>
                                                    </select>
                                                </div>
                                                <button type="submit" class="btn btn-primary w-100">
                                                    Update Tier
                                                </button>
                                            </form>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>

                        <!-- 2. Edit User Tab (Full CRUD Update Form) -->
                        <div class="tab-pane fade {{ $hasEditErrors ? 'show active' : '' }}" id="edit-user" role="tabpanel">
                            <form action="{{ route('admin.users.update', $user->id) }}" method="POST">
                                @csrf
                                @method('PUT')

                                <div class="row">
                                    <!-- Left Column: Personal, Contact & Referral Data -->
                                    <div class="col-lg-6">
                                        <div class="card">
                                            <div class="card-header">
                                                <h5 class="mb-0">Personal & Contact Details</h5>
                                            </div>
                                            <div class="card-body">
                                                <div class="row g-3">
                                                    <div class="col-md-6">
                                                        <label class="form-label">First Name <span class="text-danger">*</span></label>
                                                        <input type="text" name="first_name" class="form-control"
                                                               value="{{ old('first_name', $user->first_name) }}" required>
                                                    </div>
                                                    <div class="col-md-6">
                                                        <label class="form-label">Last Name <span class="text-danger">*</span></label>
                                                        <input type="text" name="last_name" class="form-control"
                                                               value="{{ old('last_name', $user->last_name) }}" required>
                                                    </div>
                                                    <div class="col-md-6">
                                                        <label class="form-label">Maiden Name</label>
                                                        <input type="text" name="maiden" class="form-control"
                                                               value="{{ old('maiden', $user->maiden) }}">
                                                    </div>
                                                    <div class="col-md-6">
                                                        <label class="form-label">Username <span class="text-danger">*</span></label>
                                                        <input type="text" name="username" class="form-control"
                                                               value="{{ old('username', $user->username) }}" required>
                                                    </div>
                                                    <div class="col-md-6">
                                                        <label class="form-label">Email Address <span class="text-danger">*</span></label>
                                                        <input type="email" name="email" class="form-control"
                                                               value="{{ old('email', $user->email) }}" required>
                                                    </div>
                                                    <div class="col-md-6">
                                                        <label class="form-label">Phone Number <span class="text-danger">*</span></label>
                                                        <input type="text" name="phone" class="form-control"
                                                               value="{{ old('phone', $user->phone) }}" required>
                                                    </div>
                                                    <div class="col-md-4">
                                                        <label class="form-label">Date of Birth</label>
                                                        <input type="date" name="dob" class="form-control"
                                                               value="{{ old('dob', $user->dob) }}">
                                                    </div>
                                                    <div class="col-md-4">
                                                        <label class="form-label">Gender</label>
                                                        <select name="gender" class="form-select">
                                                            <option value="">-- Select --</option>
                                                            <option value="male" {{ old('gender', $user->gender) == 'male' ? 'selected' : '' }}>Male</option>
                                                            <option value="female" {{ old('gender', $user->gender) == 'female' ? 'selected' : '' }}>Female</option>
                                                            <option value="other" {{ old('gender', $user->gender) == 'other' ? 'selected' : '' }}>Other</option>
                                                        </select>
                                                    </div>
                                                    <div class="col-md-4">
                                                        <label class="form-label">Country</label>
                                                        <input type="text" name="country" class="form-control"
                                                               value="{{ old('country', $user->country) }}">
                                                    </div>
                                                    <div class="col-md-6">
                                                        <label class="form-label">Referral Code</label>
                                                        <input type="text" name="referral_code" class="form-control"
                                                               value="{{ old('referral_code', $user->referral_code) }}">
                                                    </div>
                                                    <div class="col-md-6">
                                                        <label class="form-label">Referral Bonus</label>
                                                        <input type="number" step="0.01" name="referral_bonus" class="form-control"
                                                               value="{{ old('referral_bonus', $user->referral_bonus ?? 0) }}">
                                                    </div>
                                                </div>
                                            </div>
                                        </div>

                                        <!-- Optional Credential Override -->
                                        <div class="card">
                                            <div class="card-header">
                                                <h5 class="mb-0">Credential Override <small class="text-muted fw-normal">(Leave blank to keep current)</small></h5>
                                            </div>
                                            <div class="card-body">
                                                <div class="row g-3">
                                                    <div class="col-md-6">
                                                        <label class="form-label">New Login Password</label>
                                                        <input type="password" name="new_password" class="form-control"
                                                               placeholder="Min 8 characters" autocomplete="new-password">
                                                    </div>
                                                    <div class="col-md-6">
                                                        <label class="form-label">New 4-Digit Transaction PIN</label>
                                                        <input type="password" name="new_pin" class="form-control"
                                                               maxlength="4" inputmode="numeric" placeholder="4 digits" autocomplete="new-password">
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                    </div>

                                    <!-- Right Column: Account, Tier, KYC & Flags -->
                                    <div class="col-lg-6">
                                        <div class="card">
                                            <div class="card-header">
                                                <h5 class="mb-0">Account, Tier & Compliance Settings</h5>
                                            </div>
                                            <div class="card-body">
                                                <div class="row g-3">
                                                    <div class="col-md-6">
                                                        <label class="form-label">Role</label>
                                                        <select name="role" class="form-select">
                                                            <option value="user" {{ old('role', $user->role) == 'user' ? 'selected' : '' }}>User</option>
                                                            <option value="merchant" {{ old('role', $user->role) == 'merchant' ? 'selected' : '' }}>Merchant</option>
                                                            <option value="agent" {{ old('role', $user->role) == 'agent' ? 'selected' : '' }}>Agent</option>
                                                        </select>
                                                    </div>
                                                    <div class="col-md-6">
                                                        <label class="form-label">Account Type</label>
                                                        <select name="account_type" class="form-select">
                                                            <option value="local" {{ old('account_type', $user->account_type) == 'local' ? 'selected' : '' }}>Local</option>
                                                            <option value="google" {{ old('account_type', $user->account_type) == 'google' ? 'selected' : '' }}>Google</option>
                                                        </select>
                                                    </div>
                                                    <div class="col-md-4">
                                                        <label class="form-label">Account Level</label>
                                                        <select name="account_level" class="form-select">
                                                            <option value="">None</option>
                                                            <option value="tier_0" {{ old('account_level', $user->account_level) == 'tier_0' ? 'selected' : '' }}>Tier 0</option>
                                                            <option value="tier_1" {{ old('account_level', $user->account_level) == 'tier_1' ? 'selected' : '' }}>Tier 1</option>
                                                            <option value="tier_2" {{ old('account_level', $user->account_level) == 'tier_2' ? 'selected' : '' }}>Tier 2</option>
                                                            <option value="tier_3" {{ old('account_level', $user->account_level) == 'tier_3' ? 'selected' : '' }}>Tier 3</option>
                                                        </select>
                                                    </div>
                                                    <div class="col-md-4">
                                                        <label class="form-label">KYC Status</label>
                                                        <select name="kyc_status" class="form-select">
                                                            <option value="pending" {{ old('kyc_status', $user->kyc_status) == 'pending' ? 'selected' : '' }}>Pending</option>
                                                            <option value="verified" {{ old('kyc_status', $user->kyc_status) == 'verified' ? 'selected' : '' }}>Verified</option>
                                                            <option value="rejected" {{ old('kyc_status', $user->kyc_status) == 'rejected' ? 'selected' : '' }}>Rejected</option>
                                                            <option value="failed" {{ old('kyc_status', $user->kyc_status) == 'failed' ? 'selected' : '' }}>Failed</option>
                                                        </select>
                                                    </div>
                                                    <div class="col-md-4">
                                                        <label class="form-label">KYC Type</label>
                                                        <select name="kyc_type" class="form-select">
                                                            <option value="none" {{ old('kyc_type', $user->kyc_type) == 'none' ? 'selected' : '' }}>None</option>
                                                            <option value="bvn" {{ old('kyc_type', $user->kyc_type) == 'bvn' ? 'selected' : '' }}>BVN</option>
                                                            <option value="nin" {{ old('kyc_type', $user->kyc_type) == 'nin' ? 'selected' : '' }}>NIN</option>
                                                            <option value="drivers_license" {{ old('kyc_type', $user->kyc_type) == 'drivers_license' ? 'selected' : '' }}>Driver's License</option>
                                                            <option value="passport" {{ old('kyc_type', $user->kyc_type) == 'passport' ? 'selected' : '' }}>Passport</option>
                                                        </select>
                                                    </div>


                                                    @if($user->wallet)
                                                        <div class="card">
                                                            <div class="card-header d-flex justify-content-between align-items-center">
                                                                <h5 class="mb-0">Wallet Status & Lock Control</h5>
                                                                <span class="badge bg-{{ $user->wallet->status === 'active' ? 'success' : 'danger' }}">
                Currently: {{ ucfirst($user->wallet->status) }}
            </span>
                                                            </div>
                                                            <div class="card-body">
                                                                @if($user->wallet->status === 'locked')
                                                                    <div class="alert alert-warning py-2 px-3 small mb-3">
                                                                        <i class="fas fa-lock me-1"></i>
                                                                        This wallet is currently <strong>locked</strong>
                                                                        {{ $user->wallet->has_exceeded_limit ? '(triggered by daily/tier limit breach)' : '' }}.
                                                                        Change status to <strong>Active</strong> below to unlock it.
                                                                    </div>
                                                                @endif

                                                                <div class="row g-3 align-items-center">
                                                                    <div class="col-md-6">
                                                                        <label class="form-label">Wallet Status</label>
                                                                        <select name="wallet_status" class="form-select">
                                                                            <option value="active" {{ old('wallet_status', $user->wallet->status) === 'active' ? 'selected' : '' }}>
                                                                                Active (Unlocked)
                                                                            </option>
                                                                            <option value="locked" {{ old('wallet_status', $user->wallet->status) === 'locked' ? 'selected' : '' }}>
                                                                                Locked
                                                                            </option>
                                                                            <option value="suspended" {{ old('wallet_status', $user->wallet->status) === 'suspended' ? 'selected' : '' }}>
                                                                                Suspended
                                                                            </option>
                                                                            <option value="inactive" {{ old('wallet_status', $user->wallet->status) === 'inactive' ? 'selected' : '' }}>
                                                                                Inactive
                                                                            </option>
                                                                        </select>
                                                                    </div>

                                                                    <div class="col-md-6">
                                                                        <div class="form-check form-switch mt-md-4">
                                                                            <input class="form-check-input" type="checkbox" name="has_exceeded_limit" value="1"
                                                                                   id="edit_has_exceeded_limit"
                                                                                {{ old('has_exceeded_limit', $user->wallet->has_exceeded_limit) ? 'checked' : '' }}>
                                                                            <label class="form-check-label" for="edit_has_exceeded_limit">
                                                                                Limit Exceeded Flag
                                                                            </label>
                                                                        </div>
                                                                        <small class="text-muted d-block">Auto-clears when set to Active.</small>
                                                                    </div>
                                                                </div>
                                                            </div>
                                                        </div>
                                                    @endif

                                                    <div class="col-12">
                                                        <label class="form-label">Restriction Reason</label>
                                                        <input type="text" name="reason_restriction" class="form-control"
                                                               placeholder="Reason shown if account is restricted"
                                                               value="{{ old('reason_restriction', $user->reason_restriction) }}">
                                                        @if($user->restriction_date)
                                                            <small class="text-muted">Restricted on: {{ $user->restriction_date }}</small>
                                                        @endif
                                                    </div>

                                                    <div class="col-12"><hr class="my-2"></div>

                                                    <div class="col-md-6">
                                                        <div class="form-check form-switch">
                                                            <input class="form-check-input" type="checkbox" name="is_active" value="1" id="edit_is_active"
                                                                {{ old('is_active', $user->is_active) ? 'checked' : '' }}>
                                                            <label class="form-check-label" for="edit_is_active">Account Active</label>
                                                        </div>
                                                    </div>
                                                    <div class="col-md-6">
                                                        <div class="form-check form-switch">
                                                            <input class="form-check-input" type="checkbox" name="email_verified" value="1" id="edit_email_verified"
                                                                {{ old('email_verified', $user->email_verified_at) ? 'checked' : '' }}>
                                                            <label class="form-check-label" for="edit_email_verified">Email Verified</label>
                                                        </div>
                                                    </div>
                                                    <div class="col-md-6">
                                                        <div class="form-check form-switch">
                                                            <input class="form-check-input" type="checkbox" name="has_completed_onboarding" value="1" id="edit_onboarding"
                                                                {{ old('has_completed_onboarding', $user->has_completed_onboarding) ? 'checked' : '' }}>
                                                            <label class="form-check-label" for="edit_onboarding">Onboarding Completed</label>
                                                        </div>
                                                    </div>
                                                    <div class="col-md-6">
                                                        <div class="form-check form-switch">
                                                            <input class="form-check-input" type="checkbox" name="view" value="1" id="edit_view"
                                                                {{ old('view', $user->view) ? 'checked' : '' }}>
                                                            <label class="form-check-label" for="edit_view">Visible in Directory</label>
                                                        </div>
                                                    </div>
                                                    <div class="col-md-6">
                                                        <div class="form-check form-switch">
                                                            <input class="form-check-input" type="checkbox" name="is_account_restricted" value="1" id="edit_restricted"
                                                                {{ old('is_account_restricted', $user->is_account_restricted) ? 'checked' : '' }}>
                                                            <label class="form-check-label text-warning fw-semibold" for="edit_restricted">Restrict Account</label>
                                                        </div>
                                                    </div>
                                                    <div class="col-md-6">
                                                        <div class="form-check form-switch">
                                                            <input class="form-check-input" type="checkbox" name="is_ban" value="1" id="edit_ban"
                                                                {{ old('is_ban', $user->is_ban) ? 'checked' : '' }}>
                                                            <label class="form-check-label text-danger fw-semibold" for="edit_ban">Ban Account</label>
                                                        </div>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>

                                        <div class="d-flex justify-content-end gap-2 mb-4">
                                            <button type="submit" class="btn btn-dark px-4 py-2">
                                                <i class="fas fa-save me-1"></i> Save All User Changes
                                            </button>
                                        </div>
                                    </div>
                                </div>
                            </form>
                        </div>

                        <!-- 3. KYC Details Tab -->
                        <div class="tab-pane fade" id="kyc" role="tabpanel">
                            <div class="row">
                                <div class="col-md-8">
                                    <div class="card">
                                        <div class="card-header">
                                            <h5 class="mb-0">KYC Information</h5>
                                        </div>
                                        <div class="card-body">
                                            @if($user->kyc)
                                                <div class="row">
                                                    <div class="col-md-6">
                                                        <div class="info-item">
                                                            <div class="info-label">KYC Type</div>
                                                            <div class="info-value">
                                                                <span class="badge bg-info">{{ strtoupper($user->kyc_type) }}</span>
                                                            </div>
                                                        </div>
                                                    </div>
                                                    <div class="col-md-6">
                                                        <div class="info-item">
                                                            <div class="info-label">Status</div>
                                                            <div class="info-value">
                                                                <span class="status-badge status-{{ $user->kyc->status }}">{{ ucfirst($user->kyc->status) }}</span>
                                                            </div>
                                                        </div>
                                                    </div>
                                                    <div class="col-md-6">
                                                        <div class="info-item">
                                                            <div class="info-label">BVN</div>
                                                            <div class="info-value">{{ $user->kyc->bvn ? '***********' . substr($user->kyc->bvn, -2) : 'N/A' }}</div>
                                                        </div>
                                                    </div>
                                                    <div class="col-md-6">
                                                        <div class="info-item">
                                                            <div class="info-label">NIN</div>
                                                            <div class="info-value">{{ $user->kyc->nin ? '***********' . substr($user->kyc->nin, -2) : 'N/A' }}</div>
                                                        </div>
                                                    </div>
                                                    <div class="col-md-6">
                                                        <div class="info-item">
                                                            <div class="info-label">Date of Birth</div>
                                                            <div class="info-value">{{ App\Helpers\Utility::safeDate($user->kyc->dob, 'F j, Y') }}</div>
                                                        </div>
                                                    </div>
                                                    <div class="col-md-6">
                                                        <div class="info-item">
                                                            <div class="info-label">Nationality</div>
                                                            <div class="info-value">{{ $user->kyc->nationality ?? 'N/A' }}</div>
                                                        </div>
                                                    </div>
                                                    <div class="col-md-12">
                                                        <div class="info-item">
                                                            <div class="info-label">Address</div>
                                                            <div class="info-value">{{ $user->kyc->address ?? 'N/A' }}</div>
                                                        </div>
                                                    </div>
                                                    <div class="col-md-6">
                                                        <div class="info-item">
                                                            <div class="info-label">Selfie Confidence</div>
                                                            <div class="info-value">{{ $user->kyc->selfie_confidence ? number_format($user->kyc->selfie_confidence, 2) . '%' : 'N/A' }}</div>
                                                        </div>
                                                    </div>
                                                    <div class="col-md-6">
                                                        <div class="info-item">
                                                            <div class="info-label">Selfie Match</div>
                                                            <div class="info-value">{{ $user->kyc->selfie_match ? number_format($user->kyc->selfie_match, 2) . '%' : 'N/A' }}</div>
                                                        </div>
                                                    </div>
                                                </div>

                                                <div class="mt-4">
                                                    <h6>Documents</h6>
                                                    <div class="row">
                                                        <div class="col-md-4">
                                                            <div class="kyc-document">
                                                                <i class="fas fa-camera fa-2x text-primary mb-2"></i>
                                                                <div class="info-label">Selfie</div>
                                                                <div class="info-value">
                                                                    @if($user->kyc->selfie)
                                                                        <button class="btn btn-sm btn-outline-primary"
                                                                                onclick="viewDocument('{{ asset('storage/' . $user->kyc->selfie) }}')">
                                                                            View
                                                                        </button>
                                                                    @else
                                                                        <span class="text-muted">Not uploaded</span>
                                                                    @endif
                                                                </div>
                                                            </div>
                                                        </div>
                                                        <div class="col-md-4">
                                                            <div class="kyc-document">
                                                                <i class="fas fa-id-card fa-2x text-info mb-2"></i>
                                                                <div class="info-label">ID Document</div>
                                                                <div class="info-value">
                                                                    @if($user->kyc->id_image)
                                                                        <button class="btn btn-sm btn-outline-info"
                                                                                onclick="viewDocument('{{ asset('storage/' . $user->kyc->id_image) }}')">
                                                                            View
                                                                        </button>
                                                                    @else
                                                                        <span class="text-muted">Not uploaded</span>
                                                                    @endif
                                                                </div>
                                                            </div>
                                                        </div>
                                                        <div class="col-md-4">
                                                            <div class="kyc-document">
                                                                <i class="fas fa-file-alt fa-2x text-success mb-2"></i>
                                                                <div class="info-label">Utility Bill</div>
                                                                <div class="info-value">
                                                                    @if($user->kyc->utility_bill)
                                                                        <button class="btn btn-sm btn-outline-success"
                                                                                onclick="viewDocument('{{ asset('storage/' . $user->kyc->utility_bill) }}')">
                                                                            View
                                                                        </button>
                                                                    @else
                                                                        <span class="text-muted">Not uploaded</span>
                                                                    @endif
                                                                </div>
                                                            </div>
                                                        </div>
                                                    </div>
                                                </div>
                                            @else
                                                <div class="text-center py-4">
                                                    <i class="fas fa-id-card fa-3x text-muted mb-3"></i>
                                                    <p class="text-muted">No KYC information available</p>
                                                </div>
                                            @endif
                                        </div>
                                    </div>
                                </div>

                                <div class="col-md-4">
                                    @if($user->kyc)
                                        <div class="card">
                                            <div class="card-header">
                                                <h5 class="mb-0">Driver's License</h5>
                                            </div>
                                            <div class="card-body">
                                                <div class="info-item">
                                                    <div class="info-label">License Number</div>
                                                    <div class="info-value">{{ $user->kyc->dl_licenseNo ?? 'N/A' }}</div>
                                                </div>
                                                <div class="info-item">
                                                    <div class="info-label">Issue Date</div>
                                                    <div class="info-value">{{ App\Helpers\Utility::safeDate($user->kyc->dl_issuedDate) }}</div>
                                                </div>
                                                <div class="info-item">
                                                    <div class="info-label">Expiry Date</div>
                                                    <div class="info-value">{{ App\Helpers\Utility::safeDate($user->kyc->dl_expiryDate) }}</div>
                                                </div>
                                                <div class="info-item">
                                                    <div class="info-label">State of Issue</div>
                                                    <div class="info-value">{{ $user->kyc->dl_stateOfIssue ?? 'N/A' }}</div>
                                                </div>
                                            </div>
                                        </div>

                                        <div class="card">
                                            <div class="card-header">
                                                <h5 class="mb-0">Admin Remarks</h5>
                                            </div>
                                            <div class="card-body">
                                                <p class="text-muted">{{ $user->kyc->admin_remark ?? 'No remarks available' }}</p>
                                            </div>
                                        </div>
                                    @endif
                                </div>
                            </div>
                        </div>

                        <!-- 4. Wallet & Cards Tab -->
                        <div class="tab-pane fade" id="wallet" role="tabpanel">
                            <div class="row">
                                <div class="col-md-6">
                                    <div class="card">
                                        <div class="card-header">
                                            <h5 class="mb-0">Wallet Information</h5>
                                        </div>
                                        <div class="card-body">
                                            <div class="info-item">
                                                <div class="info-label">Available Balance</div>
                                                <div class="info-value">₦{{ number_format($walletAmount, 2) }}</div>
                                            </div>
                                            <div class="info-item">
                                                <div class="info-label">Locked Amount</div>
                                                <div class="info-value">₦{{ number_format($lockedAmount, 2) }}</div>
                                            </div>
                                            <div class="info-item">
                                                <div class="info-label">Wallet Status</div>
                                                <div class="info-value">
                                                    <span class="badge bg-{{ $walletStatus == 'active' ? 'success' : 'warning' }}">
                                                        {{ ucfirst($walletStatus) }}
                                                    </span>
                                                </div>
                                            </div>
                                            <div class="info-item mb-0">
                                                <div class="info-label">Total Balance</div>
                                                <div class="info-value">₦{{ number_format($walletAmount + $lockedAmount, 2) }}</div>
                                            </div>
                                        </div>
                                    </div>

                                    @if($user->usdtWallet)
                                        <div class="card">
                                            <div class="card-header">
                                                <h5 class="mb-0">USDT Account</h5>
                                            </div>
                                            <div class="card-body">
                                                <div class="info-item">
                                                    <div class="info-label">USDT Address</div>
                                                    <div class="info-value">{{ $user->usdtWallet->address }}</div>
                                                </div>
                                                <div class="info-item">
                                                    <div class="info-label">Network</div>
                                                    <div class="info-value">{{ $user->usdtWallet->network }}</div>
                                                </div>
                                                <div class="info-item">
                                                    <div class="info-label">Balance</div>
                                                    <div class="info-value">{{ $user->usdtWallet->balance }}</div>
                                                </div>
                                                <div class="info-item">
                                                    <div class="info-label">Status</div>
                                                    <div class="info-value">{{ $user->usdtWallet->status }}</div>
                                                </div>
                                                <div class="info-item mb-0">
                                                    <div class="info-label">Mode</div>
                                                    <div class="info-value">{{ $user->usdtWallet->mode }}</div>
                                                </div>
                                            </div>
                                        </div>
                                    @endif
                                </div>

                                <div class="col-md-6">
                                    @if($user->virtual_accounts && count($user->virtual_accounts) > 0)
                                        <div class="card">
                                            <div class="card-header">
                                                <h5 class="mb-0">Virtual Accounts</h5>
                                            </div>
                                            <div class="card-body">
                                                @foreach($user->virtual_accounts as $account)
                                                    <div class="mb-3 p-3 border rounded">
                                                        <div class="info-item">
                                                            <div class="info-label">Account Name</div>
                                                            <div class="info-value">{{ $account->account_name }}</div>
                                                        </div>
                                                        <div class="info-item">
                                                            <div class="info-label">Account Number</div>
                                                            <div class="info-value">{{ $account->account_number }}</div>
                                                        </div>
                                                        <div class="info-item">
                                                            <div class="info-label">Bank Name</div>
                                                            <div class="info-value">{{ $account->bank_name }}</div>
                                                        </div>
                                                        <div class="info-item mb-0">
                                                            <div class="info-label">Provider</div>
                                                            <div class="info-value">
                                                                <span class="badge bg-primary">{{ ucfirst($account->provider) }}</span>
                                                            </div>
                                                        </div>
                                                    </div>
                                                @endforeach
                                            </div>
                                        </div>
                                    @endif
                                </div>
                            </div>
                        </div>

                        <!-- 5. Activity Log Tab -->
                        <div class="tab-pane fade" id="activity" role="tabpanel">
                            <div class="card shadow-sm border-0">
                                <div class="card-header bg-white border-bottom">
                                    <h5 class="mb-0 text-primary">Recent Activity</h5>
                                </div>
                                <div class="card-body p-4">
                                    @if($user->activity_logs && count($user->activity_logs) > 0)
                                        <div class="table-responsive" style="max-height: 450px; overflow-y: auto;">
                                            <table id="sms-datatable" class="table table-hover table-striped table-bordered mb-0">
                                                <thead class="table-light text-center">
                                                <tr>
                                                    <th>Action</th>
                                                    <th>Description</th>
                                                    <th>Time</th>
                                                    <th>Type</th>
                                                </tr>
                                                </thead>
                                                <tbody>
                                                @foreach($user->activity_logs as $activity)
                                                    <tr>
                                                        <td><strong>{{ $activity->action ?? 'Activity' }}</strong></td>
                                                        <td>{{ $activity->description ?? 'No description' }}</td>
                                                        <td>{{ $activity->created_at ? $activity->created_at->diffForHumans() : 'Unknown time' }}</td>
                                                        <td class="text-center">
                                                            <span class="badge bg-{{ $activity->type == 'success' ? 'success' : ($activity->type == 'error' ? 'danger' : 'info') }}">
                                                                {{ ucfirst($activity->type ?? 'Info') }}
                                                            </span>
                                                        </td>
                                                    </tr>
                                                @endforeach
                                                </tbody>
                                            </table>
                                        </div>
                                    @else
                                        <div class="text-center py-5">
                                            <i class="fas fa-history fa-3x text-muted mb-3"></i>
                                            <p class="text-muted mb-0">No activity logs available</p>
                                        </div>
                                    @endif
                                </div>
                            </div>
                        </div>

                        <!-- 6. Security Tab -->
                        <div class="tab-pane fade" id="security" role="tabpanel">
                            <div class="row">
                                <div class="col-md-6">
                                    <div class="card">
                                        <div class="card-header">
                                            <h5 class="mb-0">Account Security</h5>
                                        </div>
                                        <div class="card-body">
                                            <div class="d-flex justify-content-between align-items-center">
                                                <div>
                                                    <strong>Last Updated / Activity</strong>
                                                    <p class="mb-0 text-muted">{{ $user->updated_at ? $user->updated_at->diffForHumans() : 'Unknown' }}</p>
                                                    <small>Account Created: {{ $user->created_at ? $user->created_at->format('M j, Y') : 'Unknown' }}</small>
                                                </div>
                                                <span class="badge bg-{{ $user->is_ban ? 'danger' : 'success' }}">
                                                    {{ $user->is_ban ? 'Banned' : 'Active' }}
                                                </span>
                                            </div>
                                        </div>
                                    </div>
                                </div>

                                <div class="col-md-6">
                                    <div class="card">
                                        <div class="card-header">
                                            <h5 class="mb-0">Quick Security Actions</h5>
                                        </div>
                                        <div class="card-body">
                                            <button type="button" class="btn btn-outline-warning btn-sm mb-2 w-100"
                                                    onclick="document.getElementById('edit-user-tab').click();">
                                                <i class="fas fa-key me-1"></i> Reset Password / PIN in Edit Tab
                                            </button>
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

    <style>
        body {
            background-color: #f8f9fa;
        }

        .profile-header {
            background-color: #1a1a1a;
            border-radius: 12px;
            color: #ffffff;
            padding: 1.75rem 2rem;
            margin-bottom: 1.75rem;
            border: 1px solid #333333;
        }

        .stat-pill {
            background: rgba(255, 255, 255, 0.06);
            border: 1px solid rgba(255, 255, 255, 0.1);
            border-radius: 8px;
            padding: 0.65rem 0.5rem;
        }

        .avatar-lg {
            width: 80px;
            height: 80px;
            border-radius: 50%;
            border: 3px solid rgba(255, 255, 255, 0.3);
            object-fit: cover;
        }

        .card {
            border: none;
            border-radius: 10px;
            box-shadow: 0 2px 10px rgba(0, 0, 0, 0.08);
            margin-bottom: 1.5rem;
        }

        .card-header {
            background: white;
            border-bottom: 1px solid #e9ecef;
            padding: 1.15rem 1.5rem;
            border-radius: 10px 10px 0 0 !important;
        }

        .status-badge {
            display: inline-block;
            padding: 0.25rem 0.75rem;
            border-radius: 20px;
            font-size: 0.85rem;
            font-weight: 500;
        }

        .status-verified { background-color: #d4edda; color: #155724; }
        .status-pending  { background-color: #fff3cd; color: #856404; }
        .status-failed,
        .status-rejected { background-color: #f8d7da; color: #721c24; }

        .info-item {
            margin-bottom: 1.25rem;
        }

        .info-label {
            font-size: 0.8rem;
            color: #6c757d;
            margin-bottom: 0.2rem;
            font-weight: 500;
            text-transform: uppercase;
            letter-spacing: 0.3px;
        }

        .info-value {
            font-size: 0.98rem;
            color: #212529;
            font-weight: 600;
        }

        .nav-tabs {
            border-bottom: none;
            gap: 0.4rem;
        }

        .nav-tabs .nav-link {
            border: none;
            border-radius: 20px;
            color: #6c757d;
            font-weight: 500;
            padding: 0.5rem 1.1rem;
            background: #ffffff;
            box-shadow: 0 1px 4px rgba(0, 0, 0, 0.05);
        }

        .nav-tabs .nav-link.active {
            background-color: #1a1a1a;
            color: #ffffff;
        }

        .tier-badge {
            display: inline-block;
            padding: 0.35rem 0.9rem;
            border-radius: 25px;
            font-weight: 600;
            text-transform: uppercase;
            font-size: 0.75rem;
            letter-spacing: 0.5px;
        }

        .tier-0 { background-color: #eceff1; color: #455a64; }
        .tier-1 { background-color: #e3f2fd; color: #1976d2; }
        .tier-2 { background-color: #fff3e0; color: #f57c00; }
        .tier-3 { background-color: #f3e5f5; color: #7b1fa2; }

        .kyc-document {
            border: 1px solid #e9ecef;
            border-radius: 8px;
            padding: 1rem;
            margin-bottom: 1rem;
            background-color: #f8f9fa;
        }

        .device-info {
            display: flex;
            align-items: center;
        }

        .device-icon {
            margin-right: 0.75rem;
            font-size: 1.5rem;
            color: #667eea;
        }
    </style>

@endsection
