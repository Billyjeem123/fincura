<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class KoraPayTransferSuccessful extends Notification implements ShouldQueue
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
            ->view('email.korapay_transfer_successful', [
                'data'        => $this->data,
                'transaction' => $this->transaction,
            ]);
    }

    public function toArray(object $notifiable): array
    {
        $amount = number_format((float) $this->transaction->amount, 2);

        return [
            'title'   => 'Transfer Successful',
            'message' => "Your transfer of ₦{$amount} was successful.",
            'data'    => [
                'reference' => $this->transaction->transaction_reference,
                'amount'    => $amount,
                'type'      => 'transfer',
                'status'    => 'successful',
                'time'      => now()->toDateTimeString(),
            ],
        ];
    }
}
