@extends('email.main')

@section('title', 'USDT Wallet Credited')

@section('content')
    <table role="presentation" cellspacing="0" cellpadding="0" border="0" width="100%">
        <tr>
            <td class="content">

                <!-- Header Message -->
                <h1 class="greeting">💰 USDT Wallet Credited</h1>

                <p class="message">
                    Hello {{ $user->first_name ?? 'there' }},<br><br>
                    Great news! Your USDT wallet has been credited successfully.
                </p>

                <!-- Transaction Details Box -->
                <table role="presentation" cellspacing="0" cellpadding="0" border="0" width="100%"
                       style="background-color: #f8f9fa; border-radius: 8px; margin: 20px 0; padding: 20px;">
                    <tr>
                        <td style="padding: 10px;">
                            <table role="presentation" cellspacing="0" cellpadding="0" border="0" width="100%">
                                <tr>
                                    <td style="color: #6c757d; font-size: 14px; padding: 8px 0;">
                                        <strong>Amount Credited:</strong>
                                    </td>
                                    <td style="text-align: right; color: #28a745; font-size: 16px; font-weight: bold; padding: 8px 0;">
                                        {{ number_format($amount, 8) }} {{ $currency }}
                                    </td>
                                </tr>
                                <tr>
                                    <td colspan="2" style="border-top: 1px solid #dee2e6; padding-top: 8px;"></td>
                                </tr>
                                <tr>
                                    <td style="color: #6c757d; font-size: 14px; padding: 8px 0;">
                                        <strong>Previous Balance:</strong>
                                    </td>
                                    <td style="text-align: right; color: #495057; font-size: 14px; padding: 8px 0;">
                                        {{ number_format($oldBalance, 8) }} {{ $currency }}
                                    </td>
                                </tr>
                                <tr>
                                    <td style="color: #6c757d; font-size: 14px; padding: 8px 0;">
                                        <strong>New Balance:</strong>
                                    </td>
                                    <td style="text-align: right; color: #495057; font-size: 16px; font-weight: bold; padding: 8px 0;">
                                        {{ number_format($newBalance, 8) }} {{ $currency }}
                                    </td>
                                </tr>
                            </table>
                        </td>
                    </tr>
                </table>

                <p class="message">
                    The funds are now available in your wallet and ready to use.
                </p>

                <!-- Call to Action Button -->
                <table role="presentation" cellspacing="0" cellpadding="0" border="0" width="100%" style="margin: 30px 0;">
                    <tr>
                        <td align="center">
                            <a href="{{ url('api/strollwallet/usdt-history') }}"
                               style="display: inline-block; padding: 14px 30px; background-color: #007bff; color: #ffffff; text-decoration: none; border-radius: 6px; font-weight: bold; font-size: 16px;">
                                View USDT Wallet
                            </a>
                        </td>
                    </tr>
                </table>

                <p class="message">
                    Thank you for choosing {{ config('app.name') }} — we're glad to be part of your financial journey!
                </p>

                <p class="message" style="color: #6c757d; font-size: 13px; margin-top: 30px;">
                    <em>If you didn't initiate this transaction, please contact our support team immediately.</em>
                </p>

            </td>
        </tr>
    </table>
@endsection
