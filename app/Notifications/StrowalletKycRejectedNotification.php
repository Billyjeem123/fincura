<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class StrowalletKycRejectedNotification extends Notification
{
    use Queueable;

    public function __construct(
        public readonly string $failureReason,
        public readonly ?string $verificationLink = null
    ) {
    }

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Action Required: Virtual Card Verification Update')
            ->greeting("Hello {$notifiable->first_name},")
            ->view('email.strowallet_kyc_rejected', [
                'user'             => $notifiable,
                'failureReason'    => $this->formatReason($this->failureReason),
                'verificationLink' => $this->verificationLink,
            ]);
    }

    /**
     * Converts raw provider reason codes into human-readable strings.
     */
    private function formatReason(string $reason): string
    {
        return match (strtoupper($reason)) {
            'MISSINGDOB'          => 'Your Date of Birth is missing or does not match your submitted document.',
            'DOCUMENT_UNREADABLE' => 'The submitted document photo was blurry, unreadable, or cropped.',
            'EXPIRED_DOCUMENT'    => 'The uploaded identity document has expired.',
            'SELFIE_MISMATCH'     => 'Your live selfie did not match the photo on your government ID.',
            default               => str_replace('_', ' ', $reason),
        };
    }
}
