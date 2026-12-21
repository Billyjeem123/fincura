@php
    $setting = $txn->user?->cryptoSetting;
    $destination = $setting?->settlement_destination ?? 'in_app';
    $userName = $txn->user
        ? trim(($txn->user->first_name ?? 'N/A') . ' ' . ($txn->user->last_name ?? ''))
        : 'Deleted User';
@endphp

<div class="d-flex justify-content-end gap-1">
    <button type="button"
            class="btn btn-sm btn-soft-info btn-icon view-transaction"
            data-id="{{ $txn->id }}"
            data-user="{{ $userName }}"
            data-email="{{ $txn->user?->email ?? 'N/A' }}"
            data-asset="{{ $txn->provider?->name ?? 'Unknown' }} ({{ $txn->provider?->symbol ?? 'Asset' }})"
            data-usd="{{ number_format($txn->amount_usd, 2) }}"
            data-rate="{{ number_format($txn->rate_at_time, 2) }}"
            data-naira="{{ number_format($txn->expected_naira, 2) }}"
            data-hash="{{ $txn->transaction_hash }}"
            data-proof="{{ $txn->proof_image }}"
            data-status="{{ $txn->status }}"
            data-rejection="{{ $txn->rejection_reason }}"
            data-destination="{{ $destination }}"
            data-bank-name="{{ $setting?->bank_name ?? 'N/A' }}"
            data-bank-code="{{ $setting?->bank_code ?? 'N/A' }}"
            data-account-number="{{ $setting?->account_number ?? 'N/A' }}"
            data-account-name="{{ $setting?->account_name ?? 'N/A' }}">
        <i class="uil-eye"></i>
    </button>

    @if($txn->status === 'pending' && $txn->user)
        {{-- Approve --}}
        <form action="{{ route('crypto.transactions.approve', $txn->id) }}" method="POST"
              onsubmit="return confirm('Approve transaction via {{ $destination === 'external_bank' ? 'External Bank Transfer' : 'In-App Wallet Credit' }}?')">
            @csrf
            <button type="submit" class="btn btn-sm btn-soft-success btn-icon" title="Approve Transaction">
                <i class="uil-check"></i>
            </button>
        </form>

        {{-- Reject --}}
        <button type="button"
                class="btn btn-sm btn-soft-danger btn-icon open-reject-modal"
                data-id="{{ $txn->id }}">
            <i class="uil-times"></i>
        </button>
    @endif
</div>
