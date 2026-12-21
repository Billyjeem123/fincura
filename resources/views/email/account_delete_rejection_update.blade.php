@extends('email.main')

@section('title', 'Account Deletion Request Update')

@section('content')
    <table role="presentation" cellspacing="0" cellpadding="0" border="0" width="100%">
        <tr>
            <td class="content">
                <h1 class="greeting">⚠️ Account Deletion Update</h1>

                <p class="message">
                    Hello {{ $user->first_name ?? 'there' }},<br><br>

                    We’ve reviewed your account deletion request, but unfortunately, it could not be processed at this time.
                </p>

                <p class="message">
                    <strong>Reason:</strong> {{ $deletionRequest->admin_notes ?? 'No specific reason provided.' }}
                </p>

                <p class="message">
                    If you have any questions or need assistance, please reach out to our support team.
                </p>


                <p class="message">
                    Thank you for your understanding.<br>
                    <strong>The {{ config('app.name') }} Team</strong>
                </p>
            </td>
        </tr>
    </table>
@endsection
