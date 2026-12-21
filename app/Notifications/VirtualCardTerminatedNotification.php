<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;
use Illuminate\Notifications\Messages\MailMessage;

class VirtualCardTerminatedNotification extends Notification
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
            ->subject('⚠️ Virtual Card Terminated')
            ->greeting("Hello {$notifiable->first_name},")
            ->view('email.virtual_card_terminated', [
                'user' => $notifiable,
                'cardId' => $this->data['cardId'] ?? 'N/A',
                'balance' => $this->data['balanceBeforeTermination'] ?? 0,
                'reference' => $this->data['transactionReference'] ?? ($this->data['reference'] ?? 'N/A'),
            ]);
    }

    /**
     * Get the array representation of the notification.
     *
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        $cardId = $this->data['cardId'] ?? null;

        return [
            'title' => 'Virtual Card Terminated',
            'message' => $cardId
                ? "Your virtual card ({$cardId}) has been terminated"
                : 'Your virtual card has been terminated',
        ];
    }
}
