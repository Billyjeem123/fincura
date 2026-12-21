@extends('email.main')

@section('title', 'Notification')

@section('content')
    <table role="presentation" cellspacing="0" cellpadding="0" border="0" width="100%">
        <tr>
            <td class="content" style="padding: 20px; font-family: Arial, sans-serif; line-height: 1.6; color: #333;">

                <!-- Header Message -->
                <h1 class="greeting" style="font-size: 24px; margin-bottom: 20px;">{{ $subjectLine }}</h1>

                <!-- Body Message -->
                <div class="message" style="white-space: pre-line; font-size: 16px;">
                    {!! nl2br(e($body)) !!}
                </div>

            </td>
        </tr>
    </table>
@endsection
