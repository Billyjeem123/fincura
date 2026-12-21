<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;


class SafeHavenVirtualAccountDepositNotification extends Notification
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
        $transferData = $this->data['data'];
//        echo ($this->data['data']['debitAccountName']) ?? "kkk";

        $senderName = $transferData['debitAccountName'] ?? 'Someone';
        $amount =  ($transferData['amount'] ?? 0);

        return (new MailMessage)
            ->subject('Money Received')
            ->greeting("Hello {$notifiable->first_name},")
            ->view('email.safehaven_virtual_deposit_successful', [
                'sender' => $senderName,
                'amount' => $amount,
                'transaction' => $this->transaction,
            ]);
    }

    public function toArray(object $notifiable): array
    {
        $transferData = $this->data['data'] ?? [];

        $senderName = $transferData['debitAccountName'] ?? 'Someone';
        $amount = (float) ($transferData['amount'] ?? 0);

        return [
            'title' => 'Money Received',
            'message' => "You've just received ₦" . number_format($amount, 2) . " from {$senderName}.",
            'transaction_id' => $this->transaction->id,
        ];
    }
}
