@extends('dashboard.layout.main')

@section('content')
<div class="container-fluid py-4">
    <div class="d-flex justify-content-between align-items-center mb-4">
        <div>
            <h4 class="mb-1">Manage Providers</h4>
            <p class="text-muted mb-0">
                Switch active providers for multi-provider Fincura services. Changes apply to <strong>new operations only</strong>;
                in-flight transactions continue reconciling against their original provider.
            </p>
        </div>
    </div>

    @if(session('success'))
        <div class="alert alert-success">{{ session('success') }}</div>
    @endif

    @if($errors->any())
        <div class="alert alert-danger">
            <ul class="mb-0">
                @foreach($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <div class="row g-4">
        @foreach($domains as $domain)
            <div class="col-md-6">
                <div class="card shadow-sm h-100">
                    <div class="card-body">
                        <h5 class="card-title mb-1">{{ $domain['label'] }}</h5>
                        <p class="text-muted small mb-3">
                            Active Provider:
                            <span class="badge bg-primary">
                                {{ $domain['providers'][$domain['current']] ?? strtoupper($domain['current']) }}
                            </span>
                        </p>

                        <form method="POST" action="{{ route('admin.providers.update') }}">
                            @csrf
                            <input type="hidden" name="domain" value="{{ $domain['key'] }}">

                            <div class="mb-3">
                                <label for="provider-{{ $domain['key'] }}" class="form-label">Select Provider</label>
                                <select id="provider-{{ $domain['key'] }}" name="provider" class="form-select" required>
                                    @foreach($domain['providers'] as $key => $label)
                                        <option value="{{ $key }}" @selected($domain['current'] === $key)>
                                            {{ $label }}
                                        </option>
                                    @endforeach
                                </select>
                            </div>

                            @if($domain['key'] === 'payment' && isset($koraPayVbaBanks))
                                <div class="mb-3">
                                    <label for="korapay-vba-bank" class="form-label">KoraPay NGN Virtual Account Bank (when KoraPay is active)</label>
                                    <select id="korapay-vba-bank" name="korapay_vba_bank_code" class="form-select">
                                        @foreach($koraPayVbaBanks as $code => $bankName)
                                            <option value="{{ $code }}" @selected(($currentKoraPayBank ?? '070') === $code)>
                                                {{ $bankName }} ({{ $code }})
                                            </option>
                                        @endforeach
                                    </select>
                                    <small class="text-muted">API keys remain securely in <code>.env</code>.</small>
                                </div>
                            @endif

                            <button type="submit" class="btn btn-primary">
                                Update Provider
                            </button>
                        </form>
                    </div>
                </div>
            </div>
        @endforeach
    </div>
</div>
@endsection
