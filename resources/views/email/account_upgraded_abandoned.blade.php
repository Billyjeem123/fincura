@extends('email.main')

@section('title', 'Complete Your Verification')

@section('content')
    <table role="presentation" cellspacing="0" cellpadding="0" border="0" width="100%">
        <tr>
            <td class="content">

                <h1 class="greeting">📋 Verification Incomplete</h1>

                <p class="message">
                    Hi {{ $user->first_name ?? 'there' }},<br><br>
                    You're just one step away from unlocking your
                    <strong>{{ ucfirst(str_replace('_', ' ', $tier)) }}</strong> account!
                </p>

                <p class="message">
                    We noticed you didn't complete the verification process.
                    No worries—it happens! You can resume anytime.
                </p>




            </td>
        </tr>
    </table>
@endsection
