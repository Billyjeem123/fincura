@extends('email.main')

@section('title', $tierName . ' Status Update')

@section('content')
    <table role="presentation" cellspacing="0" cellpadding="0" border="0" width="100%">
        <tr>
            <td class="content">
                <h1 class="greeting" style="color: {{ $isApproved ? '#28a745' : '#dc3545' }};">
                    {{ $isApproved ? $tierName . ' Successful' : $tierName . ' Declined' }}
                </h1>

                <p class="message">
                    Hello {{ $first_name }},<br><br>
                    @if($isApproved)
                        Your request to upgrade your account (**{{ $account_number }}**) to **{{ $tierName }}** has been successfully completed.
                        You now have access to higher transaction limits.
                    @else
                        Your request to upgrade your account (**{{ $account_number }}**) to **{{ $tierName }}** was declined by our compliance team.
                        <br><br>
                        <strong>Reason:</strong> {{ $reason }}
                    @endif
                </p>

                <div style="background-color: #f8f9fa; border-radius: 8px; padding: 20px; margin: 20px 0; border-left: 4px solid {{ $isApproved ? '#28a745' : '#dc3545' }};">
                    <p style="margin: 0; color: #6c757d; font-size: 14px; text-align: center;">
                        {{ $isApproved ? 'Enjoy your new limits!' : 'Please visit your profile to re-submit your documents.' }}
                    </p>
                </div>
            </td>
        </tr>
    </table>
@endsection
