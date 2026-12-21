@extends('email.main')

@section('title', 'Password Reset Code')

@section('content')
    <table role="presentation" cellspacing="0" cellpadding="0" border="0" width="100%">
        <tr>
            <td class="content">
                <h1>Password Reset Code</h1>

                <p>
                    Hello {{ $user->first_name ?? 'there' }},<br><br>
                    Use the code below to reset your account password for <strong>{{ $user->email }}</strong>.
                </p>

                <div style="margin: 30px 0; text-align:center;">
                    <div style="
                    background-color:#f4f7fa;
                    border: 2px dashed #6c5ce7;
                    color:#2d3436;
                    padding:20px 40px;
                    font-size:32px;
                    font-weight:bold;
                    letter-spacing: 5px;
                    display:inline-block;
                    border-radius:8px;
                ">
                        {{ $token }}
                    </div>
                </div>

                <p style="text-align:center; color:#636e72;">
                    This code will expire in 5 minutes.
                </p>

                <p>
                    If you did not request this, please ignore this email.
                </p>
            </td>
        </tr>
    </table>
@endsection
