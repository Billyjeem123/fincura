<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class VirtualCardWithdrawalSuccessfulNotification extends Notification
{
    use Queueable;

    public $amount;
    public $amountNgn;
    public $fee;
    public $reference;
    public $newBalance;
    public $status;

    public function __construct(array $data)
    {
        $this->amount = $data['amount'] ?? 0;
        $this->amountNgn = $data['amount_ngn'] ?? 0;
        $this->fee = $data['fee'] ?? 0;
        $this->reference = $data['reference'] ?? null;
        $this->newBalance = $data['new_balance'] ?? 0;
        $this->status = $data['status'] ?? 'success';
    }

    public function via(object $notifiable): array
    {
        return ['mail', 'database'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Virtual Card Withdrawal Successful')
            ->greeting("Hello {$notifiable->first_name},")
            ->view('email.virtual_card_withdrawal_successful', [
                'user' => $notifiable,
                'amount' => $this->amountNgn,
                'fee' => $this->fee,
                'new_balance' => $this->newBalance,
                'reference' => $this->reference,
            ]);
    }

    public function toArray(object $notifiable): array
    {
        return [
            'title' => 'Virtual Card Withdrawal Successful',
            'message' => "Your withdrawal of ₦" . number_format($this->amountNgn, 2) .
                " has been credited to your wallet. New balance: ₦" . number_format($this->newBalance, 2),
            'reference' => $this->reference,
        ];
    }
}

