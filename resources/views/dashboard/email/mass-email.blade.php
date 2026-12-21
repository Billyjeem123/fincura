@extends('dashboard.layout.sms')

@section('content')


    <div class="wrapper">
        <div class="content-page sms-page">
            <div class="content">
                <div class="container-fluid">

                    <!-- Header -->
                    <div class="row mb-4">
                        <div class="col-md-8">
                            <div class="page-title-box">
                                <h1 class="page-title text-dark">Mass Email Dispatch</h1>
                                <p class="text-muted">Send system-wide emails to all users instantly.</p>
                            </div>
                        </div>
                        <div class="col-md-4 text-end">
                            <div class="emergency-status">
                                <span class="badge bg-success fs-6">System Online</span>
                            </div>
                        </div>
                    </div>

                    @if (session('success'))
                        <div class="alert alert-success alert-dismissible fade show" role="alert">
                            {{ session('success') }}
                            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                        </div>
                    @endif
                    @if (session('error'))
                        <div class="alert alert-danger alert-dismissible fade show" role="alert">
                            {{ session('error') }}
                            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                        </div>
                    @endif


                    <div class="row">
                        <!-- Mass Email Form -->
                        <div class="col-lg-15">
                            <div class="card emergency-form-card">
                                <div class="card-header bg-primary text-white">
                                    <h4 class="card-title mb-0 text-white">
                                        <i class="uil-envelope me-2"></i>Send Mass Email
                                    </h4>
                                </div>
                                <div class="card-body">
                                    <form id="massEmailForm" action="{{ route('admin.send_mass_email') }}" method="POST">
                                        @csrf

                                        <!-- Subject Field -->
                                        <div class="mb-3">
                                            <label for="emailSubject" class="form-label fw-bold">Email Subject</label>
                                            <input type="text" class="form-control @error('subject') is-invalid @enderror"
                                                   id="emailSubject" name="subject"
                                                   value="{{ old('subject') }}"
                                                   placeholder="Enter the subject line"
                                                   required>
                                            @error('subject')
                                            <div class="invalid-feedback">{{ $message }}</div>
                                            @enderror
                                        </div>

                                        <!-- Message Body -->
                                        <div class="mb-4">
                                            <label for="emailMessage" class="form-label fw-bold">Email Body Content</label>
                                            <textarea class="form-control emergency-textarea @error('message') is-invalid @enderror"
                                                      id="emailMessage" name="message" rows="8"
                                                      placeholder="Type the main body of the email here..."
                                                      required>{{ old('message') }}</textarea>
                                            <div class="form-text d-flex justify-content-between">
                                                <span><i class="uil-info-circle"></i> This will be sent as an email to all registered users.</span>
                                                <span class="text-muted"><span id="charCount">{{ strlen(old('message', '')) }}</span>/2000</span>
                                            </div>
                                            @error('message')
                                            <div class="invalid-feedback">{{ $message }}</div>
                                            @enderror
                                        </div>

                                        <!-- Send Button -->
                                        <div class="d-grid">
                                            <button type="submit" class="btn btn-primary btn-lg primary-send-btn">
                                                <i class="uil-envelope-send me-2"></i>Dispatch Mass Email
                                            </button>
                                        </div>
                                    </form>
                                </div>
                            </div>
                        </div>

                        <!-- Records (Kept for consistency, you'll need to fetch and paginate the actual records here) -->

                    </div>

                </div>
            </div>
        </div>
    </div>

    <!-- Simple JS for character count (optional but good practice) -->
    <script>
        document.addEventListener('DOMContentLoaded', function () {
            const textarea = document.getElementById('emailMessage');
            const charCountSpan = document.getElementById('charCount');
            const maxLength = 2000;

            textarea.addEventListener('input', function () {
                const currentLength = this.value.length;
                charCountSpan.textContent = currentLength;
                if (currentLength > maxLength) {
                    this.value = this.value.substring(0, maxLength);
                    charCountSpan.classList.add('text-danger');
                } else {
                    charCountSpan.classList.remove('text-danger');
                }
            });
        });
    </script>

@endsection
