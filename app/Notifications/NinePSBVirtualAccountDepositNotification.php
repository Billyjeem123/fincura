<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;




class NinePSBVirtualAccountDepositNotification extends Notification implements ShouldQueue
{
    use Queueable;

    protected $transaction;
    protected $data;

    public function __construct($transaction, array $data)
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

        $senderName = $this->data['sendername'] ?? 'Someone';
        $amount = (float)  $this->transaction['amount'] ?? 0;

        return (new MailMessage)
            ->subject('Money Received')
            ->greeting("Hello {$notifiable->first_name},")
            ->view('email.safehaven_virtual_deposit_successful', [
                'sender' => $senderName,
                'amount' => number_format($amount, 2),
                'transaction' => $this->transaction,
            ]);
    }

    public function toArray(object $notifiable): array
    {
        $senderName = $this->data['sendername'] ?? 'Someone';
        $amount = (float)  $this->transaction['amount'] ?? 0;

        return [
            'title' => 'Money Received',
            'message' => "You've just received ₦" . number_format($amount, 2) . " from {$senderName}.",
            'transaction_id' => $this->transaction->id,
        ];
    }
}
