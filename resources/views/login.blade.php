<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">

    <title>Admin Login – {{ config('app.name') }} Fintech Platform</title>

    <meta name="csrf-token" content="{{ csrf_token() }}">
    <link rel="shortcut icon" href="/logo.png" type="image/png">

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

            /* FINTECH BACKGROUND */
            background: url("https://images.unsplash.com/photo-1640340434855-6084b1f4901c?q=80&w=1920")
            no-repeat center center;
            background-size: cover;
        }

        /* Dark overlay */
        body::before {
            content: "";
            position: fixed;
            inset: 0;
            background: linear-gradient(
                rgba(0, 0, 0, 0.65),
                rgba(0, 0, 0, 0.65)
            );
        }

        /* Glass Card */
        .login-container {
            position: relative;
            z-index: 2;
            width: 100%;
            max-width: 420px;
            padding: 2.2rem;

            background: rgba(255, 255, 255, 0.1);
            backdrop-filter: blur(16px);

            border-radius: 20px;
            border: 1px solid rgba(255,255,255,0.15);
            box-shadow: 0 25px 50px rgba(0,0,0,0.5);
        }

        /* Logo */
        .logo img {
            max-width: 120px;
            margin-bottom: 1rem;
        }

        /* Title */
        .platform-title {
            text-align: center;
            color: #fff;
            font-weight: 600;
            margin-bottom: 1.2rem;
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

        /* Labels */
        .form-label {
            color: #eaeaea;
            font-weight: 500;
        }

        /* Inputs */
        .form-control {
            background: rgba(255,255,255,0.15);
            border: none;
            color: white;
            border-radius: 10px;
        }

        .form-control::placeholder {
            color: rgba(255,255,255,0.6);
        }

        .form-control:focus {
            background: rgba(255,255,255,0.25);
            box-shadow: none;
            color: white;
        }

        /* Password toggle */
        .password-field {
            position: relative;
        }

        .password-toggle {
            position: absolute;
            right: 10px;
            top: 50%;
            transform: translateY(-50%);
            background: none;
            border: none;
            color: #ddd;
        }

        /* Login Button */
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
            box-shadow: 0 10px 30px rgba(0, 114, 255, 0.5);
        }

        /* Footer */
        .login-footer {
            margin-top: 20px;
            text-align: center;
            color: #ddd;
        }

        .login-footer a {
            color: #9be7ff;
            text-decoration: none;
        }

        /* Spinner */
        .loading-spinner {
            width: 18px;
            height: 18px;
            border: 2px solid #fff;
            border-top: 2px solid transparent;
            border-radius: 50%;
            animation: spin 1s linear infinite;
            display: inline-block;
            margin-right: 6px;
        }

        @keyframes spin {
            100% { transform: rotate(360deg); }
        }

    </style>
</head>

<body>

<div class="login-container">

    <div class="text-center logo">
        <img src="/logo.png" alt="{{ config('app.name') }}">
    </div>

    <h5 class="platform-title">
        💳 {{config('app.name')}} Admin Portal
    </h5>

    <div class="admin-badge">
        Secure Financial Operations Access
    </div>

    <form id="loginForm">
        <div class="mb-3">
            <label class="form-label">
                <i class="fas fa-envelope me-1"></i> Email Address
            </label>
            <input type="email" class="form-control" id="email"
                   placeholder="xxxxxxxxxxxx" required>


        </div>

        <div class="mb-4">
            <label class="form-label">
                <i class="fas fa-lock me-1"></i> Password
            </label>
            <div class="password-field">
                <input type="password" class="form-control" id="password" required>
                <button type="button" class="password-toggle" id="togglePassword">
                    <i class="fas fa-eye"></i>
                </button>
            </div>
        </div>

        <button type="submit" class="btn btn-login w-100" id="loginBtn">
            Login to Dashboard
        </button>
    </form>

    <div class="login-footer">
        Secure access to <strong>{{ config('app.name') }}</strong>
    </div>

</div>

<!-- JS -->
<script src="https://cdnjs.cloudflare.com/ajax/libs/jquery/3.7.1/jquery.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/toastr.js/latest/toastr.min.js"></script>

<script>
    $('#togglePassword').on('click', function () {
        const field = $('#password');
        const icon = $(this).find('i');

        if (field.attr('type') === 'password') {
            field.attr('type','text');
            icon.removeClass('fa-eye').addClass('fa-eye-slash');
        } else {
            field.attr('type','password');
            icon.removeClass('fa-eye-slash').addClass('fa-eye');
        }
    });

    $('#loginForm').submit(function(e){
        e.preventDefault();

        const btn = $('#loginBtn');
        btn.prop('disabled',true)
            .html('<span class="loading-spinner"></span> Authenticating');

        $.ajax({
            url: "/admin/login",
            method: "POST",
            headers: { 'X-CSRF-TOKEN': $('meta[name="csrf-token"]').attr('content') },
            data: {
                email: $('#email').val(),
                password: $('#password').val()
            },
            success: function(res){
                toastr.success("Logging in Redirecting...");
                window.location.href = res.redirect ?? "{{ route('admin.home') }}";
            },
            error: function(){
                toastr.error("Invalid credentials");
            },
            complete: function(){
                btn.prop('disabled',false).html('Login to Dashboard');
            }
        });
    });
</script>

</body>
</html>
