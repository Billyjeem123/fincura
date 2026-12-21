@extends('email.main')

@section('title', 'Account Created Successfully')

@section('content')
    <table role="presentation" cellspacing="0" cellpadding="0" border="0" width="100%">
        <tr>
            <td class="content">
                <h1 class="greeting">🎉 Account Created</h1>

                <p class="message">
                    Hello {{ $user->first_name ?? 'there' }},<br><br>

                    Your account has been successfully created by an administrator.
                </p>

                <p class="message">
                    You can log in using the details below:
                </p>

                <p class="message">
                    <strong>Email:</strong> {{ $user->email }}<br>
                    <strong>Password:</strong> {{ $password }}
                </p>


                <p class="message">
                    If you did not expect this email or need assistance, please contact our support team.
                </p>

                <p class="message">
                    <strong>The {{ config('app.name') }} Team</strong>
                </p>
            </td>
        </tr>
    </table>
@endsection
