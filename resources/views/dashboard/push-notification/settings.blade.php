@extends('dashboard.layout.sms')

@section('content')
    <div class="wrapper">
        <div class="content-page sms-page">
            <div class="content">
                <div class="container-fluid">

                    <div class="row mb-3">
                        <div class="col-md-8">
                            <h1 class="page-title text-dark">Firebase Push Notification Settings</h1>
                            <p class="text-muted mb-0">Manage encrypted Firebase Admin SDK credentials dynamically without SSH or persistent disk.</p>
                        </div>
                    </div>

                    @if(session('success'))
                        <div class="alert alert-success alert-dismissible fade show">{{ session('success') }}</div>
                    @endif
                    @if(session('error'))
                        <div class="alert alert-danger alert-dismissible fade show">{{ session('error') }}</div>
                    @endif
                    @if($errors->any())
                        <div class="alert alert-danger">
                            <ul class="mb-0">
                                @foreach($errors->all() as $err)
                                    <li>{{ $err }}</li>
                                @endforeach
                            </ul>
                        </div>
                    @endif

                    <!-- Status Summary Cards -->
                    <div class="row g-3 mb-4">
                        <div class="col-md-3">
                            <div class="card shadow-sm h-100">
                                <div class="card-body">
                                    <small class="text-muted text-uppercase fw-semibold">Connection Source</small>
                                    @php
                                        $src = $status['source'] ?? 'none';
                                        $badgeClass = match($src) {
                                            'database' => 'bg-success',
                                            'env'      => 'bg-info',
                                            'file'     => 'bg-warning text-dark',
                                            default    => 'bg-danger',
                                        };
                                    @endphp
                                    <div class="mt-2">
                                        <span class="badge {{ $badgeClass }} fs-6">
                                            {{ $src === 'none' ? 'NOT CONFIGURED' : strtoupper($src) }}
                                        </span>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="card shadow-sm h-100">
                                <div class="card-body">
                                    <small class="text-muted text-uppercase fw-semibold">Firebase Project ID</small>
                                    <div class="mt-2 fw-bold text-dark">{{ $status['project_id'] ?? 'N/A' }}</div>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-4">
                            <div class="card shadow-sm h-100">
                                <div class="card-body">
                                    <small class="text-muted text-uppercase fw-semibold">Service Account Email</small>
                                    <div class="mt-2 fw-semibold text-dark text-break">{{ $status['client_email'] ?? 'N/A' }}</div>
                                    @if(!empty($status['updated_at']))
                                        <small class="text-muted">Updated: {{ $status['updated_at'] }}</small>
                                    @endif
                                </div>
                            </div>
                        </div>
                        <div class="col-md-2">
                            <div class="card shadow-sm h-100">
                                <div class="card-body">
                                    <small class="text-muted text-uppercase fw-semibold">Registered Devices</small>
                                    <h3 class="mt-1 mb-0 fw-bold text-primary">{{ number_format($registeredDevices ?? 0) }}</h3>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="row g-4">
                        <!-- Upload Credentials Card -->
                        <div class="col-lg-6">
                            <div class="card shadow-sm">
                                <div class="card-header bg-light d-flex justify-content-between align-items-center">
                                    <h5 class="mb-0 text-dark">Upload Firebase Service Account JSON</h5>
                                    @if(($status['source'] ?? 'none') === 'database')
                                        <form method="POST" action="{{ route('admin.push-notification.settings.delete') }}" onsubmit="return confirm('Remove database-stored Firebase credentials?');">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="btn btn-sm btn-outline-danger">Remove DB Credentials</button>
                                        </form>
                                    @endif
                                </div>
                                <div class="card-body">
                                    <form method="POST" action="{{ route('admin.push-notification.settings.save') }}" enctype="multipart/form-data">
                                        @csrf
                                        <div class="mb-3">
                                            <label class="form-label fw-semibold">Firebase Service Account File (<code>firebase.json</code>)</label>
                                            <input type="file" name="firebase_json" accept=".json,application/json" class="form-control">
                                            <small class="text-muted">Validated against Firebase Admin SDK and encrypted in the database before saving. Private keys are never displayed.</small>
                                        </div>
                                        <div class="mb-3">
                                            <label class="form-label fw-semibold">Optional Web Push VAPID Key</label>
                                            <input type="text" name="vapid_key" value="{{ old('vapid_key', $status['vapid_key'] ?? '') }}" class="form-control" placeholder="Optional VAPID public key">
                                        </div>
                                        <button type="submit" class="btn btn-primary">Verify &amp; Save Credentials</button>
                                    </form>
                                </div>
                            </div>
                        </div>

                        <!-- Test Push Notification Card -->
                        <div class="col-lg-6">
                            <div class="card shadow-sm">
                                <div class="card-header bg-light">
                                    <h5 class="mb-0 text-dark">Send Test Push Notification</h5>
                                </div>
                                <div class="card-body">
                                    <form method="POST" action="{{ route('admin.push-notification.settings.test') }}">
                                        @csrf
                                        <div class="mb-3">
                                            <label class="form-label fw-semibold">Target User ID</label>
                                            <input type="number" name="user_id" value="{{ old('user_id') }}" class="form-control" placeholder="e.g. 30" required>
                                        </div>
                                        <div class="mb-3">
                                            <label class="form-label fw-semibold">Optional Device Token (updates user before sending)</label>
                                            <input type="text" name="device_token" value="{{ old('device_token') }}" class="form-control" placeholder="Leave blank to use user's existing device_token">
                                        </div>
                                        <div class="mb-3">
                                            <label class="form-label fw-semibold">Title</label>
                                            <input type="text" name="title" value="{{ old('title', 'Test Push Notification') }}" class="form-control" required>
                                        </div>
                                        <div class="mb-3">
                                            <label class="form-label fw-semibold">Message</label>
                                            <textarea name="message" rows="2" class="form-control" required>{{ old('message', 'Firebase dynamic credentials are working!') }}</textarea>
                                        </div>
                                        <button type="submit" class="btn btn-success">Send Test Push</button>
                                    </form>
                                </div>
                            </div>
                        </div>
                    </div>

                </div>
            </div>
        </div>
    </div>
@endsection
