@extends('email.main')

@section('title', 'Verification Under Review')

@section('content')
    <table role="presentation" cellspacing="0" cellpadding="0" border="0" width="100%">
        <tr>
            <td class="content">

                <!-- Header -->
                <h1 class="greeting">⏳ Verification Under Review</h1>

                <p class="message">
                    Hi {{ $user->first_name ?? 'there' }},<br><br>
                    Thank you for submitting your <strong>{{ ucfirst(str_replace('_', ' ', $tier)) }}</strong> verification documents!
                </p>

                <!-- Status Box -->
                <div style="background-color: #fff3cd;
                            border-left: 4px solid #ffc107;
                            padding: 16px 20px;
                            margin: 24px 0;
                            border-radius: 6px;">
                    <p style="margin: 0; color: #856404; font-weight: 600;">
                        📋 Status: {{ $reason ?? 'Pending Manual Review' }}
                    </p>
                    @if(isset($reason) && $reason && $reason !== 'Unknown reason')
                        <p style="margin: 8px 0 0 0; color: #856404; font-size: 14px;">
                            <strong>Note:</strong> {{ $reason }}
                        </p>
                    @endif
                </div>

                <p class="message">
                    Your documents are currently being reviewed by our verification team.
                    This process typically takes between <strong>2 to 24 hours</strong>.
                </p>

                <!-- What Happens Next -->
                <div style="background-color: #f8f9fa;
                            padding: 20px;
                            border-radius: 8px;
                            margin: 24px 0;">
                    <h3 style="margin-top: 0; color: #333; font-size: 16px;">
                        📝 What Happens Next?
                    </h3>
                    <ol style="margin: 10px 0; padding-left: 20px; color: #555; line-height: 1.8;">
                        <li>Our team will carefully review your submitted documents</li>
                        <li>We'll verify the information matches our requirements</li>
                        <li>You'll receive an email notification once the review is complete</li>
                        <li>Your account will be automatically upgraded upon approval</li>
                    </ol>
                </div>

                <p class="message">
                    Thank you for your patience!<br>
                    <strong>The {{ config('app.name') }} Team</strong>
                </p>

            </td>
        </tr>
    </table>
@endsection
