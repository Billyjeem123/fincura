@extends('email.main')

@section('title', 'Wallet Creation Issue')

@section('content')
    <table role="presentation" cellspacing="0" cellpadding="0" border="0" width="100%">
        <tr>
            <td class="content">

                <h1 class="greeting">Wallet Setup Issue</h1>

                <p class="message">
                    Hello {{ $user->first_name ?? 'there' }},<br><br>

                    We attempted to create your wallet, but unfortunately the process could not be completed.

                    <br><br>

                    <strong>Reason:</strong><br>
                    {{ $reason }}

                    <br><br>

                    This usually happens when the details provided (such as your BVN name, phone number, or date of birth)
                    do not match the information registered with your BVN.

                    <br><br>

                    Please verify your information and try again. If the issue persists, kindly contact our support team
                    for assistance.

                    <br><br>

                    Thank you for your patience.
                </p>

            </td>
        </tr>
    </table>
@endsection
