@extends('email.main')

@section('title', 'Account Deletion Request Approved')

@section('content')
    <table role="presentation" cellspacing="0" cellpadding="0" border="0" width="100%">
        <tr>
            <td class="content">
                <h1 class="greeting">✅ Account Deletion Approved</h1>

                <p class="message">
                    Hello {{ $user->first_name ?? 'there' }},<br><br>

                    Your account deletion request has been <strong>approved</strong>.
                </p>

                <p class="message">
                    Your account has now been deactivated and is scheduled for <strong>permanent deletion</strong>.
                    You have <strong>30 days</strong> to contact us if you change your mind.
                </p>

                <p class="message">
                    After this period, all your data will be permanently removed from our systems.
                </p>



                <p class="message">
                    Thank you for using our platform.<br>
                    <strong>The {{ config('app.name') }} Team</strong>
                </p>
            </td>
        </tr>
    </table>
@endsection
