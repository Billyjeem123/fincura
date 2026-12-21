@extends('email.main')

@section('title', 'Wallet Upgrade Failure')

@section('content')
    <table role="presentation" cellspacing="0" cellpadding="0" border="0" width="100%">
        <tr>
            <td class="content">
                <h1 class="greeting" style="color: #d9534f;">⚠️ Upgrade Failed</h1>

                <p class="message">
                    Hi Admin,<br><br>
                    An attempt to upgrade a customer's wallet to <strong>Tier 2</strong> has failed on the 9PSB platform.
                </p>

                <div style="background-color: #f8d7da;
                            border-left: 4px solid #dc3545;
                            padding: 16px 20px;
                            margin: 24px 0;
                            border-radius: 6px;">
                    <p style="margin: 0; color: #721c24; font-weight: 600;">
                        Customer: {{ $customerName }}
                    </p>
                    <p style="margin: 5px 0; color: #721c24;">
                        Account: {{ $accountNumber }}
                    </p>
                    <p style="margin: 5px 0 0 0; color: #721c24; font-size: 14px;">
                        <strong>Reason:</strong> {{ $reason }}
                    </p>
                </div>

                <p class="message">
                    This account may require manual intervention or document re-submission.
                    You can review the customer's KYC documents in the admin dashboard.
                </p>


                <p class="message">
                    Best regards,<br>
                    <strong>System Monitor</strong>
                </p>
            </td>
        </tr>
    </table>
@endsection
