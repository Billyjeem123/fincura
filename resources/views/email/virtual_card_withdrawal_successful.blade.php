@extends('email.main')

@section('title', 'Virtual Card Withdrawal Successful')

@section('content')
    <table role="presentation" cellspacing="0" cellpadding="0" border="0" width="100%">
        <tr>
            <td class="content">
                <h1 class="greeting">💸 Virtual Card Withdrawal Successful</h1>

                <p class="message">
                    Hello {{ $user->first_name ?? 'there' }},<br><br>
                    Great news! Your withdrawal from your virtual card has been processed successfully.
                </p>

                <p class="message">
                    <strong>Amount Withdrawn:</strong> ₦{{ number_format($amount, 2) }} <br>
                    <strong>Fee Charged:</strong> ₦{{ number_format($fee, 2) }} <br>
                    <strong>New Wallet Balance:</strong> ₦{{ number_format($new_balance, 2) }} <br>
                </p>

                <p class="message">
                    The funds have been credited to your wallet and are now available for use.
                </p>

                <p class="message">
                    Thank you for choosing {{ config('app.name') }} — we’re glad to be part of your financial journey!
                </p>
            </td>
        </tr>
    </table>
@endsection
