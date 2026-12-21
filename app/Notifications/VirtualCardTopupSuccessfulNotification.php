<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class VirtualCardTopupSuccessfulNotification extends Notification
{
    use Queueable;

    /**
     * Create a new notification instance.
     */
    public function __construct(public $virtualCard, public $amount)
    {
        $this->virtualCard = $virtualCard;
        $this->amount = $amount;
    }

    /**
     * Get the notification's delivery channels.
     *
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail', 'database'];
    }

    /**
     * Get the mail representation of the notification.
     */
    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Virtual Card Top-Up Successful')
            ->greeting("Hello {$notifiable->first_name},")
            ->view('email.virtual_card_topup_successful', [
                'user' => $notifiable,
                'virtualCard' => $this->virtualCard,
                'amount' => $this->amount,
                'reference' => $this->virtualCard->reference ?? null,
            ]);
    }


    /**
     * Get the array representation of the notification.
     *
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'title' => 'Virtual Card Top-Up Successful',
            'message' => 'Your virtual card has been topped up successfully with $' . number_format($this->amount, 2)  . '',
        ];
    }


}
