@extends('email.main')

@section('title', 'Device Verification')

@section('content')
    <table role="presentation" cellspacing="0" cellpadding="0" border="0" width="100%">
        <tr>
            <td class="content">

                <!-- Header Message -->
                <h1 class="greeting">New Device Login Detected</h1>

                <p class="message">
                    Hello {{ $user->first_name ?? 'there' }},<br><br>
                    We detected a login to your account from a new device.
                    If this was you, you will be prompted to verify your account once you open the app.
                    Please complete this verification to continue using your wallet without restrictions.
                </p>

                @if(($deviceInfo['policy_enabled'] ?? true) && (float) ($deviceInfo['amount'] ?? 0) > 0)
                <p class="message" style="margin-top:20px;">
                    <strong>Security Notice:</strong><br>
                    For your security, transactions from this device will be restricted
                    to a maximum limit of ₦ {{ number_format((float) $deviceInfo['amount'], 2) }} for the next 24 hours.
                </p>
                @endif


                <!-- Device Details -->
                <p class="message">
                    <strong>Device Information:</strong><br>
                    Time: {{ $deviceInfo['login_time'] }}<br>
                    IP Address: {{ $deviceInfo['ip_address'] }}
                </p>

            </td>
        </tr>
    </table>
@endsection
