@extends('email.main')

@section('title', 'Crypto Payout Declined')

@section('content')
    <table role="presentation" cellspacing="0" cellpadding="0" border="0" width="100%">
        <tr>
            <td class="content">

                <h1 class="greeting" style="color: #dc3545;">Payout Declined</h1>

                <p class="message">
                    Hello {{ $transaction->user->first_name ?? 'there' }},<br><br>

                    We are writing to inform you that your **{{ $transaction->provider->name }}** sell order of
                    <strong>₦{{ number_format($amount, 2) }}</strong> has been declined.
                    <br><br>

                <div style="background-color: #f8d7da; border-left: 4px solid #dc3545; padding: 15px; margin: 20px 0;">
                    <strong style="color: #721c24; display: block; margin-bottom: 5px;">Reason for Rejection:</strong>
                    <span style="color: #721c24;">{{ $rejection_reason ?? 'The transaction did not meet our verification requirements.' }}</span>
                </div>

                If you believe this was an error or have further questions, please reach out to our support team.
                <br><br>
                </p>

            </td>
        </tr>
    </table>
@endsection
