<div class="modal-header bg-primary text-white">
    <h4 class="modal-title mb-0">
        <i class="fas fa-university me-2"></i>
        BVN Verification Details - {{ $user->kyc->bv_first_name ?? '' }} {{ $user->kyc->bv_last_name ?? '' }}
    </h4>
    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
</div>
<div class="modal-body p-4">
    <div class="d-flex justify-content-between align-items-center mb-4">
        <div>
            <span class="badge bg-success fs-6">Tier 1 (BVN)</span>
            <span class="badge bg-dark fs-6 ms-2">Watchlist: {{ $user->kyc->bv_watch_listed ?? 'NO' }}</span>
        </div>
        <small class="text-muted text-uppercase fw-bold">Ref: {{ $user->kyc->reference_id ?? 'N/A' }}</small>
    </div>

    <div class="row g-4">
        <!-- Personal Info from BVN -->
        <div class="col-md-8">
            <div class="card h-100 border-0 bg-light">
                <div class="card-header bg-secondary text-white py-2">
                    <h6 class="mb-0 small">Official BVN Records</h6>
                </div>
                <div class="card-body">
                    <div class="row g-3">
                        <div class="col-sm-4">
                            <label class="text-muted small mb-0 d-block">BVN Number</label>
                            <p class="fw-bold text-primary">{{ $user->kyc->bv_number ?? 'N/A' }}</p>
                        </div>
                        <div class="col-sm-4">
                            <label class="text-muted small mb-0 d-block">Full Name</label>
                            <p class="fw-bold">{{ $user->kyc->bv_first_name ?? '' }} {{ $user->kyc->bv_middle_name ?? '' }} {{ $user->kyc->bv_last_name ?? '' }}</p>
                        </div>
                        <div class="col-sm-4">
                            <label class="text-muted small mb-0 d-block">Gender / DOB</label>
                            <p class="fw-semibold">{{ $user->kyc->bv_gender ?? 'N/A' }} | {{ $user->kyc->bv_dob ?? 'N/A' }}</p>
                        </div>
                        <div class="col-sm-4">
                            <label class="text-muted small mb-0 d-block">Phone (Primary)</label>
                            <p class="fw-semibold">{{ $user->kyc->bv_phone_1 ?? 'N/A' }}</p>
                        </div>
                        <div class="col-sm-4">
                            <label class="text-muted small mb-0 d-block">Email</label>
                            <p class="fw-semibold">{{ $user->kyc->bv_email ?? 'N/A' }}</p>
                        </div>
                        <div class="col-sm-4">
                            <label class="text-muted small mb-0 d-block">Enrollment Bank</label>
                            <p class="fw-semibold text-danger">{{ $user->kyc->bv_enrollment_bank ?? 'N/A' }}</p>
                        </div>
                        <div class="col-12">
                            <label class="text-muted small mb-0 d-block">Residential Address</label>
                            <p class="fw-semibold small">{{ $user->kyc->bv_residential_address ?? 'N/A' }}</p>
                        </div>
                        <div class="col-sm-6">
                            <label class="text-muted small mb-0 d-block">State / LGA of Origin</label>
                            <p class="fw-semibold">{{ $user->kyc->bv_state_of_origin ?? 'N/A' }} / {{ $user->kyc->bv_lga_of_origin ?? 'N/A' }}</p>
                        </div>
                        <div class="col-sm-6">
                            <label class="text-muted small mb-0 d-block">Nationality</label>
                            <p class="fw-semibold">{{ $user->kyc->bv_nationality ?? 'N/A' }}</p>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- BVN Image -->
        <div class="col-md-4">
            <div class="card h-100 border-0 bg-light text-center">
                <div class="card-header bg-info text-white py-2">
                    <h6 class="mb-0 small">BVN Database Image</h6>
                </div>
                <div class="card-body d-flex flex-column align-items-center justify-content-center">
                    @if(optional($user->kyc)->bv_image_url)
                        <img src="{{ $user->kyc->bv_image_url }}" class="img-fluid rounded border shadow-sm mb-3" style="max-height: 250px;">
                        <a href="{{ $user->kyc->bv_image_url }}" target="_blank" class="btn btn-sm btn-outline-primary">View Full Image</a>
                    @else
                        <div class="text-muted">
                            <i class="fas fa-user-circle fa-5x mb-2"></i>
                            <p>No Image Returned</p>
                        </div>
                    @endif
                </div>
            </div>
        </div>

        <!-- Meta Info -->
        <div class="col-12">
            <div class="card border-0 bg-light">
                <div class="card-body py-2">
                    <div class="row text-center small text-muted">
                        <div class="col-md-3 border-end">IP: {{ $user->kyc->ip_address ?? 'N/A' }}</div>
                        <div class="col-md-3 border-end">ISP: {{ $user->kyc->isp ?? 'N/A' }}</div>
                        <div class="col-md-3 border-end">Match Score: {{ $user->kyc->match_score ?? 0 }}%</div>
                        <div class="col-md-3">Liveness: {{ $user->kyc->liveness_score ?? 0 }}%</div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
<div class="modal-footer bg-light">
    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
</div>
