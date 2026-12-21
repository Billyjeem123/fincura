<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Log;

class ForgetPasswordNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public $user;
    public $token;
    public $resetUrl;

    public function __construct($user, $token)
    {
        $this->user = $user;
        $this->token = $token;


    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Password Reset Request')
            ->greeting("Hello {$notifiable->first_name},")
            ->markdown('email.alert_user_forget_password', [
                'user' => $this->user,
                'token' => $this->token
            ]);
    }

    public function toArray(object $notifiable): array
    {
        return [];
    }
}

