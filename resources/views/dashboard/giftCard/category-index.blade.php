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
                                <h1 class="page-title text-dark">Gift Card Categories</h1>
                                <p class="text-muted">Manage main gift card categories (Apple, Amazon, etc.)</p>
                            </div>
                        </div>
                        <div class="col-md-6 py-2 text-end">
                            <button type="button" class="btn btn-sm btn-primary mb-2" data-bs-toggle="modal" data-bs-target="#addCategoryModal">
                                <i class="uil-plus"></i> Add New Category
                            </button>
                            <a href="{{ route('gift-cards.listing') }}" class="btn btn-sm btn-info mb-2">
                                <i class="uil-list-ul"></i> View Types/Sub-categories
                            </a>
                        </div>
                    </div>

                    <div class="table-responsive">
                        <table id="sms-datatable" class="table table-bordered table-hover w-100 table-centered mb-0">
                            <thead>
                            <tr>
                                <th>ID</th>
                                <th>Logo</th>
                                <th>Name</th>
                                <th>Status</th>
                                <th>Total Types</th>
                                <th>Actions</th>
                            </tr>
                            </thead>
                            <tbody>
                            @forelse($categories as $category)
                                <tr>
                                    <td>{{ $loop->iteration }}</td>
                                    <td>
                                        @if($category->logo_path)
                                            <img src="{{ $category->logo_url }}"
                                                 alt="{{ $category->name }}"
                                                 style="width: 50px; height: 50px; object-fit: contain;"
                                                 onerror="this.parentElement.innerHTML='<span class=\'badge bg-secondary\'>No Logo</span>'">
                                        @else
                                            <span class="badge bg-secondary">No Logo</span>
                                        @endif
                                    </td>
                                    <td><strong>{{ $category->name }}</strong></td>
                                    <td>
                                        @if($category->status == 'active')
                                            <span class="badge bg-success">Active</span>
                                        @else
                                            <span class="badge bg-danger">Inactive</span>
                                        @endif
                                    </td>
                                    <td>
                                        <span class="badge bg-info">{{ $category->subCategories->count() }}</span>
                                    </td>
                                    <td>
                                        <button class="btn btn-sm btn-success edit-category-btn"
                                                data-id="{{ $category->id }}"
                                                data-name="{{ $category->name }}"
                                                data-status="{{ $category->status }}"
                                                data-bs-toggle="modal"
                                                data-bs-target="#editCategoryModal">
                                            <i class="uil-edit"></i> Edit
                                        </button>

                                        <form action="{{ route('gift-cards.categories.destroy', $category->id) }}" method="POST" style="display: inline;">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="btn btn-sm btn-danger" onclick="return confirm('Are you sure you want to delete this category? This will also delete all associated gift card types.')">
                                                <i class="uil-trash"></i> Delete
                                            </button>
                                        </form>
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="6" class="text-center py-4">
                                        <p class="text-muted mt-2">No categories found. Add one to get started!</p>
                                    </td>
                                </tr>
                            @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- Add Category Modal -->
                <div class="modal fade" id="addCategoryModal" tabindex="-1" aria-hidden="true">
                    <div class="modal-dialog">
                        <form method="POST" action="{{ route('gift-cards.categories.store') }}" enctype="multipart/form-data">
                            @csrf
                            <div class="modal-content">
                                <div class="modal-header">
                                    <h5 class="modal-title">Add New Category</h5>
                                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                                </div>
                                <div class="modal-body">
                                    <div class="mb-3">
                                        <label for="add-name" class="form-label">Category Name <span class="text-danger">*</span></label>
                                        <input type="text" class="form-control" id="add-name" name="name" placeholder="e.g., Amazon, Apple" required>
                                    </div>
                                    <div class="mb-3">
                                        <label for="add-logo" class="form-label">Logo</label>
                                        <input type="file" class="form-control" id="add-logo" name="logo" accept="image/*">
                                    </div>
                                    <div class="mb-3">
                                        <label for="add-status" class="form-label">Status <span class="text-danger">*</span></label>
                                        <select class="form-control" id="add-status" name="status" required>
                                            <option value="active">Active</option>
                                            <option value="inactive">Inactive</option>
                                        </select>
                                    </div>
                                </div>
                                <div class="modal-footer">
                                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                                    <button type="submit" class="btn btn-primary">Add Category</button>
                                </div>
                            </div>
                        </form>
                    </div>
                </div>

                <!-- Edit Category Modal -->
                <div class="modal fade" id="editCategoryModal" tabindex="-1" aria-hidden="true">
                    <div class="modal-dialog">
                        <form method="POST" action="" id="editCategoryForm" enctype="multipart/form-data">
                            @csrf
                            @method('PUT')
                            <div class="modal-content">
                                <div class="modal-header">
                                    <h5 class="modal-title">Edit Category</h5>
                                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                                </div>
                                <div class="modal-body">
                                    <div class="mb-3">
                                        <label for="edit-name" class="form-label">Category Name <span class="text-danger">*</span></label>
                                        <input type="text" class="form-control" id="edit-name" name="name" required>
                                    </div>
                                    <div class="mb-3">
                                        <label for="edit-logo" class="form-label">Logo</label>
                                        <input type="file" class="form-control" id="edit-logo" name="logo" accept="image/*">
                                        <div class="form-text">Leave empty to keep current logo.</div>
                                    </div>
                                    <div class="mb-3">
                                        <label for="edit-status" class="form-label">Status <span class="text-danger">*</span></label>
                                        <select class="form-control" id="edit-status" name="status" required>
                                            <option value="active">Active</option>
                                            <option value="inactive">Inactive</option>
                                        </select>
                                    </div>
                                </div>
                                <div class="modal-footer">
                                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                                    <button type="submit" class="btn btn-success">Update Category</button>
                                </div>
                            </div>
                        </form>
                    </div>
                </div>

            </div>
        </div>
    </div>

    <script>
        document.addEventListener('DOMContentLoaded', function () {
            const editButtons = document.querySelectorAll('.edit-category-btn');
            const editCategoryForm = document.getElementById('editCategoryForm');

            editButtons.forEach(button => {
                button.addEventListener('click', function () {
                    const id = this.getAttribute('data-id');
                    const name = this.getAttribute('data-name');
                    const status = this.getAttribute('data-status');

                    const actionUrl = `/admin/gift-card/categories/${id}`;
                    editCategoryForm.setAttribute('action', actionUrl);

                    document.getElementById('edit-name').value = name;
                    document.getElementById('edit-status').value = status;
                });
            });
        });
    </script>

@endsection
