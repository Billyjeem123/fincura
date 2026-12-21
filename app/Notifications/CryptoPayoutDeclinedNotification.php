<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;



class CryptoPayoutDeclinedNotification extends Notification
{
    use Queueable;

    protected $transaction;

    public function __construct($transaction)
    {
        $this->transaction = $transaction;
    }

    public function via(object $notifiable): array
    {
        return ['mail', 'database'];
    }

    /**
     * Get the mail representation of the notification.
     */
    public function toMail(object $notifiable): MailMessage
    {
        $amount = $this->transaction->expected_naira;

        return (new MailMessage)
            ->subject('Crypto Payout Declined')
            ->view('email.crypto_payout_declined', [
                'transaction' => $this->transaction,
                'amount' => $amount,
                'rejection_reason'  => $this->transaction->rejection_reason
            ]);
    }

    /**
     * Get the array representation of the notification.
     */
    public function toArray(object $notifiable): array
    {
        return [
            'title'   => 'Crypto Payout Declined',
            'message' => "Your crypto sell order of ₦" . number_format($this->transaction->expected_naira, 2) . " was declined. Reason: " . ($this->transaction->rejection_reason ?? 'N/A'),

        ];
    }
}
