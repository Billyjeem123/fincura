<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class VirtualCardWithdrawalFailedNotification extends Notification
{
    use Queueable;

    /**
     * Create a new notification instance.
     */
    protected $data;

    /**
     * Create a new notification instance.
     */
    public function __construct(array $data)
    {
        $this->data = $data;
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
            ->subject('⚠️ Virtual Card Withdrawal Failed')
            ->greeting("Hello {$notifiable->first_name},")
            ->view('email.virtual_card_withdrawal_failed', [
                'user' => $notifiable,
                'amount' => $this->data['amount'] ?? 0,
                'reference' => $this->data['reference'] ?? 'N/A',
                'reason' => $this->data['reason'] ?? 'An unexpected error occurred.',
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
                'title' => 'Virtual Card Withdrawal Failed',
                'message' => 'Your virtual card withdrawal is not successful',
        ];
    }
}
