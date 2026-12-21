<div class="modal-header bg-primary text-white">
    <h4 class="modal-title mb-0">
        <i class="fas fa-user-shield me-2"></i>
        Master KYC Audit (Tier 1, Tier 2 & Tier 3) - {{ $user->first_name }} {{ $user->last_name }}
    </h4>
    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
</div>
<div class="modal-body p-4 bg-white">

    <!-- Header Status & Level Badges -->
    <div class="d-flex justify-content-between align-items-center mb-4">
        <div>
            <span class="badge bg-{{ optional($user->kyc)->status === 'approved' ? 'success' : (optional($user->kyc)->status === 'rejected' ? 'danger' : 'warning') }} fs-6">
                {{ ucfirst(optional($user->kyc)->status ?? 'Pending') }}
            </span>
            <span class="badge bg-success fs-6 ms-1"><i class="fas fa-check-circle me-1"></i>Tier 1 BVN</span>
            <span class="badge bg-info fs-6 ms-1"><i class="fas fa-id-card me-1"></i>Tier 2 Govt ID</span>
            <span class="badge bg-dark fs-6 ms-1"><i class="fas fa-home me-1"></i>Tier 3 Address/Passport</span>
        </div>
        <small class="text-muted text-uppercase fw-bold">Ref: {{ optional($user->kyc)->reference_id ?? 'N/A' }} | Widget: {{ optional($user->kyc)->widget_id ?? 'N/A' }}</small>
    </div>

    <!-- Identity Confidence, AML & Verification Scores -->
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
                            <label class="text-muted small d-block mb-1">Watchlist Status</label>
                            <span class="badge {{ optional($user->kyc)->bv_watch_listed === 'NO' ? 'bg-success' : 'bg-warning text-dark' }} px-3 py-2">
                                {{ optional($user->kyc)->bv_watch_listed ?? 'NO' }}
                            </span>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- 3-COLUMN TIER BREAKDOWN -->
    <div class="row g-3 mb-4">

        <!-- TIER 1: BVN / Identity Database -->
        <div class="col-md-4">
            <div class="card h-100 border-0 bg-light">
                <div class="card-header bg-secondary text-white py-2 d-flex justify-content-between align-items-center">
                    <h6 class="mb-0 small"><i class="fas fa-university me-2"></i>Tier 1: BVN / NIN Data</h6>
                    <span class="badge bg-light text-dark extra-small">Verified</span>
                </div>
                <div class="card-body small">
                    <div class="mb-2">
                        <label class="text-muted d-block mb-0">BVN Number:</label>
                        <strong class="text-primary">{{ optional($user->kyc)->bv_number ?? 'N/A' }}</strong>
                    </div>
                    <div class="mb-2">
                        <label class="text-muted d-block mb-0">BVN Legal Name:</label>
                        <strong>{{ optional($user->kyc)->bv_first_name }} {{ optional($user->kyc)->bv_middle_name }} {{ optional($user->kyc)->bv_last_name }}</strong>
                    </div>
                    <div class="mb-2">
                        <label class="text-muted d-block mb-0">DOB / Gender:</label>
                        <span>{{ optional($user->kyc)->bv_dob ?? 'N/A' }} | {{ optional($user->kyc)->bv_gender ?? 'N/A' }}</span>
                    </div>
                    <div class="mb-2">
                        <label class="text-muted d-block mb-0">Phone (BVN):</label>
                        <span>{{ optional($user->kyc)->bv_phone_1 ?? 'N/A' }}</span>
                    </div>
                    <div class="mb-2">
                        <label class="text-muted d-block mb-0">Bank / Origin:</label>
                        <span class="text-danger fw-semibold">{{ optional($user->kyc)->bv_enrollment_bank ?? 'N/A' }}</span> / {{ optional($user->kyc)->bv_state_of_origin ?? 'N/A' }}
                    </div>
                </div>
            </div>
        </div>

        <!-- TIER 2: Government ID Document -->
        <div class="col-md-4">
            <div class="card h-100 border-0 bg-light">
                <div class="card-header bg-info text-white py-2 d-flex justify-content-between align-items-center">
                    <h6 class="mb-0 small"><i class="fas fa-id-card me-2"></i>Tier 2: Government ID</h6>
                    <span class="badge bg-dark extra-small">{{ strtoupper(optional($user->kyc)->document_type ?? 'ID') }}</span>
                </div>
                <div class="card-body small">
                    <div class="mb-2">
                        <label class="text-muted d-block mb-0">Document Number:</label>
                        <strong class="text-danger">{{ optional($user->kyc)->document_number ?? 'N/A' }}</strong>
                    </div>
                    <div class="mb-2">
                        <label class="text-muted d-block mb-0">Name on ID:</label>
                        <strong>{{ optional($user->kyc)->first_name }} {{ optional($user->kyc)->middle_name }} {{ optional($user->kyc)->last_name }}</strong>
                    </div>
                    <div class="mb-2">
                        <label class="text-muted d-block mb-0">Issued / Expiry:</label>
                        <span>{{ optional($user->kyc)->date_issued ?? 'N/A' }} / {{ optional($user->kyc)->expiry_date ?? 'N/A' }}</span>
                    </div>
                    <div class="mb-2">
                        <label class="text-muted d-block mb-0">Nationality:</label>
                        <span>{{ optional($user->kyc)->nationality ?? 'N/A' }}</span>
                    </div>
                    <div class="mb-2">
                        <label class="text-muted d-block mb-0">Verification Mode:</label>
                        <span>{{ optional($user->kyc)->verification_mode ?? 'N/A' }}</span>
                    </div>
                </div>
            </div>
        </div>

        <!-- TIER 3: Address & Location Intelligence -->
        <div class="col-md-4">
            <div class="card h-100 border-0 bg-light">
                <div class="card-header bg-dark text-white py-2 d-flex justify-content-between align-items-center">
                    <h6 class="mb-0 small"><i class="fas fa-map-marker-alt me-2"></i>Tier 3: Address & Geo</h6>
                    <span class="badge bg-success extra-small">Verified</span>
                </div>
                <div class="card-body small">
                    <div class="mb-2">
                        <label class="text-muted d-block mb-0">Residential Address:</label>
                        <strong>{{ optional($user->kyc)->bv_residential_address ?? optional($user->kyc)->address ?? 'N/A' }}</strong>
                    </div>
                    <div class="mb-2">
                        <label class="text-muted d-block mb-0">City / Region:</label>
                        <span>{{ optional($user->kyc)->city ?? 'N/A' }} / {{ optional($user->kyc)->region_name ?? optional($user->kyc)->region ?? 'N/A' }}</span>
                    </div>
                    <div class="mb-2">
                        <label class="text-muted d-block mb-0">User GPS Coordinates:</label>
                        <span>{{ optional($user->kyc)->user_latitude ?? 'N/A' }}, {{ optional($user->kyc)->user_longitude ?? 'N/A' }}</span>
                    </div>
                    <div class="mb-2">
                        <label class="text-muted d-block mb-0">IP Address & ISP:</label>
                        <span>{{ optional($user->kyc)->ip_address ?? 'N/A' }} ({{ optional($user->kyc)->isp ?? 'N/A' }})</span>
                    </div>
                    <div class="mb-2">
                        <label class="text-muted d-block mb-0">Timezone / AS Number:</label>
                        <span>{{ optional($user->kyc)->timezone ?? 'N/A' }} / AS{{ optional($user->kyc)->as_number ?? 'N/A' }}</span>
                    </div>
                </div>
            </div>
        </div>

    </div>

    <!-- COMPLETE EVIDENCE ASSETS (ALL 5 MEDIA SLOTS) -->
    <div class="row g-3 mb-4">
        <div class="col-12">
            <div class="card border-0 bg-light">
                <div class="card-header bg-primary text-white py-2">
                    <h6 class="mb-0 small"><i class="fas fa-images me-2"></i>Master Verification Evidence & Documents</h6>
                </div>
                <div class="card-body">
                    <div class="row text-center g-2">

                        <!-- 1. BVN Database Photo -->
                        <div class="col-md-2">
                            <label class="d-block extra-small text-muted mb-1">1. BVN Photo</label>
                            @if(optional($user->kyc)->bv_image_url)
                                <a href="{{ optional($user->kyc)->bv_image_url }}" target="_blank">
                                    <img src="{{ optional($user->kyc)->bv_image_url }}" class="img-thumbnail" style="height: 110px; width: 100%; object-fit: cover;">
                                </a>
                            @else <div class="border rounded p-3 extra-small bg-white text-muted">N/A</div> @endif
                        </div>

                        <!-- 2. Govt ID Front -->
                        <div class="col-md-2">
                            <label class="d-block extra-small text-muted mb-1">2. ID Front</label>
                            @if(optional($user->kyc)->id_image_url)
                                <a href="{{ optional($user->kyc)->id_image_url }}" target="_blank">
                                    <img src="{{ optional($user->kyc)->id_image_url }}" class="img-thumbnail" style="height: 110px; width: 100%; object-fit: cover;">
                                </a>
                            @else <div class="border rounded p-3 extra-small bg-white text-muted">N/A</div> @endif
                        </div>

                        <!-- 3. Govt ID Back / House Image -->
                        <div class="col-md-2">
                            <label class="d-block extra-small text-muted mb-1">3. ID Back / House</label>
                            @if(optional($user->kyc)->id_back_url)
                                <a href="{{ optional($user->kyc)->id_back_url }}" target="_blank">
                                    <img src="{{ optional($user->kyc)->id_back_url }}" class="img-thumbnail" style="height: 110px; width: 100%; object-fit: cover;">
                                </a>
                            @else <div class="border rounded p-3 extra-small bg-white text-muted">N/A</div> @endif
                        </div>

                        <!-- 4. Liveness Live Selfie -->
                        <div class="col-md-3">
                            <label class="d-block extra-small text-muted mb-1">4. Live Liveness Selfie</label>
                            @if(optional($user->kyc)->selfie_image)
                                <a href="{{ optional($user->kyc)->selfie_image }}" target="_blank">
                                    <img src="{{ optional($user->kyc)->selfie_image }}" class="img-thumbnail" style="height: 110px; width: 100%; object-fit: cover;">
                                </a>
                            @else <div class="border rounded p-3 extra-small bg-white text-muted">N/A</div> @endif
                        </div>

                        <!-- 5. Utility Bill / Proof of Address -->
                        <div class="col-md-3">
                            <label class="d-block extra-small text-muted mb-1">5. Utility Bill / Proof</label>
                            @if(optional($user->kyc)->utility_bill || optional($user->kyc)->additional_doc_url)
                                <a href="{{ optional($user->kyc)->utility_bill ?? optional($user->kyc)->additional_doc_url }}" target="_blank">
                                    <img src="{{ optional($user->kyc)->utility_bill ?? optional($user->kyc)->additional_doc_url }}" class="img-thumbnail" style="height: 110px; width: 100%; object-fit: cover;">
                                </a>
                            @else <div class="border rounded p-3 extra-small bg-white text-muted">N/A</div> @endif
                        </div>

                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Raw Webhook Payload Viewer -->
    <div class="row g-3">
        <div class="col-12">
            <button class="btn btn-sm btn-link text-decoration-none p-0 mb-2" type="button" data-bs-toggle="collapse" data-bs-target="#rawKycData3">
                <i class="fas fa-code me-1"></i> Toggle Full Webhook JSON Payload
            </button>
            <div class="collapse" id="rawKycData3">
                <pre class="bg-dark text-success p-3 rounded mb-0 small" style="max-height: 250px; overflow-y: auto;">{{ json_encode(optional($user->kyc)->webhook, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) }}</pre>
            </div>
        </div>
    </div>

</div>
<div class="modal-footer bg-light">
    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
</div>
