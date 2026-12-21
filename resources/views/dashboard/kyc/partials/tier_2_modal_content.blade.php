<div class="modal-header bg-primary text-white">
    <h4 class="modal-title mb-0">
        <i class="fas fa-id-card me-2"></i>
        Combined KYC Audit (Tier 1 & Tier 2) - {{ $user->first_name }} {{ $user->last_name }}
    </h4>
    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
</div>
<div class="modal-body p-4 bg-white">

    <!-- Header Status Badges -->
    <div class="d-flex justify-content-between align-items-center mb-4">
        <div>
            <span class="badge bg-{{ optional($user->kyc)->status === 'approved' ? 'success' : (optional($user->kyc)->status === 'rejected' ? 'danger' : 'warning') }} fs-6">
                {{ ucfirst(optional($user->kyc)->status ?? 'Pending') }}
            </span>
            <span class="badge bg-success fs-6 ms-1"><i class="fas fa-check-circle me-1"></i>Tier 1 BVN Verified</span>
            <span class="badge bg-info fs-6 ms-1"><i class="fas fa-id-card me-1"></i>Tier 2 Government ID</span>
            <span class="badge bg-dark fs-6 ms-1">{{ optional($user->kyc)->document_type ?? optional($user->kyc)->verification_type ?? 'N/A' }}</span>
        </div>
        <small class="text-muted text-uppercase fw-bold">Ref: {{ optional($user->kyc)->reference_id ?? 'N/A' }}</small>
    </div>

    <!-- Identity Confidence & Screening Scores -->
    <div class="row g-3 mb-4">
        <div class="col-12">
            <div class="card border-0 shadow-sm bg-light">
                <div class="card-body py-3">
                    <div class="row text-center">
                        <div class="col-md-3 border-end">
                            <label class="text-muted small d-block mb-1">Liveness Score</label>
                            <h4 class="mb-0 {{ (optional($user->kyc)->liveness_score >= 50) ? 'text-success' : 'text-danger' }}">
                                {{ optional($user->kyc)->liveness_score ?? '0' }}%
                            </h4>
                        </div>
                        <div class="col-md-3 border-end">
                            <label class="text-muted small d-block mb-1">Facial Match Score</label>
                            <h4 class="mb-0 {{ (optional($user->kyc)->match_score >= 70) ? 'text-success' : 'text-danger' }}">
                                {{ optional($user->kyc)->match_score ?? '0' }}%
                            </h4>
                        </div>
                        <div class="col-md-3 border-end">
                            <label class="text-muted small d-block mb-1">AML Screening</label>
                            <span class="badge {{ optional($user->kyc)->aml_status ? 'bg-success' : 'bg-danger' }} px-3 py-2">
                                {{ optional($user->kyc)->aml_status ? 'CLEAN / PASSED' : 'FLAGGED' }}
                            </span>
                        </div>
                        <div class="col-md-3">
                            <label class="text-muted small d-block mb-1">Watchlist Flag</label>
                            <span class="badge {{ optional($user->kyc)->bv_watch_listed === 'NO' ? 'bg-success' : 'bg-warning text-dark' }} px-3 py-2">
                                {{ optional($user->kyc)->bv_watch_listed ?? 'NO' }}
                            </span>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="row g-3 mb-4">
        <!-- TIER 1 RECORD: BVN / Identity Database -->
        <div class="col-md-6">
            <div class="card h-100 border-0 bg-light">
                <div class="card-header bg-secondary text-white py-2 d-flex justify-content-between align-items-center">
                    <h6 class="mb-0 small"><i class="fas fa-university me-2"></i>Tier 1: Official BVN/NIN Records</h6>
                    <span class="badge bg-light text-dark extra-small">Verified</span>
                </div>
                <div class="card-body">
                    <div class="row g-3">
                        <div class="col-sm-6">
                            <label class="form-label text-muted small mb-0 d-block">BVN / Identity Number</label>
                            <p class="fw-bold text-primary mb-0">{{ optional($user->kyc)->bv_number ?? 'N/A' }}</p>
                        </div>
                        <div class="col-sm-6">
                            <label class="form-label text-muted small mb-0 d-block">Official BVN Name</label>
                            <p class="fw-bold mb-0">
                                {{ optional($user->kyc)->bv_first_name }}
                                {{ optional($user->kyc)->bv_middle_name }}
                                {{ optional($user->kyc)->bv_last_name }}
                            </p>
                        </div>
                        <div class="col-sm-6">
                            <label class="form-label text-muted small mb-0 d-block">Date of Birth</label>
                            <p class="fw-semibold mb-0">{{ optional($user->kyc)->bv_dob ?? 'N/A' }}</p>
                        </div>
                        <div class="col-sm-6">
                            <label class="form-label text-muted small mb-0 d-block">Gender</label>
                            <p class="fw-semibold mb-0">{{ optional($user->kyc)->bv_gender ?? 'N/A' }}</p>
                        </div>
                        <div class="col-sm-6">
                            <label class="form-label text-muted small mb-0 d-block">Phone (BVN Linked)</label>
                            <p class="fw-semibold mb-0">{{ optional($user->kyc)->bv_phone_1 ?? 'N/A' }}</p>
                        </div>
                        <div class="col-sm-6">
                            <label class="form-label text-muted small mb-0 d-block">Enrollment Bank</label>
                            <p class="fw-semibold text-danger mb-0">{{ optional($user->kyc)->bv_enrollment_bank ?? 'N/A' }}</p>
                        </div>
                        <div class="col-12">
                            <label class="form-label text-muted small mb-0 d-block">State / LGA of Origin</label>
                            <p class="fw-semibold small mb-0">
                                {{ optional($user->kyc)->bv_state_of_origin ?? 'N/A' }} / {{ optional($user->kyc)->bv_lga_of_origin ?? 'N/A' }}
                            </p>
                        </div>
                        <div class="col-12">
                            <label class="form-label text-muted small mb-0 d-block">Residential Address (BVN)</label>
                            <p class="fw-semibold small mb-0">{{ optional($user->kyc)->bv_residential_address ?? 'N/A' }}</p>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- TIER 2 RECORD: Government ID Document -->
        <div class="col-md-6">
            <div class="card h-100 border-0 bg-light">
                <div class="card-header bg-dark text-white py-2 d-flex justify-content-between align-items-center">
                    <h6 class="mb-0 small"><i class="fas fa-id-card me-2"></i>Tier 2: Government ID Data</h6>
                    <span class="badge bg-info extra-small">{{ strtoupper(optional($user->kyc)->document_type ?? 'ID') }}</span>
                </div>
                <div class="card-body">
                    <div class="row g-3">
                        <div class="col-sm-6">
                            <label class="form-label text-muted small mb-0 d-block">Document Number</label>
                            <p class="fw-bold text-danger mb-0">{{ optional($user->kyc)->document_number ?? 'N/A' }}</p>
                        </div>
                        <div class="col-sm-6">
                            <label class="form-label text-muted small mb-0 d-block">Name on ID</label>
                            <p class="fw-bold mb-0">
                                {{ optional($user->kyc)->first_name }}
                                {{ optional($user->kyc)->middle_name }}
                                {{ optional($user->kyc)->last_name }}
                            </p>
                        </div>
                        <div class="col-sm-6">
                            <label class="form-label text-muted small mb-0 d-block">DOB (from ID)</label>
                            <p class="fw-semibold mb-0">{{ optional($user->kyc)->dob ?? 'N/A' }}</p>
                        </div>
                        <div class="col-sm-6">
                            <label class="form-label text-muted small mb-0 d-block">Nationality</label>
                            <p class="fw-semibold mb-0">{{ optional($user->kyc)->nationality ?? 'N/A' }}</p>
                        </div>
                        <div class="col-sm-6">
                            <label class="form-label text-muted small mb-0 d-block">IP Address</label>
                            <p class="fw-semibold mb-0">{{ optional($user->kyc)->ip_address ?? 'N/A' }}</p>
                        </div>
                        <div class="col-sm-6">
                            <label class="form-label text-muted small mb-0 d-block">Network Provider (ISP)</label>
                            <p class="fw-semibold mb-0">{{ optional($user->kyc)->isp ?? 'N/A' }}</p>
                        </div>
                        <div class="col-12">
                            <label class="form-label text-muted small mb-0 d-block">Submitted Location (City/Region)</label>
                            <p class="fw-semibold small mb-0">{{ optional($user->kyc)->city ?? 'N/A' }}, {{ optional($user->kyc)->region ?? 'N/A' }}</p>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Uploaded Media Evidence (BVN Image + ID Front + ID Back + Live Selfie) -->
    <div class="row g-3 mb-4">
        <div class="col-12">
            <div class="card border-0 bg-light">
                <div class="card-header bg-info text-white py-2">
                    <h6 class="mb-0 small"><i class="fas fa-images me-2"></i>Uploaded Evidence & Photos</h6>
                </div>
                <div class="card-body">
                    <div class="row text-center g-3">
                        @if(optional($user->kyc)->bv_image_url)
                            <div class="col-md-3">
                                <label class="d-block small text-muted mb-1">BVN Database Photo</label>
                                <img src="{{ optional($user->kyc)->bv_image_url }}" class="img-fluid rounded border shadow-sm mb-2" style="max-height: 180px; object-fit: cover;">
                                <a href="{{ optional($user->kyc)->bv_image_url }}" target="_blank" class="btn btn-xs btn-outline-primary d-block">View Full Size</a>
                            </div>
                        @endif

                        @if(optional($user->kyc)->id_image_url)
                            <div class="col-md-3">
                                <label class="d-block small text-muted mb-1">Govt ID (Front)</label>
                                <img src="{{ optional($user->kyc)->id_image_url }}" class="img-fluid rounded border shadow-sm mb-2" style="max-height: 180px; object-fit: cover;">
                                <a href="{{ optional($user->kyc)->id_image_url }}" target="_blank" class="btn btn-xs btn-outline-primary d-block">View Full Size</a>
                            </div>
                        @endif

                        @if(optional($user->kyc)->id_back_url)
                            <div class="col-md-3">
                                <label class="d-block small text-muted mb-1">Govt ID (Back)</label>
                                <img src="{{ optional($user->kyc)->id_back_url }}" class="img-fluid rounded border shadow-sm mb-2" style="max-height: 180px; object-fit: cover;">
                                <a href="{{ optional($user->kyc)->id_back_url }}" target="_blank" class="btn btn-xs btn-outline-primary d-block">View Full Size</a>
                            </div>
                        @endif

                        @if(optional($user->kyc)->selfie_image)
                            <div class="col-md-3">
                                <label class="d-block small text-muted mb-1">Live Liveness Selfie</label>
                                <img src="{{ optional($user->kyc)->selfie_image }}" class="img-fluid rounded border shadow-sm mb-2" style="max-height: 180px; object-fit: cover;">
                                <a href="{{ optional($user->kyc)->selfie_image }}" target="_blank" class="btn btn-xs btn-outline-primary d-block">View Full Size</a>
                            </div>
                        @endif
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Raw Webhook JSON -->
    <div class="row g-3">
        <div class="col-12">
            <button class="btn btn-sm btn-link text-decoration-none p-0 mb-2" type="button" data-bs-toggle="collapse" data-bs-target="#rawKycData2">
                <i class="fas fa-code me-1"></i> Toggle Raw Webhook JSON Payload
            </button>
            <div class="collapse" id="rawKycData2">
                <pre class="bg-dark text-success p-3 rounded mb-0 small" style="max-height: 250px; overflow-y: auto;">{{ json_encode(optional($user->kyc)->webhook, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) }}</pre>
            </div>
        </div>
    </div>

</div>
<div class="modal-footer bg-light">
    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
</div>
