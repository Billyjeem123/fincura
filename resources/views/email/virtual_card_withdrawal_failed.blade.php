@extends('email.main')

@section('title', 'Virtual Card Withdrawal Failed')

@section('content')
    <table role="presentation" cellspacing="0" cellpadding="0" border="0" width="100%">
        <tr>
            <td class="content">

                <!-- Header Message -->
                <h1 class="greeting">⚠️ Virtual Card Withdrawal Failed</h1>

                <p class="message">
                    Hello {{ $user->first_name ?? 'there' }},<br><br>
                    Unfortunately, your recent virtual card withdrawal was not successful.
                </p>

                <p class="message">
                    <strong>Details:</strong><br>
                    Amount: ₦{{ number_format($amount, 2) }}<br>
                    Reference: {{ $reference ?? 'N/A' }}<br>
                    Reason: {{ $reason ?? 'An unexpected error occurred.' }}
                </p>

                <p class="message">
                    Please verify your transaction details and try again.
                    If this issue persists, kindly contact our support team for assistance.
                </p>

                <p class="message">
                    Thank you for your patience and for using {{ config('app.name') }}.
                </p>

            </td>
        </tr>
    </table>
@endsection
