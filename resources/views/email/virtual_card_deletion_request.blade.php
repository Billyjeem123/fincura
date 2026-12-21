@extends('email.main')

@section('title', 'Virtual Card Deletion Request')

@section('content')
    <table role="presentation" cellspacing="0" cellpadding="0" border="0" width="100%">
        <tr>
            <td class="content">

                <h1 class="greeting">🛑 New Virtual Card Deletion Request</h1>

                <p class="message">
                    Hello Admin,<br><br>
                    A user has submitted a request to delete their virtual card.
                </p>

                <p class="message">
                    <strong>User:</strong> {{ $user->name }} ({{ $user->email }})<br>
                    <strong>Reason:</strong> {{ $request->reason ?? 'No reason provided' }}<br>
                    <strong>Requested At:</strong> {{ $request->created_at->format('d M Y, H:i') }}
                </p>

                <p class="message">
                    Thank you,<br>
                    {{ config('app.name') }}
                </p>

            </td>
        </tr>
    </table>
@endsection
