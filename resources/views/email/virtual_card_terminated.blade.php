@extends('email.main')

@section('title', 'Virtual Card Terminated')

@section('content')
    <table role="presentation" cellspacing="0" cellpadding="0" border="0" width="100%">
        <tr>
            <td class="content">

                <!-- Header Message -->
                <h1 class="greeting">⚠️ Virtual Card Terminated</h1>

                <p class="message">
                    Hello {{ $user->first_name ?? 'there' }},<br><br>
                    Your virtual card has been terminated.
                </p>

                <p class="message">
                    <strong>Details:</strong><br>
                    Card ID: {{ $cardId ?? 'N/A' }}<br>
                    Reference: {{ $reference ?? 'N/A' }}<br>
                </p>

                <p class="message">
                    If you did not request this termination or believe this was done in error,
                    kindly contact our support team for assistance.
                </p>

                <p class="message">
                    Thank you for using {{ config('app.name') }}.
                </p>

            </td>
        </tr>
    </table>
@endsection
