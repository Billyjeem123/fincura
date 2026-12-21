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
                                <h1 class="page-title text-dark">Account Deletion Management</h1>
                            </div>
                        </div>
                    </div>

                    <!-- Status Summary Cards -->
                    <div class="row mb-4">
                        <div class="col-md-3">
                            <div class="card stats-card border-left-info">
                                <div class="card-body">
                                    <div class="text-xs font-weight-bold text-info text-uppercase mb-1">Total Requests</div>
                                    <div class="h5 mb-0 font-weight-bold text-gray-800">{{ $statusCounts['all'] }}</div>
                                </div>
                            </div>
                        </div>

                        <div class="col-md-3">
                            <div class="card stats-card border-left-warning">
                                <div class="card-body">
                                    <div class="text-xs font-weight-bold text-warning text-uppercase mb-1">Pending</div>
                                    <div class="h5 mb-0 font-weight-bold text-gray-800">{{ $statusCounts['pending'] }}</div>
                                </div>
                            </div>
                        </div>

                        <div class="col-md-3">
                            <div class="card stats-card border-left-success">
                                <div class="card-body">
                                    <div class="text-xs font-weight-bold text-success text-uppercase mb-1">Approved</div>
                                    <div class="h5 mb-0 font-weight-bold text-gray-800">{{ $statusCounts['approved'] }}</div>
                                </div>
                            </div>
                        </div>

                        <div class="col-md-3">
                            <div class="card stats-card border-left-danger">
                                <div class="card-body">
                                    <div class="text-xs font-weight-bold text-danger text-uppercase mb-1">Rejected</div>
                                    <div class="h5 mb-0 font-weight-bold text-gray-800">{{ $statusCounts['rejected'] }}</div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Alerts -->
                    @if(session('success'))
                        <div class="alert alert-success alert-dismissible fade show" role="alert">
                            <i class="uil-check-circle me-2"></i>{{ session('success') }}
                            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                        </div>
                    @endif

                    @if(session('error'))
                        <div class="alert alert-danger alert-dismissible fade show" role="alert">
                            <i class="uil-exclamation-triangle me-2"></i>{{ session('error') }}
                            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                        </div>
                    @endif

                    <!-- Deletion Requests Table -->
                    <div class="row mb-3 bg-white">
                        <div class="table-responsive">
                            <table id="deletion-datatable" class="table table-hover dt-responsive nowrap w-100 table-centered mb-0">
                                <thead class="table-light">
                                <tr>
                                    <th class="fw-bold text-dark border-0 py-3">User</th>
                                    <th class="fw-bold text-dark border-0 py-3">Email</th>
                                    <th class="fw-bold text-dark border-0 py-3">Reason</th>
                                    <th class="fw-bold text-dark border-0 py-3">Status</th>
                                    <th class="fw-bold text-dark border-0 py-3">Requested Date</th>
                                    <th class="fw-bold text-dark border-0 py-3">Processed By</th>
                                    <th class="fw-bold text-dark border-0 py-3 text-end">Action</th>
                                </tr>
                                </thead>
                                <tbody>
                                @forelse($requests as $request)
                                    <tr class="border-bottom">
                                        <td class="align-middle py-3">
                                            <span class="fw-bold text-dark">
                                                {{ $request->user ? $request->user->first_name . ' ' . $request->user->last_name : 'User Deleted' }}
                                            </span>
                                            @if($request->user && $request->user->trashed())
                                                <span class="badge bg-secondary ms-1" style="font-size: 0.65rem;">Deleted</span>
                                            @endif
                                        </td>
                                        <td class="align-middle py-3">
                                            <span class="text-dark">{{ $request->user ? $request->user->email : 'N/A' }}</span>
                                        </td>
                                        <td class="align-middle py-3">
                                            <span class="text-muted">
                                                {{ $request->reason ? Str::limit($request->reason, 30) : 'No reason provided' }}
                                            </span>
                                        </td>
                                        <td class="align-middle py-3">
                                            <span class="badge px-3 py-2 fw-bold
                                                {{ $request->status === 'approved' ? 'bg-success' :
                                                   ($request->status === 'rejected' ? 'bg-danger' : 'bg-warning text-dark') }}">
                                                {{ ucfirst($request->status) }}
                                            </span>
                                        </td>
                                        <td class="align-middle py-3">
                                            <span class="text-muted">
                                                {{ $request->requested_at->format('d/m/Y H:i') }}
                                            </span>
                                        </td>
                                        <td class="align-middle py-3">
                                            <span class="text-muted">
                                                {{ $request->processedBy->name ?? '-' }}
                                            </span>
                                        </td>
                                        <td class="align-middle py-3 text-end">
                                            <button class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#deletionModal{{ $request->id }}">
                                                <i class="uil-eye"></i> View
                                            </button>
                                        </td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="7" class="text-center py-4">
                                            <div class="text-muted">
                                                <i class="uil-inbox" style="font-size: 3rem;"></i>
                                                <p class="mt-2">No deletion requests found</p>
                                            </div>
                                        </td>
                                    </tr>
                                @endforelse
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <!-- Modals for each request -->
                    @foreach($requests as $request)
                        <div class="modal fade" id="deletionModal{{ $request->id }}" tabindex="-1" role="dialog">
                            <div class="modal-dialog modal-lg">
                                <div class="modal-content shadow-lg">
                                    <div class="modal-header bg-danger text-white">
                                        <h4 class="modal-title mb-0">
                                            <i class="uil-trash-alt me-2"></i>
                                            Account Deletion Request Details
                                        </h4>
                                        <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                                    </div>
                                    <div class="modal-body p-4">
                                        <!-- Status Badge -->
                                        <div class="d-flex justify-content-between align-items-center mb-4">
                                            <div>
                                                <span class="badge bg-{{ $request->status === 'approved' ? 'success' : ($request->status === 'rejected' ? 'danger' : 'warning text-dark') }} fs-6">
                                                    {{ ucfirst($request->status) }}
                                                </span>
                                            </div>
                                            <small class="text-muted">
                                                Request ID: #{{ $request->id }}
                                            </small>
                                        </div>

                                        <div class="row g-4">
                                            <!-- User Information -->
                                            <div class="col-12">
                                                <div class="card border-0 bg-light">
                                                    <div class="card-header bg-secondary text-white">
                                                        <h6 class="mb-0"><i class="uil-user me-2"></i>User Information</h6>
                                                    </div>
                                                    <div class="card-body">
                                                        @if($request->user)
                                                            <div class="row g-3">
                                                                <div class="col-md-6">
                                                                    <label class="form-label text-muted small">Full Name</label>
                                                                    <p class="fw-semibold">{{ $request->user->first_name }} {{ $request->user->last_name }}</p>
                                                                </div>
                                                                <div class="col-md-6">
                                                                    <label class="form-label text-muted small">Email</label>
                                                                    <p class="fw-semibold">{{ $request->user->email }}</p>
                                                                </div>
                                                                <div class="col-md-6">
                                                                    <label class="form-label text-muted small">Phone</label>
                                                                    <p class="fw-semibold">{{ $request->user->phone ?? 'N/A' }}</p>
                                                                </div>
                                                                <div class="col-md-6">
                                                                    <label class="form-label text-muted small">User Status</label>
                                                                    <span class="badge bg-{{ $request->user->trashed() ? 'danger' : 'success' }}">
                                                                        {{ $request->user->trashed() ? 'Deleted' : 'Active' }}
                                                                    </span>
                                                                </div>
                                                            </div>
                                                        @else
                                                            <div class="alert alert-warning mb-0">
                                                                <i class="uil-exclamation-triangle me-2"></i>
                                                                User information is no longer available (permanently deleted)
                                                            </div>
                                                        @endif
                                                    </div>
                                                </div>
                                            </div>

                                            <!-- Request Details -->
                                            <div class="col-12">
                                                <div class="card border-0 bg-light">
                                                    <div class="card-header bg-warning text-dark">
                                                        <h6 class="mb-0"><i class="uil-file-info-alt me-2"></i>Request Details</h6>
                                                    </div>
                                                    <div class="card-body">
                                                        <div class="row g-3">
                                                            <div class="col-md-6">
                                                                <label class="form-label text-muted small">Requested Date</label>
                                                                <p class="fw-semibold">{{ $request->requested_at->format('M d, Y H:i A') }}</p>
                                                            </div>
                                                            <div class="col-md-6">
                                                                <label class="form-label text-muted small">Processed Date</label>
                                                                <p class="fw-semibold">{{ $request->processed_at ? $request->processed_at->format('M d, Y H:i A') : 'Not processed yet' }}</p>
                                                            </div>
                                                            <div class="col-12">
                                                                <label class="form-label text-muted small">Deletion Reason</label>
                                                                <p class="fw-semibold">{{ $request->reason ?? 'No reason provided' }}</p>
                                                            </div>
                                                            @if($request->additional_info)
                                                                <div class="col-12">
                                                                    <label class="form-label text-muted small">Additional Information</label>
                                                                    <p class="fw-semibold">{{ $request->additional_info }}</p>
                                                                </div>
                                                            @endif
                                                            @if($request->admin_notes)
                                                                <div class="col-12">
                                                                    <label class="form-label text-muted small">Admin Notes</label>
                                                                    <div class="alert alert-info mb-0">
                                                                        {{ $request->admin_notes }}
                                                                    </div>
                                                                </div>
                                                            @endif
                                                            @if($request->processedBy)
                                                                <div class="col-12">
                                                                    <label class="form-label text-muted small">Processed By</label>
                                                                    <p class="fw-semibold">{{ $request->processedBy->name }}</p>
                                                                </div>
                                                            @endif
                                                        </div>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>

                                        <!-- Action Forms -->
                                        @if($request->status === 'pending')
                                            <div class="row mt-4">
                                                <!-- Approve Form -->
                                                <div class="col-md-6">
                                                    <form action="{{ route('admin.account-deletion.approve', $request->id) }}" method="POST">
                                                        @csrf
                                                        <div class="mb-3">
                                                            <label class="form-label">Admin Notes (Optional)</label>
                                                            <textarea name="admin_notes" class="form-control" rows="3" placeholder="Add any notes about this approval..."></textarea>
                                                        </div>
                                                        <button type="submit" class="btn btn-success w-100" onclick="return confirm('Are you sure you want to approve this deletion request? The user account will be deactivated.')">
                                                            <i class="uil-check me-1"></i> Approve & Deactivate Account
                                                        </button>
                                                    </form>
                                                </div>

                                                <!-- Reject Form -->
                                                <div class="col-md-6">
                                                    <form action="{{ route('admin.account-deletion.reject', $request->id) }}" method="POST">
                                                        @csrf
                                                        <div class="mb-3">
                                                            <label class="form-label">Rejection Reason <span class="text-danger">*</span></label>
                                                            <textarea name="admin_notes" class="form-control" rows="3" placeholder="Provide reason for rejection..." required></textarea>
                                                        </div>
                                                        <button type="submit" class="btn btn-danger w-100" onclick="return confirm('Are you sure you want to reject this deletion request?')">
                                                            <i class="uil-times me-1"></i> Reject Request
                                                        </button>
                                                    </form>
                                                </div>
                                            </div>
                                        @endif

                                        <!-- Permanent Delete (for approved requests) -->
                                        @if($request->status === 'approved' && $request->user && !$request->user->trashed())
                                            <div class="mt-4">
                                                <div class="alert alert-danger">
                                                    <strong>Warning:</strong> The account is approved for deletion but still exists in the system. Use the permanent delete option with extreme caution.
                                                </div>
                                                <form action="{{ route('admin.account-deletion.permanent-delete', $request->id) }}" method="POST">
                                                    @csrf
                                                    @method('DELETE')
                                                    <button type="submit" class="btn btn-danger" onclick="return confirm('⚠️ WARNING: This will PERMANENTLY delete the user account and ALL associated data. This action CANNOT be undone. Are you absolutely sure?')">
                                                        <i class="uil-trash-alt me-1"></i> Permanently Delete User
                                                    </button>
                                                </form>
                                            </div>
                                        @elseif($request->status === 'approved' && $request->user && $request->user->trashed())
                                            <div class="mt-4">
                                                <div class="alert alert-info">
                                                    <i class="uil-info-circle me-2"></i>
                                                    <strong>Account Status:</strong> This user account has been soft deleted and can be restored if needed.
                                                    Use permanent delete only if you're absolutely certain.
                                                </div>
                                                <form action="{{ route('admin.account-deletion.permanent-delete', $request->id) }}" method="POST">
                                                    @csrf
                                                    @method('DELETE')
                                                    <button type="submit" class="btn btn-danger" onclick="return confirm('⚠️ WARNING: This will PERMANENTLY delete the user account and ALL associated data. This action CANNOT be undone. Are you absolutely sure?')">
                                                        <i class="uil-trash-alt me-1"></i> Permanently Delete User (Cannot Be Undone)
                                                    </button>
                                                </form>
                                            </div>
                                        @endif
                                    </div>
                                    <div class="modal-footer bg-light">
                                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                                    </div>
                                </div>
                            </div>
                        </div>
                    @endforeach

                </div>
            </div>
        </div>
    </div>

    <style>
        .stats-card {
            transition: transform 0.2s;
            border-radius: 8px;
        }

        .stats-card:hover {
            transform: translateY(-2px);
        }

        .border-left-primary { border-left: 4px solid #007bff !important; }
        .border-left-warning { border-left: 4px solid #ffc107 !important; }
        .border-left-success { border-left: 4px solid #28a745 !important; }
        .border-left-danger { border-left: 4px solid #dc3545 !important; }
        .border-left-info { border-left: 4px solid #17a2b8 !important; }
        .text-xs { font-size: 0.75rem; }
        .text-gray-800 { color: #5a5c69 !important; }
    </style>

    <script>
        $(document).ready(function() {
            $('#deletion-datatable').DataTable({
                responsive: true,
                order: [[4, 'desc']], // Sort by requested date
                language: {
                    search: "Search requests:",
                    lengthMenu: "Show _MENU_ requests per page",
                }
            });
        });
    </script>

@endsection
