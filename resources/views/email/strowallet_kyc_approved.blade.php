@extends('email.main')

@section('title', 'Identity Verification Approved')

@section('content')
    <table role="presentation" cellspacing="0" cellpadding="0" border="0" width="100%">
        <tr>
            <td class="content">

                <!-- Header Message -->
                <h1 class="greeting">Congratulations! Your Verification is Approved</h1>

                <p class="message">
                    Hello {{ $user->first_name ?? 'there' }},<br><br>
                    Great news! Your identity verification for your <strong>Virtual Dollar Card</strong> has been successfully reviewed and approved by our card provider.
                </p>

                <!-- Approval Success Banner -->
                <div style="background-color: #d4edda; border-radius: 8px; padding: 15px 20px; margin: 20px 0; border-left: 4px solid #28a745;">
                    <p style="margin: 0; color: #155724; font-size: 14px;">
                        <strong>Status:</strong> Identity Verification Completed
                    </p>
                </div>

                <p class="message">
                    You can now proceed to open the mobile application and issue your Virtual Dollar Card immediately.
                </p>

                <!-- CTA Button -->
                <table role="presentation" cellspacing="0" cellpadding="0" border="0" style="margin: 25px auto;">
                    <tr>
                        <td align="center" style="border-radius: 6px; background-color: #28a745;">
                            <a href="https://reoncash.com/app" target="_blank" style="font-size: 16px; font-family: Helvetica, Arial, sans-serif; color: #ffffff; text-decoration: none; border-radius: 6px; padding: 12px 24px; border: 1px solid #28a745; display: inline-block; font-weight: bold;">
                                Create Virtual Card
                            </a>
                        </td>
                    </tr>
                </table>

                <!-- Support Callout Box -->
                <div style="border-radius: 8px; padding: 20px; margin: 20px 0; border-left: 4px solid #555; background-color: #f8f9fa;">
                    <p style="margin: 0; color: #6c757d; font-size: 14px; text-align: center;">
                        Need help or have questions? Contact our support team directly in your account dashboard.
                    </p>
                </div>

            </td>
        </tr>
    </table>
@endsection
