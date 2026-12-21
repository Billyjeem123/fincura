@extends('email.main')

@section('title', 'Virtual Card Deletion Processed')

@section('content')
    <table role="presentation" cellspacing="0" cellpadding="0" border="0" width="100%">
        <tr>
            <td class="content">

                <h1 class="greeting">Your Virtual Card Deletion Request Has Been Processed</h1>

                <p class="message">
                    Hello {{ $user->first_name ?? 'there' }},<br><br>
                    Your request to delete your virtual card has been successfully processed.
                </p>

                <p class="message">
                    <strong>Status:</strong> Processed<br>
                    <strong>Processed At:</strong> {{ now()->format('d M Y, H:i') }}
                </p>

                <p class="message">
                    If you did not initiate this request or have any questions, please contact our support team immediately.
                </p>

                <p class="message">
                    Thank you for using {{ config('app.name') }}!
                </p>

            </td>
        </tr>
    </table>
@endsection
