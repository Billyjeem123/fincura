@extends('dashboard.layout.sms')

@section('content')

    <div class="wrapper">
        <div class="content-page">
            <div class="content">
                <div class="container-fluid">

                    <!-- Header -->
                    <div class="row align-items-center mb-4">
                        <div class="col-md-6">
                            <h1 class="page-title text-dark mb-0">Roles & Permissions</h1>
                            <small class="text-muted">Manage system roles and access levels</small>
                        </div>

                        <div class="col-md-6 text-end">
                            <!-- Button trigger modal -->
                            <button type="button" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#createRoleModal">
                                <i class="uil uil-plus me-1"></i> Create Role
                            </button>
                        </div>
                    </div>

                    <!-- Roles Card -->
                    <div class="row">
                        <div class="col-12">
                            <div class="card shadow-sm border-0">
                                <div class="card-header bg-white d-flex justify-content-between align-items-center">
                                    <h5 class="mb-0">Available Roles</h5>
                                    <span class="badge bg-soft-primary text-primary">
                                    {{ $roles->count() }} Roles
                                </span>
                                </div>

                                <div class="card-body p-0">
                                    <div class="table-responsive">
                                        <table class="table table-hover mb-0 table-centered">
                                            <thead class="table-light">
                                            <tr>
                                                <th>Role Name</th>
                                            </tr>
                                            </thead>
                                            <tbody>
                                            @forelse($roles as $role)
                                                <tr>
                                                    <td class="fw-medium">{{ ucfirst($role->name) }}</td>
                                                </tr>
                                            @empty
                                                <tr>
                                                    <td class="text-center text-muted py-4">No roles found.</td>
                                                </tr>
                                            @endforelse
                                            </tbody>
                                        </table>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                </div>
            </div>
        </div>
    </div>

    <!-- Create Role Modal -->
    <div class="modal fade" id="createRoleModal" tabindex="-1" aria-labelledby="createRoleModalLabel" aria-hidden="true">
        <div class="modal-dialog">
            <div class="modal-content">
                <form action="{{ route('roles.store') }}" method="POST">
                    @csrf
                    <div class="modal-header">
                        <h5 class="modal-title" id="createRoleModalLabel">Create New Role</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        @if(session('success'))
                            <div class="alert alert-success">{{ session('success') }}</div>
                        @endif

                        <div class="mb-3">
                            <label for="roleName" class="form-label">Role Name</label>
                            <input type="text" name="name" id="roleName" class="form-control" required>
                            @error('name')
                            <span class="text-danger small">{{ $message }}</span>
                            @enderror
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary">Create Role</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <style>
        .stats-card {
            transition: transform 0.2s;
        }
        .stats-card:hover {
            transform: translateY(-2px);
        }
        .border-left-primary { border-left: 4px solid #007bff !important; }
        .border-left-success { border-left: 4px solid #28a745 !important; }
        .border-left-warning { border-left: 4px solid #ffc107 !important; }
        .text-xs { font-size: 0.75rem; }
        .text-gray-800 { color: #5a5c69 !important; }
    </style>

@endsection
