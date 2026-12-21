<?php
namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class StrowalletKycApprovedNotification extends Notification
{
    use Queueable;

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Identity Verification Approved - Create Your Virtual Card!')
            ->greeting("Hello {$notifiable->first_name},")
            ->view('email.strowallet_kyc_approved', [
                'user' => $notifiable,
            ]);
    }
}
