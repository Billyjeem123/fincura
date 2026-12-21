<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class KoraPayFundedWallet extends Notification implements ShouldQueue
{
    use Queueable;

    public $transaction;
    public array $data;

    public function __construct($transaction, array $data = [])
    {
        $this->transaction = $transaction;
        $this->data = $data;
    }

    public function via(object $notifiable): array
    {
        return ['mail', 'database'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Transaction Notification')
            ->greeting("Hello {$notifiable->first_name},")
            ->view('email.korapay_virtual_deposit_successful', [
                'data'        => $this->data,
                'transaction' => $this->transaction,
            ]);
    }

    public function toArray(object $notifiable): array
    {
        $amount = number_format((float) $this->transaction->amount, 2);

        return [
            'title'   => 'Transaction Notification',
            'message' => "Great news! Your wallet has been funded with ₦{$amount} successfully",
        ];
    }
}
