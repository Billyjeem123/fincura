@extends('dashboard.layout.sms')

@section('content')

    <div class="wrapper">
        <div class="content-page sms-page">
            <div class="content">
                <div class="container-fluid">

                    <!-- Header -->
                    <div class="row mb-4">
                        <div class="col-md-6">
                            <div class="page-title-box">
                                <h1 class="page-title text-dark">User Permission Management</h1>
                                <p class="text-muted">Manage admin users and their permissions</p>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="d-flex justify-content-end">
                                <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#addUserModal">
                                    <i class="fas fa-plus me-2"></i>Add User
                                </button>
                            </div>
                        </div>
                    </div>

                    <!-- Stats Cards -->
                    <div class="row mb-4">
                        <div class="col-xl-3 col-md-6">
                            <div class="card bg-primary text-white mb-4 stats-card">
                                <div class="card-body">
                                    <div class="d-flex justify-content-between">
                                        <div>
                                            <div class="text-xs font-weight-bold text-uppercase mb-1">Total Users</div>
                                            <div class="h5 mb-0">{{ $totalUsers ?? 0 }}</div>
                                        </div>
                                        <div class="col-auto">
                                            <i class="fas fa-users fa-2x text-white-50"></i>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <div class="col-xl-3 col-md-6">
                            <div class="card bg-success text-white mb-4 stats-card">
                                <div class="card-body">
                                    <div class="d-flex justify-content-between">
                                        <div>
                                            <div class="text-xs font-weight-bold text-uppercase mb-1">Active Users</div>
                                            <div class="h5 mb-0">{{ $activeUsers ?? 0 }}</div>
                                        </div>
                                        <div class="col-auto">
                                            <i class="fas fa-user-check fa-2x text-white-50"></i>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <div class="col-xl-3 col-md-6">
                            <div class="card bg-warning text-white mb-4 stats-card">
                                <div class="card-body">
                                    <div class="d-flex justify-content-between">
                                        <div>
                                            <div class="text-xs font-weight-bold text-uppercase mb-1">Pending Users</div>
                                            <div class="h5 mb-0">{{ $pendingUsers ?? 0 }}</div>
                                        </div>
                                        <div class="col-auto">
                                            <i class="fas fa-user-clock fa-2x text-white-50"></i>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <div class="col-xl-3 col-md-6">
                            <div class="card bg-info text-white mb-4 stats-card">
                                <div class="card-body">
                                    <div class="d-flex justify-content-between">
                                        <div>
                                            <div class="text-xs font-weight-bold text-uppercase mb-1">Total Roles</div>
                                            <div class="h5 mb-0">{{ $totalRoles ?? 0 }}</div>
                                        </div>
                                        <div class="col-auto">
                                            <i class="fas fa-shield-alt fa-2x text-white-50"></i>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Users Table -->
                    <div class="card shadow mb-4">
                        <div class="card-header py-3 d-flex justify-content-between align-items-center">
                            <h6 class="m-0 font-weight-bold text-primary">Admin Users</h6>
                            <div class="d-flex align-items-center">
                                <input type="text" class="form-control form-control-sm me-2" placeholder="Search users..." id="searchUsers" style="width: 200px;">
                                <select class="form-select form-select-sm" id="roleFilter" style="width: 150px;">
                                    <option value="">All Roles</option>
                                    @foreach($roles as $role)
                                        <option value="{{ $role->name }}">{{ ucfirst($role->name) }}</option>
                                    @endforeach
                                </select>
                            </div>
                        </div>
                        <div class="card-body">
                            <div class="sms-responsive">
                                <table id="sms-datatable" class="table table-hover dt-responsive nowrap w-100 table-centered mb-0">
                                    <thead class="table-light">
                                    <tr>
                                        <th class="text-start">User</th>
                                        <th class="text-start">Role</th>
                                        <th class="text-start">Status</th>
                                        <th class="text-start">View Activity Logs</th>
                                        <th class="text-start">Actions</th>
                                    </tr>
                                    </thead>
                                    <tbody>
                                    @foreach($admins as $admin)
                                        <tr>
                                            <td class="text-start">
                                                <div class="d-flex align-items-center">
                                                    <div class="avatar-sm me-3">
                                                        <div class="avatar-title bg-primary rounded-circle">
                                                            {{ strtoupper(substr($admin->first_name, 0, 1)) }}
                                                        </div>
                                                    </div>
                                                    <div>
                                                        <div class="fw-bold">{{ $admin->first_name }}</div>
                                                        <div class="text-muted small">{{ $admin->email }}</div>
                                                    </div>
                                                </div>
                                            </td>
                                            <td class="text-start">
                                                <span class="badge bg-primary">{{ ucfirst($admin->role ?? 'Admin') }}</span>
                                            </td>
                                            <td class="text-start">
                                                <span class="badge bg-{{ $admin->status === 'active' ? 'success' : 'warning' }}">
                                                    {{ ucfirst($admin->status ?? 'active') }}
                                                </span>
                                            </td>

                                            <td class="text-start">
                                                <a href="{{ route('admins.activity.logs', $admin->id) }}"
                                                   class="btn btn-sm btn-outline-primary">
                                                    View Log
                                                </a>
                                            </td>

                                            <td class="text-start">
                                                <div class="btn-group" role="group">

                                                    <button class="btn btn-sm btn-outline-info"
                                                            onclick="viewPermissions({{ $admin->id }}, '{{ $admin->first_name }}')"
                                                            data-bs-toggle="modal"
                                                            data-bs-target="#viewPermissionModal">
                                                        View Permissions
                                                    </button>


                                                    <button class="btn btn-sm btn-outline-primary"
                                                            data-bs-toggle="modal"
                                                            data-bs-target="#assignPermissionModal"
                                                            onclick="editUser({{ $admin->id }}, '{{ $admin->first_name }}', '{{ $admin->email }}', '{{ $admin->role }}', '{{ $admin->permissions }}')">
                                                        Assign
                                                    </button>
                                                    <form action="{{ route('admins.delete', $admin->id) }}" method="POST" style="display:inline-block;" onsubmit="return confirm('Are you sure you want to delete this user?');">
                                                        @csrf
                                                        @method('DELETE')
                                                        <button type="submit" class="btn btn-sm btn-outline-danger">
                                                            Delete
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

                    <!-- Add User Modal -->
                    <div class="modal fade" id="addUserModal" tabindex="-1" aria-labelledby="addUserModalLabel" aria-hidden="true">
                        <div class="modal-dialog">
                            <div class="modal-content">
                                <div class="modal-header bg-primary text-white">
                                    <h5 class="modal-title">Add New Admin User</h5>
                                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                                </div>
                                <div class="modal-body">
                                    <form action="{{ route('admin.users.store') }}" method="POST">
                                        @csrf
                                        <div class="mb-3">
                                            <label class="form-label fw-bold">Name <span class="text-danger">*</span></label>
                                            <input type="text" name="first_name" class="form-control" placeholder="Enter full name" required>
                                        </div>

                                        <div class="mb-3">
                                            <label class="form-label fw-bold">Email <span class="text-danger">*</span></label>
                                            <input type="email" name="email" class="form-control" placeholder="Enter email address" required>
                                        </div>

                                        <div class="mb-3">
                                            <label class="form-label fw-bold">Password <span class="text-danger">*</span></label>
                                            <input type="password" name="password" class="form-control" placeholder="Enter password" required>
                                        </div>

                                        <div class="mb-3">
                                            <label class="form-label fw-bold">Role <span class="text-danger">*</span></label>
                                            <select name="role" class="form-select" required>
                                                <option value="">Select Role</option>
                                                @foreach($roles as $role)
                                                    <option value="{{ $role->name }}">{{ ucfirst($role->name) }}</option>
                                                @endforeach
                                            </select>
                                        </div>

                                        <div class="d-flex gap-2">
                                            <button type="submit" class="btn btn-primary flex-fill">
                                                <i class="fas fa-save me-2"></i>Create User
                                            </button>
                                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                                        </div>
                                    </form>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Assign Permission Modal -->
                    <div class="modal fade" id="assignPermissionModal" tabindex="-1" aria-labelledby="assignPermissionModalLabel" aria-hidden="true">
                        <div class="modal-dialog modal-xl">
                            <div class="modal-content">
                                <div class="modal-header bg-success text-white">
                                    <h5 class="modal-title" id="assignPermissionModalLabel">
                                        <i class="fas fa-shield-alt me-2"></i>Manage User Permissions
                                    </h5>
                                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                                </div>
                                <div class="modal-body">
                                    <form id="permissionForm" action="{{ route('admin.users.permissions.update') }}" method="POST">
                                        @csrf
                                        <input type="hidden" name="user_id" id="editUserId">

                                        <div class="row mb-3">
                                            <div class="col-md-6">
                                                <label class="form-label fw-bold">User</label>
                                                <input type="text" id="editUserName" class="form-control" readonly>
                                            </div>
                                            <div class="col-md-6">
                                                <label class="form-label fw-bold">Email</label>
                                                <input type="email" id="editUserEmail" class="form-control" readonly>
                                            </div>
                                        </div>

                                        <div class="mb-3">
                                            <label class="form-label fw-bold">Role</label>
                                            <select name="role" id="editUserRole" class="form-select">
                                                @foreach($roles as $role)
                                                    <option value="{{ $role->name }}">{{ ucfirst($role->name) }}</option>
                                                @endforeach
                                            </select>
                                        </div>

                                        <div class="mb-3">
                                            <label class="form-label fw-bold">Permissions</label>

                                            <div class="row">

                                                <!-- 1. Dashboard & Core -->
                                                <div class="col-md-4">
                                                    <div class="border rounded p-3 mb-3">
                                                        <h6 class="text-primary mb-2">
                                                            <i class="uil-home-alt me-1"></i>Core & Analytics
                                                        </h6>
                                                        <div class="form-check mb-1">
                                                            <input class="form-check-input" type="checkbox" name="permissions[]" value="view transaction analytics">
                                                            <label class="form-check-label">Transaction Analytics</label>
                                                        </div>
                                                        <div class="form-check mb-1">
                                                            <input class="form-check-input" type="checkbox" name="permissions[]" value="manage settings">
                                                            <label class="form-check-label">Manage Settings</label>
                                                        </div>
                                                        <div class="form-check mb-1">
                                                            <input class="form-check-input" type="checkbox" name="permissions[]" value="view notifications">
                                                            <label class="form-check-label">View Notifications</label>
                                                        </div>
                                                    </div>
                                                </div>

                                                <!-- 2. User & Access Management -->
                                                <div class="col-md-4">
                                                    <div class="border rounded p-3 mb-3">
                                                        <h6 class="text-success mb-2">
                                                            <i class="uil-users-alt me-1"></i>User & Access
                                                        </h6>
                                                        <div class="form-check mb-1">
                                                            <input class="form-check-input" type="checkbox" name="permissions[]" value="view all users">
                                                            <label class="form-check-label">View All Users</label>
                                                        </div>
                                                        <div class="form-check mb-1">
                                                            <input class="form-check-input" type="checkbox" name="permissions[]" value="manage user roles">
                                                            <label class="form-check-label">Manage User Roles</label>
                                                        </div>
                                                        <div class="form-check mb-1">
                                                            <input class="form-check-input" type="checkbox" name="permissions[]" value="manage kyc">
                                                            <label class="form-check-label">Manage KYC</label>
                                                        </div>
                                                        <div class="form-check mb-1">
                                                            <input class="form-check-input" type="checkbox" name="permissions[]" value="view kyc">
                                                            <label class="form-check-label">View KYC</label>
                                                        </div>
                                                        <div class="form-check mb-1">
                                                            <input class="form-check-input" type="checkbox" name="permissions[]" value="view user activity logs">
                                                            <label class="form-check-label">View User Activity Logs</label>
                                                        </div>
                                                        <div class="form-check mb-1">
                                                            <input class="form-check-input" type="checkbox" name="permissions[]" value="manage account deletions">
                                                            <label class="form-check-label">Manage Account Deletions</label>
                                                        </div>
                                                    </div>
                                                </div>

                                                <!-- 3. Financial Operations -->
                                                <div class="col-md-4">
                                                    <div class="border rounded p-3 mb-3">
                                                        <h6 class="text-info mb-2">
                                                            <i class="uil-exchange-alt me-1"></i>Financial Operations
                                                        </h6>
                                                        <div class="form-check mb-1">
                                                            <input class="form-check-input" type="checkbox" name="permissions[]" value="view all transactions">
                                                            <label class="form-check-label">View All Transactions</label>
                                                        </div>
                                                        <div class="form-check mb-1">
                                                            <input class="form-check-input" type="checkbox" name="permissions[]" value="view pending transactions">
                                                            <label class="form-check-label">View Pending Transactions</label>
                                                        </div>
                                                        <div class="form-check mb-1">
                                                            <input class="form-check-input" type="checkbox" name="permissions[]" value="view wallet overview">
                                                            <label class="form-check-label">View Wallet Overview</label>
                                                        </div>
                                                        <div class="form-check mb-1">
                                                            <input class="form-check-input" type="checkbox" name="permissions[]" value="view wallet funding">
                                                            <label class="form-check-label">View Wallet Funding</label>
                                                        </div>
                                                        <div class="form-check mb-1">
                                                            <input class="form-check-input" type="checkbox" name="permissions[]" value="view revenues">
                                                            <label class="form-check-label">View Revenues & Sweeps</label>
                                                        </div>
                                                        <div class="form-check mb-1">
                                                            <input class="form-check-input" type="checkbox" name="permissions[]" value="view fraudulent transaction reports">
                                                            <label class="form-check-label">Fraud Monitoring Reports</label>
                                                        </div>
                                                    </div>
                                                </div>

                                                <!-- 4. Products & Services -->
                                                <div class="col-md-6">
                                                    <div class="border rounded p-3 mb-3">
                                                        <h6 class="text-warning mb-2">
                                                            <i class="uil-cube me-1"></i>Products & Services
                                                        </h6>
                                                        <div class="form-check mb-1">
                                                            <input class="form-check-input" type="checkbox" name="permissions[]" value="manage virtual cards">
                                                            <label class="form-check-label">Manage Virtual Cards</label>
                                                        </div>
                                                        <div class="form-check mb-1">
                                                            <input class="form-check-input" type="checkbox" name="permissions[]" value="manage naira cards">
                                                            <label class="form-check-label">Manage Naira Cards</label>
                                                        </div>
                                                        <div class="form-check mb-1">
                                                            <input class="form-check-input" type="checkbox" name="permissions[]" value="manage gift-cards">
                                                            <label class="form-check-label">Manage Gift Cards & Exchange</label>
                                                        </div>
                                                        <div class="form-check mb-1">
                                                            <input class="form-check-input" type="checkbox" name="permissions[]" value="manage airtime to cash">
                                                            <label class="form-check-label">Manage Airtime to Cash</label>
                                                        </div>
                                                        <div class="form-check mb-1">
                                                            <input class="form-check-input" type="checkbox" name="permissions[]" value="manage esim">
                                                            <label class="form-check-label">Manage eSIM</label>
                                                        </div>
                                                        <div class="form-check mb-1">
                                                            <input class="form-check-input" type="checkbox" name="permissions[]" value="manage crypto providers">
                                                            <label class="form-check-label">Manage Crypto Assets</label>
                                                        </div>
                                                        <div class="form-check mb-1">
                                                            <input class="form-check-input" type="checkbox" name="permissions[]" value="view crypto transactions">
                                                            <label class="form-check-label">View Crypto Transactions</label>
                                                        </div>
                                                        <div class="form-check mb-1">
                                                            <input class="form-check-input" type="checkbox" name="permissions[]" value="manage flights">
                                                            <label class="form-check-label">Manage Flight Bookings</label>
                                                        </div>
                                                        <div class="form-check mb-1">
                                                            <input class="form-check-input" type="checkbox" name="permissions[]" value="manage fx conversions">
                                                            <label class="form-check-label">Manage FX Conversions</label>
                                                        </div>
                                                        <div class="form-check mb-1">
                                                            <input class="form-check-input" type="checkbox" name="permissions[]" value="manage migrations">
                                                            <label class="form-check-label">Manage Migration Refunds</label>
                                                        </div>
                                                    </div>
                                                </div>

                                                <!-- 5. Marketing & Communications -->
                                                <div class="col-md-6">
                                                    <div class="border rounded p-3 mb-3">
                                                        <h6 class="text-secondary mb-2">
                                                            <i class="uil-megaphone me-1"></i>Marketing & Engagement
                                                        </h6>
                                                        <div class="form-check mb-1">
                                                            <input class="form-check-input" type="checkbox" name="permissions[]" value="send announcements">
                                                            <label class="form-check-label">Send Announcements & Popups</label>
                                                        </div>
                                                        <div class="form-check mb-1">
                                                            <input class="form-check-input" type="checkbox" name="permissions[]" value="manage banners">
                                                            <label class="form-check-label">Manage App Banners</label>
                                                        </div>
                                                        <div class="form-check mb-1">
                                                            <input class="form-check-input" type="checkbox" name="permissions[]" value="view rewards">
                                                            <label class="form-check-label">View Referrals & Rewards</label>
                                                        </div>
                                                    </div>
                                                </div>

                                            </div>
                                        </div>

                                        <div class="d-flex gap-2">
                                            <button type="submit" class="btn btn-success flex-fill">
                                                <i class="fas fa-save me-2"></i>Update Permissions
                                            </button>
                                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                                        </div>
                                    </form>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- View Permissions Modal -->
                    <div class="modal fade" id="viewPermissionModal" tabindex="-1">
                        <div class="modal-dialog modal-lg modal-dialog-centered">
                            <div class="modal-content">
                                <div class="modal-header">
                                    <h5 class="modal-title">
                                        Permissions for <span id="permissionUserName"></span>
                                    </h5>
                                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                                </div>

                                <div class="modal-body">
                                    <div id="permissionList" class="d-flex flex-wrap gap-2">
                                        <span class="text-muted">Loading permissions...</span>
                                    </div>
                                </div>

                                <div class="modal-footer">
                                    <button class="btn btn-secondary" data-bs-dismiss="modal">
                                        Close
                                    </button>
                                </div>
                            </div>
                        </div>
                    </div>

                </div>
            </div>
        </div>
    </div>

    <script>
        function editUser(id, first_name, email, role, permissions) {
            document.getElementById('editUserId').value = id;
            document.getElementById('editUserName').value = first_name;
            document.getElementById('editUserEmail').value = email;
            document.getElementById('editUserRole').value = role;

            // Clear all checkboxes first
            const checkboxes = document.querySelectorAll('input[name="permissions[]"]');
            checkboxes.forEach(checkbox => checkbox.checked = false);

            // Parse and check relevant permissions
            if (permissions && permissions !== 'null') {
                try {
                    const userPermissions = JSON.parse(permissions);
                    userPermissions.forEach(permission => {
                        const checkbox = document.querySelector(`input[value="${permission}"]`);
                        if (checkbox) checkbox.checked = true;
                    });
                } catch (e) {
                    console.error('Error parsing permissions:', e);
                }
            }
        }

        // Search functionality
        document.getElementById('searchUsers').addEventListener('keyup', function() {
            const searchTerm = this.value.toLowerCase();
            const rows = document.querySelectorAll('#sms-datatable tbody tr');

            rows.forEach(row => {
                const text = row.textContent.toLowerCase();
                if (text.includes(searchTerm)) {
                    row.style.display = '';
                } else {
                    row.style.display = 'none';
                }
            });
        });

        // Role filter functionality
        document.getElementById('roleFilter').addEventListener('change', function() {
            const selectedRole = this.value.toLowerCase();
            const rows = document.querySelectorAll('#sms-datatable tbody tr');

            rows.forEach(row => {
                const role = row.cells[1].textContent.toLowerCase();
                if (selectedRole === '' || role.includes(selectedRole)) {
                    row.style.display = '';
                } else {
                    row.style.display = 'none';
                }
            });
        });

        function viewPermissions(userId, userName) {
            $('#permissionUserName').text(userName);
            $('#permissionList').html('<span class="text-muted">Loading...</span>');

            $.get(`/admin/${userId}/permissions`, function (response) {
                let html = '';

                if (!response.permissions || response.permissions.length === 0) {
                    html = '<span class="text-muted">No permissions assigned</span>';
                } else {
                    response.permissions.forEach(permission => {
                        html += `<span class="badge bg-primary">${permission}</span>`;
                    });
                }

                $('#permissionList').html(html);
            });
        }
    </script>

    <style>
        .stats-card {
            transition: transform 0.2s;
        }
        .stats-card:hover {
            transform: translateY(-2px);
        }
        .avatar-sm {
            width: 2.5rem;
            height: 2.5rem;
        }
        .avatar-title {
            display: flex;
            align-items: center;
            justify-content: center;
            width: 100%;
            height: 100%;
            font-weight: 600;
        }
        .text-xs {
            font-size: 0.75rem;
        }
        .card {
            box-shadow: 0 0.15rem 1.75rem 0 rgba(58, 59, 69, 0.15);
        }
        .table th {
            border-top: none;
        }
        .btn-group .btn {
            border-radius: 0.375rem;
            margin-right: 0.25rem;
        }
        .badge {
            font-size: 0.75rem;
        }
    </style>

@endsection
