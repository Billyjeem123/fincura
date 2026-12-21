@extends('email.main')

@section('title', 'Crypto Payout Successful')

@section('content')
    <table role="presentation" cellspacing="0" cellpadding="0" border="0" width="100%">
        <tr>
            <td class="content">

                <h1 class="greeting">Payout Successful</h1>

                <p class="message">
                    Hello {{ $transaction->user->first_name ?? 'there' }},<br><br>

                    Great news! we have approved your **{{ $transaction->provider->name }}** sell order and just sent you
                    <strong>₦{{ number_format($amount, 2) }}</strong>.
                    <br><br>
                    The funds are now available in your Naira wallet.
                </p>

            </td>
        </tr>
    </table>
@endsection
