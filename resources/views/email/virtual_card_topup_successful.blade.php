@extends('email.main')

@section('title', 'Virtual Card Top-Up Successful')

@section('content')
    <table role="presentation" cellspacing="0" cellpadding="0" border="0" width="100%">
        <tr>
            <td class="content">

                <!-- Header Message -->
                <h1 class="greeting">💰 Virtual Card Top-Up Successful</h1>

                <p class="message">
                    Hello {{ $user->first_name ?? 'there' }},<br><br>
                    Great news! Your virtual card has been successfully topped up.
                </p>

                <p class="message">
                    <strong>Top-Up Details:</strong><br>
                    Amount: ${{ number_format($amount, 2) }}<br>
                    Reference: {{ $reference ?? 'N/A' }}
                </p>

                <p class="message">
                    Your updated balance is now available, and you can immediately use your card for online payments, subscriptions, and other secure transactions.
                </p>

                <p class="message">
                    Thank you for choosing {{ config('app.name') }}. We appreciate having you with us!
                </p>

            </td>
        </tr>
    </table>
@endsection
