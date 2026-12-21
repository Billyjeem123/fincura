@extends('email.main')

@section('title', 'KYC Verification Update')

@section('content')
    <table role="presentation" cellspacing="0" cellpadding="0" border="0" width="100%">
        <tr>
            <td class="content">

                <!-- Header Message -->
                <h1 class="greeting">Action Required: Identity Verification</h1>

                <p class="message">
                    Hello {{ $user->first_name ?? 'there' }},<br><br>
                    We reviewed your identity details submitted for your <strong>Virtual Dollar Card</strong>, but the verification could not be completed by our card provider.
                </p>

                <!-- Failure Reason Box -->
                <div style="background-color: #fff3cd; border-radius: 8px; padding: 15px 20px; margin: 20px 0; border-left: 4px solid #ffc107;">
                    <p style="margin: 0; color: #856404; font-size: 14px;">
                        <strong>Reason:</strong> {{ $failureReason }}
                    </p>
                </div>

                @if(!empty($verificationLink))
                    <!-- Sumsub Verification Button -->
                    <p class="message">
                        Please click the button below to complete your identity verification directly with our partner
                    </p>

                    <table role="presentation" cellspacing="0" cellpadding="0" border="0" style="margin: 25px auto;">
                        <tr>
                            <td align="center" style="border-radius: 6px; background-color: #007bff;">
                                <a href="{{ $verificationLink }}" target="_blank" style="font-size: 16px; font-family: Helvetica, Arial, sans-serif; color: #ffffff; text-decoration: none; border-radius: 6px; padding: 12px 24px; border: 1px solid #007bff; display: inline-block; font-weight: bold;">
                                    Complete Verification
                                </a>
                            </td>
                        </tr>
                    </table>
                @else
                    <p class="message">
                        Please open the app, review your identity details (e.g. Date of Birth, Address), and re-submit your card creation request.
                    </p>
                @endif

                <!-- Support Callout Box -->
                <div style="border-radius: 8px; padding: 20px; margin: 20px 0; border-left: 4px solid #555; background-color: #f8f9fa;">
                    <p style="margin: 0; color: #6c757d; font-size: 14px; text-align: center;">
                        Need help? Contact our support team directly in your account dashboard.
                    </p>
                </div>

            </td>
        </tr>
    </table>
@endsection
