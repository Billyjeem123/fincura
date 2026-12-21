<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Reset Password</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/toastr.js/latest/toastr.min.css">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.1/font/bootstrap-icons.css">

    <style>
        body {
            background-color: #f4f7f6;
            font-family: 'Inter', -apple-system, sans-serif;
        }
        .auth-card {
            border: 1px solid #e3e8f0;
            border-radius: 8px;
            background: #ffffff;
        }
        .form-control {
            padding: 0.6rem 0.75rem;
            border-color: #d1d5db;
        }
        .form-control:focus {
            box-shadow: 0 0 0 3px rgba(13, 110, 253, 0.15);
            border-color: #0d6efd;
        }
        .btn-submit {
            font-weight: 600;
            padding: 0.7rem;
            border-radius: 6px;
        }
    </style>
</head>
<body>

<div class="container">
    <div class="row justify-content-center align-items-center vh-100">
        <div class="col-md-5 col-lg-4">

            <div class="text-center mb-4">
                <h4 class="fw-bold text-dark">Set New Password</h4>
                <p class="text-muted small">Please choose a strong password to secure your account.</p>
            </div>

            <div class="card auth-card shadow-sm">
                <div class="card-body p-4">
                    <form id="resetForm" action="{{ route('change.password') }}" method="POST">
                        @csrf
                        <input type="hidden" name="email" value="{{ $email }}">
                        <input type="hidden" name="token" value="{{ $token }}">

                        <div class="mb-3">
                            <label class="form-label fw-medium small text-secondary">New Password</label>
                            <input type="password" name="new_password" class="form-control @error('new_password') is-invalid @enderror" placeholder="Min. 8 characters" required>
                            @error('new_password')
                            <div class="invalid-feedback">{{ $message }}</div>
                            @enderror
                        </div>

                        <div class="mb-4">
                            <label class="form-label fw-medium small text-secondary">Confirm New Password</label>
                            <input type="password" name="new_password_confirmation" class="form-control" placeholder="Repeat new password" required>
                        </div>

                        <button type="submit" class="btn btn-primary w-100 btn-submit" id="submitBtn">
                            Update Password
                        </button>
                    </form>
                </div>
            </div>



        </div>
    </div>
</div>

<script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/toastr.js/latest/toastr.min.js"></script>

<script>
    // Toastr Setup
    toastr.options = {
        "closeButton": true,
        "progressBar": true,
        "positionClass": "toast-top-center", // Better visibility for reset
        "timeOut": "4000"
    };

    // Button Loading State
    $('#resetForm').on('submit', function() {
        $('#submitBtn').prop('disabled', true).html('<span class="spinner-border spinner-border-sm" role="status"></span> Processing...');
    });

    // Display Messages
    @if(Session::has('success'))
    toastr.success("{{ Session::get('success') }}");
    @endif

    @if(Session::has('error'))
    toastr.error("{{ Session::get('error') }}");
    @endif

    @if($errors->any())
    @foreach($errors->all() as $error)
    toastr.warning("{{ $error }}");
    @endforeach
    @endif
</script>

</body>
</html>
