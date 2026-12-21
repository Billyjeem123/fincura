<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;

class CryptoPayoutNotification extends Notification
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
            ->subject('Crypto Payout Notification')
            ->view('email.crypto_payout_successful', [
                'transaction' => $this->transaction,
                'amount' => $amount,
            ]);
    }

    /**
     * Get the array representation of the notification.
     */
    public function toArray(object $notifiable): array
    {
        return [
            'title' => 'Crypto Payout Successful',
            'message' => "Your crypto sell order was approved and ₦" . number_format($this->transaction->expected_naira, 2) . " has been added to your wallet.",

        ];
    }
}
