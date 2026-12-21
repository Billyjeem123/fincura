@extends('email.main')

@section('title', 'Upgrade is currently under review')

@section('content')
    <table role="presentation" cellspacing="0" cellpadding="0" border="0" width="100%">
        <tr>
            <td class="content">

                <!-- Header Message -->
                <h1 class="greeting">🎉 Account Under Review</h1>

                <p class="message">
                    Hello {{ $user->first_name ?? 'there' }},<br><br>

                    Your {{$tier}} upgrade is currently under review by our banking partner. This process may take a little time for the <strong>{{ ucfirst($tier) }} level</strong>.<br><br>

                    We’ll notify you immediately once your verification is complete. No further action is required from you at this stage.
                </p>

            </td>
        </tr>
    </table>
@endsection
