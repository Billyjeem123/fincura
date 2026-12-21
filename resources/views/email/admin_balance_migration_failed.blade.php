@extends('email.main')

@section('title', $isInsufficientFunds ? 'Urgent: Nomba Insufficient Funds for Migration' : 'Balance Migration Failed')

@section('content')
    <table role="presentation" cellspacing="0" cellpadding="0" border="0" width="100%">
        <tr>
            <td class="content">
                <h1 class="greeting">
                    {{ $isInsufficientFunds ? 'Action Required: Nomba Balance Too Low' : 'Balance Migration Failed' }}
                </h1>

                <p class="message">
                    A user's Nomba-to-SafeHaven balance migration could not be completed.
                    @if($isInsufficientFunds)
                        <strong>Please fund the Nomba payout account</strong> — the system will automatically retry pending migrations once funded (or you can run <code>php artisan migrations:retry-failed</code>).
                    @endif
                </p>

                <div style="background-color: #f8d7da; border-radius: 8px; padding: 18px 20px; margin: 20px 0; border-left: 4px solid #dc3545;">
                    <p style="margin: 0 0 6px 0; color: #721c24; font-size: 14px;">
                        <strong>User:</strong> {{ trim(($user->first_name ?? '') . ' ' . ($user->last_name ?? '')) ?: $user->email }} (ID #{{ $user->id }} — {{ $user->email }})
                    </p>
                    <p style="margin: 0 0 6px 0; color: #721c24; font-size: 14px;">
                        <strong>Target SafeHaven Account:</strong> {{ $safeHavenAccountNumber }}
                    </p>
                    <p style="margin: 0 0 6px 0; color: #721c24; font-size: 14px;">
                        <strong>Amount Required:</strong> ₦{{ number_format((float) $amount, 2) }}
                    </p>
                    <p style="margin: 0 0 6px 0; color: #721c24; font-size: 14px;">
                        <strong>Reference:</strong> {{ $nombaReference }}
                    </p>
                    <p style="margin: 0; color: #721c24; font-size: 14px;">
                        <strong>Provider Error:</strong> {{ $errorReason }}
                    </p>
                </div>

                <p class="message">
                    The user's SafeHaven outbound debits are paused with a friendly "migration in progress" notice until this migration succeeds.
                </p>
            </td>
        </tr>
    </table>
@endsection
