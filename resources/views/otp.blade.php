<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Verify Login – {{ config('app.name') }} Admin</title>

    <meta name="csrf-token" content="{{ csrf_token() }}">

    <!-- Fonts -->
    <link href="https://fonts.googleapis.com/css2?family=Poppins:wght@300;400;500;600;700&display=swap" rel="stylesheet">

    <!-- CSS -->
    <link href="https://cdnjs.cloudflare.com/ajax/libs/bootstrap/5.3.0/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css" rel="stylesheet">
    <link href="https://cdnjs.cloudflare.com/ajax/libs/toastr.js/latest/toastr.min.css" rel="stylesheet">

    <style>

        body {
            font-family: 'Poppins', sans-serif;
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;

            /* SAME FINTECH BACKGROUND */
            background: url("https://images.unsplash.com/photo-1640340434855-6084b1f4901c?q=80&w=1920")
            no-repeat center center;
            background-size: cover;
        }

        /* Dark Overlay */
        body::before {
            content: "";
            position: fixed;
            inset: 0;
            background: rgba(0,0,0,0.65);
        }

        /* Glass Card */
        .login-container {
            position: relative;
            z-index: 2;
            width: 100%;
            max-width: 420px;
            padding: 2.2rem;

            background: rgba(255,255,255,0.1);
            backdrop-filter: blur(16px);

            border-radius: 20px;
            border: 1px solid rgba(255,255,255,0.15);
            box-shadow: 0 25px 50px rgba(0,0,0,0.5);
        }

        /* Logo */
        .logo img {
            max-width: 110px;
            margin-bottom: 1rem;
        }

        /* Title */
        .platform-title {
            text-align: center;
            color: white;
            font-weight: 600;
            margin-bottom: 1rem;
        }

        /* Badge */
        .admin-badge {
            background: rgba(0, 200, 255, 0.15);
            color: #e0f7ff;
            padding: 6px 16px;
            border-radius: 30px;
            font-size: 14px;
            text-align: center;
            margin-bottom: 1.5rem;
        }

        /* Instruction Text */
        .instruction-text {
            text-align: center;
            color: #ddd;
            margin-bottom: 1.5rem;
        }

        /* OTP Input */
        .form-control {
            background: rgba(255,255,255,0.15);
            border: none;
            color: white;
            border-radius: 12px;

            font-size: 1.4rem;
            letter-spacing: 10px;
            text-align: center;
            padding: 14px;
        }

        .form-control::placeholder {
            color: rgba(255,255,255,0.5);
        }

        .form-control:focus {
            background: rgba(255,255,255,0.25);
            box-shadow: none;
            color: white;
        }

        /* Verify Button */
        .btn-login {
            background: linear-gradient(135deg, #00c6ff, #0072ff);
            border: none;
            border-radius: 10px;
            padding: 12px;
            font-weight: 600;
            transition: 0.3s;
        }

        .btn-login:hover {
            transform: translateY(-2px);
            box-shadow: 0 10px 30px rgba(0,114,255,0.5);
        }

        /* Footer */
        .footer {
            text-align: center;
            margin-top: 1.5rem;
            color: #ddd;
        }

    </style>
</head>

<body>

<div class="login-container">
    <div class="content">

        <div class="logo text-center">
            <img src="/logo.png" alt="{{ config('app.name') }}">
        </div>

        <h5 class="platform-title">
            🔐 Secure Verification
        </h5>

        <div class="admin-badge">
            <i class="fas fa-key me-1"></i>
            Two-Factor Authentication
        </div>

        <p class="instruction-text">
            Enter the 6-digit code sent to your email
        </p>

        <form id="otpForm">
            @csrf
            <input type="hidden" id="email" value="{{ request('email') }}">

            <div class="mb-4">
                <input type="text"
                       id="otp"
                       class="form-control"
                       maxlength="6"
                       placeholder="••••••"
                       required>
            </div>

            <button type="submit" class="btn btn-login w-100">
                <i class="fas fa-check-circle me-2"></i>
                Verify & Login
            </button>
        </form>

        <div class="footer">
            <small>Code expires in 5 minutes</small>
        </div>

    </div>
</div>

<!-- Scripts (UNCHANGED EXACTLY AS YOU REQUESTED) -->
<script src="https://cdnjs.cloudflare.com/ajax/libs/jquery/3.7.1/jquery.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/toastr.js/latest/toastr.min.js"></script>

<script>
    toastr.options = {
        closeButton: true,
        progressBar: true,
        positionClass: "toast-top-right"
    };

    $.ajaxSetup({
        headers: {
            'X-CSRF-TOKEN': $('meta[name="csrf-token"]').attr('content')
        }
    });

    $('#otpForm').on('submit', function(e) {
        e.preventDefault();

        const code = $('#otp').val().trim();
        const email = $('#email').val();
        const $btn = $(this).find('button[type="submit"]');
        const originalText = $btn.html();

        if (code.length !== 6) {
            toastr.error('Enter a valid 6-digit code');
            return;
        }

        $btn.prop('disabled', true).html('<i class="fas fa-spinner fa-spin me-2"></i>Verifying...');

        $.ajax({
            url: '/admin/verify-2fa',
            method: 'POST',
            data: { email, code },
            success: function(res) {
                toastr.success(res.message || 'Login successful');

                setTimeout(() => {
                    window.location.href = res.redirect || '/admin/dashboard';
                }, 1000);
            },
            error: function(xhr) {
                toastr.error(xhr.responseJSON?.message || 'Invalid or expired code');
                $btn.prop('disabled', false).html(originalText);
            }
        });
    });

    $('#resendOtp').on('click', function(e) {
        e.preventDefault();
        toastr.info('A new verification code has been sent.');
    });
</script>

</body>
</html>
