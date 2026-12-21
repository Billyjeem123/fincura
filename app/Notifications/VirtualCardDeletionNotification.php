<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class VirtualCardDeletionNotification extends Notification
{
    use Queueable;

    /**
     * Create a new notification instance.
     */

    public  $data;
    public function __construct($data)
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
          ->subject('New Virtual Card Deletion Request')
          ->greeting("Hello Admin,")
          ->view('email.virtual_card_deletion_request', [
              'user' => $this->data['user'],
              'request' => $this->data['request']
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
            'title' => "Virtual Card Deletion Request",
            'message' => "A virtual card deletion request has been submitted by {$this->data['user']->first_name}.",
        ];
    }
}
