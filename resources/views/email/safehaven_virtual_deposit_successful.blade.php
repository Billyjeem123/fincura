    @extends('email.main')

    @section('title', 'Transaction Notification')

    @section('content')
        <table role="presentation" cellspacing="0" cellpadding="0" border="0" width="100%">
            <tr>
                <td class="content">

                    <!-- Header Message -->
                    <h1 class="greeting">Transaction Notification</h1>

                    <p class="message">
                        Hello {{ $transaction->user->first_name ?? 'there' }},<br><br>

                        Great news! {{$sender}}  just sent you
                        ₦{{ number_format($amount)}}.
                        The funds are now available in your wallet.
                    </p>

                </td>
            </tr>
        </table>
    @endsection
