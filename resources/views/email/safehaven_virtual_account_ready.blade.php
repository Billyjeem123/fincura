@extends('email.main')

@section('title', 'Your Virtual Bank Account Is Ready')

@section('content')
    <table role="presentation" cellspacing="0" cellpadding="0" border="0" width="100%">
        <tr>
            <td class="content">
                <h1 class="greeting">Your Account Number Is Now Available</h1>

                <p class="message">
                    Hello {{ $user->first_name ?? 'there' }},<br><br>
                    Your identity verification has been completed and your dedicated virtual bank account is now active and ready to fund your wallet.
                </p>

                <div class="highlight-box">
                    <div class="highlight-title">Virtual Account Details</div>
                    <p style="margin: 10px 0 0 0; color: #2d3748; font-size: 15px; line-height: 1.7;">
                        <strong>Bank Name:</strong> {{ $virtualAccount->bank_name ?? 'Safe Haven MFB' }}<br>
                        <strong>Account Number:</strong> {{ $virtualAccount->account_number }}<br>
                        @if(!empty($virtualAccount->account_name))
                            <strong>Account Name:</strong> {{ $virtualAccount->account_name }}
                        @endif
                    </p>
                </div>

                <p class="message">
                    You can transfer NGN to this account number anytime from any Nigerian bank app and your wallet will be credited automatically.
                </p>

                <div style="background-color: #f8f9fa; border-radius: 8px; padding: 15px; margin: 20px 0;">
                    <p style="margin: 0; color: #6c757d; font-size: 14px; text-align: center;">
                        Need help? Contact our support team directly from your dashboard.
                    </p>
                </div>
            </td>
        </tr>
    </table>
@endsection
